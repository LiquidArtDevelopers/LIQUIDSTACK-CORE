(function (windowRef, documentRef) {
    'use strict';

    var RUNTIME_KEY = 'LiquidStackBlogPublic';
    var ROOT_SELECTOR = '[data-blog-lite-youtube]';
    var TRIGGER_SELECTOR = '[data-blog-youtube-play]';
    var FRAME_SELECTOR = '[data-blog-youtube-frame]';
    var CONSENT_FRAME_SELECTOR = '[data-blog-consent-iframe]';
    var CONSENT_FRAME_ACTIVE_ATTRIBUTE =
        'data-blog-consent-iframe-active';
    var CONSENT_EVENT = 'cookielad:consent-change';
    var ANALYTICS_RUNTIME_KEY = 'LiquidStackBlogAnalytics';
    var ANALYTICS_SCRIPT_ID = 'liquidstack-blog-analytics';
    var ANALYTICS_SCRIPT = '/assets/modules/blog/blog-analytics.js';
    var ANALYTICS_MARKER = '[data-blog-analytics-enabled="true"]';
    var MAX_START_SECONDS = 86400;
    var VIDEO_ID = /^[A-Za-z0-9_-]{11}$/;
    var SAFE_FRAME_ALLOW = 'accelerometer; autoplay; clipboard-write; '
        + 'encrypted-media; fullscreen; gyroscope; picture-in-picture; '
        + 'web-share';
    var SAFE_FRAME_SANDBOX =
        'allow-scripts allow-same-origin allow-presentation';
    var SAFE_FRAME_ATTRIBUTES = [
        'allow',
        'allowfullscreen',
        'aria-describedby',
        'aria-hidden',
        'aria-label',
        'aria-labelledby',
        'class',
        'dir',
        'height',
        'id',
        'lang',
        'loading',
        'referrerpolicy',
        'role',
        'sandbox',
        'src',
        'title',
        'width'
    ];
    var SAFE_FRAME_SOURCES = [
        ['www.youtube-nocookie.com', '/embed/', true],
        ['youtube-nocookie.com', '/embed/', true],
        ['www.youtube.com', '/embed/', true],
        ['youtube.com', '/embed/', true],
        ['player.vimeo.com', '/video/', true],
        ['www.google.com', '/maps/embed', false],
        ['maps.google.com', '/maps/embed', false]
    ];

    var previousRuntime = windowRef[RUNTIME_KEY];
    if (
        previousRuntime
        && typeof previousRuntime.destroy === 'function'
    ) {
        previousRuntime.destroy();
    }

    var controller = null;
    var mounted = new Map();
    var consentFrames = new Map();
    var heroParallax = new Map();
    var readingCleanups = [];

    function mountContents(reading, contents) {
        var side = contents.parentElement;
        var desktop = windowRef.matchMedia('(min-width: 62rem)');
        var targets = new Map();
        var focusable = [];
        var current = null;
        var frame = 0;
        var listener = { signal: controller.signal };
        var smooth = reading.closest('#smooth-content');
        var observer;
        var resize;
        var shift = '--ls-blog-side-shift';

        function fixedWrapper() {
            return smooth
                && windowRef.getComputedStyle(smooth.parentElement).position === 'fixed';
        }

        contents.querySelectorAll('a[href^="#"]').forEach(function (link) {
            var id = link.getAttribute('href').slice(1);
            var target = documentRef.getElementById(id);
            if (!target || !reading.contains(target)) {
                return;
            }
            if (!target.hasAttribute('tabindex')) {
                target.tabIndex = -1;
                focusable.push(target);
            }
            targets.set(link, target);
        });

        function update() {
            frame = 0;
            var top = parseFloat(windowRef.getComputedStyle(side).top) || 0;
            var edge = Math.max(top + 8, windowRef.innerHeight * 0.2);
            var active = null;
            targets.forEach(function (target, link) {
                if (!active || target.getBoundingClientRect().top <= edge) {
                    active = link;
                }
            });

            // ScrollSmoother moves the content inside a fixed wrapper,
            // so native sticky has no scrolling ancestor to follow there.
            if (desktop.matches && fixedWrapper()) {
                // Use the unshifted grid as our reference. Subtracting the previous
                // translation from the painted sidebar accumulates rounding errors.
                var bounds = reading.getBoundingClientRect();
                var offset = Math.max(0, Math.min(
                    top - bounds.top,
                    bounds.height - side.getBoundingClientRect().height
                ));
                var value = offset + 'px';
                if (side.style.getPropertyValue(shift) !== value) {
                    side.style.setProperty(shift, value);
                }
            } else {
                side.style.removeProperty(shift);
            }
            if (current !== active) {
                if (current) {
                    current.removeAttribute('aria-current');
                }
                if (active) {
                    active.setAttribute('aria-current', 'location');
                }
                current = active;
            }
        }

        function schedule() {
            if (!frame) {
                frame = windowRef.requestAnimationFrame(update);
            }
        }

        contents.addEventListener('click', function (event) {
            var link = event.target.closest('a');
            if (!targets.has(link) || isNativeNavigation(event)) {
                return;
            }
            var target = targets.get(link);
            if (!smooth || smooth.parentElement.id !== 'smooth-wrapper') {
                target.focus({ preventScroll: true });
                return;
            }
            // ScrollSmoother also centers offscreen elements on window focusin,
            // even with preventScroll. Isolate only this synchronous focus move.
            function keepPosition(focusEvent) {
                focusEvent.stopPropagation();
            }
            target.addEventListener('focusin', keepPosition);
            target.focus({ preventScroll: true });
            target.removeEventListener('focusin', keepPosition);

            // The shared ScrollSmoother handler aligns to "top top", ignoring
            // scroll-margin. Drive its native scroll position without a second
            // animation, even if the previous smooth scroll is still settling.
            event.preventDefault();
            if (windowRef.location.hash !== link.hash) {
                windowRef.history.pushState(windowRef.history.state, '', link.hash);
            }
            var margin = parseFloat(windowRef.getComputedStyle(target).scrollMarginTop) || 0;
            var origin = fixedWrapper()
                ? -smooth.getBoundingClientRect().top
                : windowRef.scrollY;
            windowRef.scrollTo({
                top: origin + target.getBoundingClientRect().top - margin,
                behavior: 'instant'
            });
        }, listener);
        desktop.addEventListener('change', schedule, listener);
        windowRef.addEventListener('scroll', schedule, {
            passive: true,
            signal: controller.signal
        });
        windowRef.addEventListener('resize', schedule, listener);
        if (smooth && windowRef.MutationObserver) {
            // ScrollSmoother writes its transform in requestAnimationFrame.
            // A second frame here would show the previous offset for one paint.
            // MutationObserver batches those writes before that same paint.
            observer = new windowRef.MutationObserver(function () {
                if (!desktop.matches || !fixedWrapper()) {
                    schedule();
                    return;
                }
                if (frame) {
                    windowRef.cancelAnimationFrame(frame);
                }
                update();
            });
            observer.observe(smooth, { attributeFilter: ['style'] });
        }
        if (windowRef.ResizeObserver) {
            resize = new windowRef.ResizeObserver(schedule);
            resize.observe(reading);
            resize.observe(side);
        }
        schedule();

        readingCleanups.push(function () {
            if (observer) {
                observer.disconnect();
            }
            if (resize) {
                resize.disconnect();
            }
            if (frame) {
                windowRef.cancelAnimationFrame(frame);
            }
            if (current) {
                current.removeAttribute('aria-current');
            }
            side.style.removeProperty(shift);
            focusable.forEach(function (target) {
                target.removeAttribute('tabindex');
            });
        });
    }

    function photoButton(label) {
        var button = documentRef.createElement('button');
        button.type = 'button';
        button.className = 'artBlogArticle01-open';
        button.setAttribute('aria-label', label);
        button.setAttribute('aria-haspopup', 'dialog');
        var ns = 'http://www.w3.org/2000/svg';
        var icon = documentRef.createElementNS(ns, 'svg');
        icon.setAttribute('viewBox', '0 0 24 24');
        icon.setAttribute('width', '20');
        icon.setAttribute('height', '20');
        icon.setAttribute('fill', 'none');
        icon.setAttribute('stroke', 'currentColor');
        icon.setAttribute('stroke-width', '1.8');
        icon.setAttribute('aria-hidden', 'true');
        var path = documentRef.createElementNS(ns, 'path');
        path.setAttribute('d', 'M4 10V4h6m4 0h6v6M4 14v6h6m4 0h6v-6');
        icon.appendChild(path);
        button.appendChild(icon);
        return button;
    }

    function mountPhotos(reading) {
        var enlarge = reading.dataset.blogEnlarge;
        var closeLabel = reading.dataset.blogClose;
        if (!enlarge || !closeLabel || !windowRef.HTMLDialogElement
            || !windowRef.HTMLDialogElement.prototype.showModal
        ) {
            return;
        }
        var photos = reading.querySelectorAll(
            'figure.blogDocument__image img.blogDocument__imageElement'
        );
        if (!photos.length) {
            return;
        }
        var listener = { signal: controller.signal };
        var dialog = documentRef.createElement('dialog');
        var close = documentRef.createElement('button');
        var full = documentRef.createElement('img');
        var caption = documentRef.createElement('p');
        var buttons = [];
        var opener;
        var previousFocus;
        dialog.className = 'blogArticlePhoto';
        close.type = 'button';
        close.textContent = '\u00d7';
        close.setAttribute('aria-label', closeLabel);
        dialog.append(close, full, caption);
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog || event.target === close) {
                dialog.close();
            }
        }, listener);
        dialog.addEventListener('close', function () {
            if (!dialog.open) {
                full.removeAttribute('src');
                // Native focus restoration precedes this queued event. Don't
                // steal focus if the reader already moved to another photo.
                var active = documentRef.activeElement;
                if (active !== opener && (active === previousFocus || active === documentRef.body)) {
                    opener.focus({ preventScroll: true });
                }
            }
        }, listener);

        photos.forEach(function (image) {
            var figure = image.closest('figure');
            if (image.closest('a, button, .blogDocument__video')
                || figure.querySelector('a, button, video, iframe')
            ) {
                return;
            }
            var text = figure.querySelector('figcaption');
            var label = enlarge + (image.alt ? '. ' + image.alt : '');
            var button = photoButton(label);
            function open() {
                if (dialog.open) {
                    return;
                }
                opener = button;
                previousFocus = documentRef.activeElement;
                full.alt = image.alt;
                full.src = image.src || image.currentSrc;
                caption.textContent = text ? text.textContent : '';
                caption.hidden = !caption.textContent;
                dialog.setAttribute('aria-label', image.alt || enlarge);
                dialog.showModal();
            }
            button.addEventListener('click', open, listener);
            image.addEventListener('click', open, listener);
            figure.appendChild(button);
            buttons.push(button);
        });
        if (buttons.length) {
            documentRef.body.appendChild(dialog);
            readingCleanups.push(function () {
                if (dialog.open) {
                    dialog.close();
                }
                dialog.remove();
                buttons.forEach(function (button) { button.remove(); });
            });
        }
    }

    function mountReading(reading) {
        var contents = reading.querySelector('.artBlogArticle01-contents');
        if (contents && windowRef.matchMedia) {
            mountContents(reading, contents);
        }
        mountPhotos(reading);
    }

    function mountHero00Parallax(hero) {
        if (heroParallax.has(hero)) {
            return;
        }
        var media = hero.querySelector('.hero00-media');
        if (!media || !media.style) {
            return;
        }
        var frame = 0;
        var reducedMotion = typeof windowRef.matchMedia === 'function'
            && windowRef.matchMedia(
                '(prefers-reduced-motion: reduce)'
            ).matches;

        function render() {
            frame = 0;
            if (reducedMotion) {
                return;
            }
            var rect = hero.getBoundingClientRect();
            var viewport = Math.max(1, windowRef.innerHeight || 1);
            var distance = Math.max(1, viewport + rect.height);
            var progress = Math.max(
                0,
                Math.min(1, (viewport - rect.top) / distance)
            );
            var shift = (0.5 - progress) * 20;
            media.style.transform = 'translate3d(0, '
                + shift.toFixed(3) + '%, 0) scale(1.2)';
            media.style.willChange = 'transform';
        }

        function schedule() {
            if (frame !== 0 || reducedMotion) {
                return;
            }
            if (typeof windowRef.requestAnimationFrame === 'function') {
                frame = windowRef.requestAnimationFrame(render);
                return;
            }
            render();
        }

        windowRef.addEventListener('scroll', schedule, {
            passive: true,
            signal: controller.signal
        });
        windowRef.addEventListener('resize', schedule, {
            signal: controller.signal
        });
        schedule();
        heroParallax.set(hero, function () {
            if (
                frame !== 0
                && typeof windowRef.cancelAnimationFrame === 'function'
            ) {
                windowRef.cancelAnimationFrame(frame);
            }
            media.style.removeProperty('transform');
            media.style.removeProperty('will-change');
        });
    }

    function mountHeroParallax() {
        documentRef.querySelectorAll('.hero00').forEach(
            mountHero00Parallax
        );
    }

    function readCookie(name) {
        var prefix = encodeURIComponent(name) + '=';
        var parts = String(documentRef.cookie || '').split(';');

        for (var index = 0; index < parts.length; index += 1) {
            var part = parts[index].trim();
            if (part.indexOf(prefix) !== 0) {
                continue;
            }

            try {
                return decodeURIComponent(part.slice(prefix.length));
            } catch (error) {
                return '';
            }
        }

        return '';
    }

    function hasSocialConsent() {
        return readCookie('cookie_social') === 'true';
    }

    function hasAnalyticsConsent() {
        return readCookie('cookie_analytics') === 'true';
    }

    function clearAnalyticsIdentityCookies() {
        var suffix = '; Path=/; Max-Age=0; SameSite=Lax'
            + (windowRef.location.protocol === 'https:' ? '; Secure' : '');
        documentRef.cookie = 'LS_BLOG_AV=' + suffix;
        documentRef.cookie = 'LS_BLOG_AS=' + suffix;
    }

    function removeAnalyticsScript() {
        var script = documentRef.getElementById(ANALYTICS_SCRIPT_ID);
        if (script && typeof script.remove === 'function') {
            script.remove();
        }
    }

    function syncAnalyticsConsent() {
        var marker = documentRef.querySelector(ANALYTICS_MARKER);
        var runtime = windowRef[ANALYTICS_RUNTIME_KEY];
        var pageGrant = marker
            ? String(marker.getAttribute(
                'data-blog-analytics-page-grant'
            ) || '').trim()
            : '';
        var hasPageGrant = pageGrant.length <= 1024
            && /^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$/.test(pageGrant);
        if (!marker || !hasPageGrant || !hasAnalyticsConsent()) {
            if (runtime && typeof runtime.revoke === 'function') {
                runtime.revoke();
            }
            clearAnalyticsIdentityCookies();
            removeAnalyticsScript();
            return;
        }
        if (runtime && typeof runtime.syncConsent === 'function') {
            runtime.syncConsent();
            return;
        }
        if (documentRef.getElementById(ANALYTICS_SCRIPT_ID)) {
            return;
        }
        var script = documentRef.createElement('script');
        script.id = ANALYTICS_SCRIPT_ID;
        script.src = ANALYTICS_SCRIPT;
        script.async = true;
        script.setAttribute('data-liquidstack-blog-analytics', '');
        (documentRef.head || documentRef.documentElement).appendChild(script);
    }

    function eventTargetElement(event) {
        var target = event && event.target;
        if (target && typeof target.closest === 'function') {
            return target;
        }

        return target && target.parentElement
            && typeof target.parentElement.closest === 'function'
            ? target.parentElement
            : null;
    }

    function isNativeNavigation(event) {
        return Boolean(
            event.defaultPrevented
            || event.button !== 0
            || event.metaKey
            || event.ctrlKey
            || event.shiftKey
            || event.altKey
        );
    }

    function youtubeConfig(root, trigger) {
        var videoId = String(root.dataset.videoId || '').trim();
        var rawStart = String(root.dataset.startSeconds || '0').trim();
        var startSeconds = Number(rawStart);
        var captionId = String(
            trigger.getAttribute('aria-labelledby') || ''
        ).trim();
        var caption = captionId === ''
            ? null
            : documentRef.getElementById(captionId);
        var title = String(caption && caption.textContent || '').trim();

        if (
            !VIDEO_ID.test(videoId)
            || !Number.isInteger(startSeconds)
            || startSeconds < 0
            || startSeconds > MAX_START_SECONDS
            || title === ''
        ) {
            return null;
        }

        return {
            videoId: videoId,
            startSeconds: startSeconds,
            title: title
        };
    }

    function createYoutubeFrame(config) {
        var source = new URL(
            'https://www.youtube-nocookie.com/embed/' + config.videoId
        );
        source.searchParams.set('autoplay', '1');
        source.searchParams.set('playsinline', '1');
        if (config.startSeconds > 0) {
            source.searchParams.set('start', String(config.startSeconds));
        }

        var iframe = documentRef.createElement('iframe');
        iframe.className = 'blogDocument__youtubeFrame';
        iframe.src = source.toString();
        iframe.title = config.title;
        iframe.allow = [
            'accelerometer',
            'autoplay',
            'encrypted-media',
            'gyroscope',
            'picture-in-picture',
            'web-share'
        ].join('; ');
        iframe.referrerPolicy = 'strict-origin-when-cross-origin';
        iframe.setAttribute('allowfullscreen', '');
        iframe.setAttribute('data-blog-youtube-frame', '');
        iframe.setAttribute('tabindex', '0');

        return iframe;
    }

    function safeFrameSource(raw) {
        if (
            typeof raw !== 'string'
            || raw.length === 0
            || raw.length > 2048
            || /[\u0000-\u0020\u007f\\]/.test(raw)
        ) {
            return null;
        }
        var sourceMatch = raw.match(
            /^https:\/\/([^/?#]+)([^?#]*)(?:\?[^#]*)?$/
        );
        if (!sourceMatch || sourceMatch[2].indexOf('%') !== -1) {
            return null;
        }
        var source;
        try {
            source = new URL(raw);
        } catch (error) {
            return null;
        }
        if (
            source.protocol !== 'https:'
            || source.username !== ''
            || source.password !== ''
            || source.port !== ''
            || source.hash !== ''
            || source.host !== source.hostname
            || source.hostname !== source.hostname.toLowerCase()
            || sourceMatch[1].toLowerCase() !== source.hostname
        ) {
            return null;
        }
        var segments = sourceMatch[2].split('/');
        if (segments.some(function (segment) {
            return segment === '.' || segment === '..';
        })) {
            return null;
        }
        var accepted = SAFE_FRAME_SOURCES.some(function (rule) {
            if (source.hostname !== rule[0]) {
                return false;
            }
            return rule[2]
                ? sourceMatch[2].indexOf(rule[1]) === 0
                    && sourceMatch[2].length > rule[1].length
                : sourceMatch[2] === rule[1];
        });

        return accepted ? raw : null;
    }

    function safePlainFrameAttribute(value, allowEmpty) {
        if (
            typeof value !== 'string'
            || value.length > 500
            || /[\u0000-\u001f\u007f]/.test(value)
            || value !== value.trim()
            || (!allowEmpty && value.trim() === '')
        ) {
            return null;
        }

        return value;
    }

    function safeConsentFrameConfig(placeholder) {
        var raw = String(
            placeholder.getAttribute('data-blog-consent-iframe') || ''
        );
        if (raw === '' || raw.length > 8192) {
            return null;
        }
        var config;
        try {
            config = JSON.parse(raw);
        } catch (error) {
            return null;
        }
        if (
            !config
            || config.v !== 1
            || !config.attributes
            || typeof config.attributes !== 'object'
            || Array.isArray(config.attributes)
        ) {
            return null;
        }
        var attributes = config.attributes;
        var names = Object.keys(attributes);
        if (names.length === 0 || names.length > 24) {
            return null;
        }
        var normalized = {};
        for (var index = 0; index < names.length; index += 1) {
            var name = names[index];
            var value = attributes[name];
            if (
                name !== name.toLowerCase()
                || (
                    SAFE_FRAME_ATTRIBUTES.indexOf(name) === -1
                    && !/^data-content-[a-z][a-z0-9_-]{0,47}$/.test(name)
                )
                || safePlainFrameAttribute(value, false) === null
            ) {
                return null;
            }
            normalized[name] = value;
        }
        var source = safeFrameSource(normalized.src);
        if (
            source === null
            || normalized.allow !== SAFE_FRAME_ALLOW
            || normalized.allowfullscreen !== 'allowfullscreen'
            || normalized.loading !== 'lazy'
            || normalized.referrerpolicy !== 'strict-origin-when-cross-origin'
            || normalized.sandbox !== SAFE_FRAME_SANDBOX
            || safePlainFrameAttribute(normalized.title, false) === null
        ) {
            return null;
        }
        normalized.src = source;
        var token = /^[A-Za-z_][A-Za-z0-9_-]{0,127}$/;
        var tokens = /^[A-Za-z_][A-Za-z0-9_-]{0,127}(?: [A-Za-z_][A-Za-z0-9_-]{0,127}){0,15}$/;
        var references = /^[A-Za-z_][A-Za-z0-9_-]{0,127}(?: [A-Za-z_][A-Za-z0-9_-]{0,127}){0,7}$/;
        if (
            Object.prototype.hasOwnProperty.call(normalized, 'class')
            && !tokens.test(normalized.class)
        ) {
            return null;
        }
        if (
            Object.prototype.hasOwnProperty.call(normalized, 'id')
            && !token.test(normalized.id)
        ) {
            return null;
        }
        for (var referenceIndex = 0; referenceIndex < 2; referenceIndex += 1) {
            var reference = referenceIndex === 0
                ? 'aria-describedby' : 'aria-labelledby';
            if (
                Object.prototype.hasOwnProperty.call(normalized, reference)
                && !references.test(normalized[reference])
            ) {
                return null;
            }
        }
        if (
            Object.prototype.hasOwnProperty.call(normalized, 'aria-hidden')
            && ['false', 'true'].indexOf(normalized['aria-hidden']) === -1
        ) {
            return null;
        }
        if (
            Object.prototype.hasOwnProperty.call(normalized, 'lang')
            && !/^[a-z]{2,8}(?:-[a-z0-9]{1,8}){0,3}$/.test(normalized.lang)
        ) {
            return null;
        }
        if (
            Object.prototype.hasOwnProperty.call(normalized, 'dir')
            && ['auto', 'ltr', 'rtl'].indexOf(normalized.dir) === -1
        ) {
            return null;
        }
        if (
            Object.prototype.hasOwnProperty.call(normalized, 'role')
            && [
                'group', 'list', 'listitem', 'none', 'note', 'presentation',
                'region'
            ].indexOf(normalized.role) === -1
        ) {
            return null;
        }
        for (var dataIndex = 0; dataIndex < names.length; dataIndex += 1) {
            if (names[dataIndex].indexOf('data-content-format-') === 0) {
                return null;
            }
        }
        for (var dimensionIndex = 0; dimensionIndex < 2; dimensionIndex += 1) {
            var dimension = dimensionIndex === 0 ? 'height' : 'width';
            if (
                Object.prototype.hasOwnProperty.call(normalized, dimension)
                && !/^[1-9][0-9]{0,3}$/.test(normalized[dimension])
            ) {
                return null;
            }
        }
        return normalized;
    }

    function createConsentFrame(attributes) {
        var iframe = documentRef.createElement('iframe');
        Object.keys(attributes).sort().forEach(function (name) {
            if (name === 'src') {
                return;
            }
            iframe.setAttribute(name, attributes[name]);
        });
        iframe.setAttribute(CONSENT_FRAME_ACTIVE_ATTRIBUTE, 'true');
        // Set the network-bearing attribute last, after the sandbox and every
        // other validated capability/metadata attribute are in place.
        iframe.setAttribute('src', attributes.src);

        return iframe;
    }

    function mountConsentFrame(placeholder) {
        if (!placeholder || !placeholder.parentNode) {
            return;
        }
        var attributes = safeConsentFrameConfig(placeholder);
        if (attributes === null) {
            return;
        }
        var iframe = createConsentFrame(attributes);
        placeholder.parentNode.replaceChild(iframe, placeholder);
        consentFrames.set(iframe, placeholder);
    }

    function unmountConsentFrame(iframe) {
        var placeholder = consentFrames.get(iframe);
        if (placeholder && iframe && iframe.parentNode) {
            iframe.parentNode.replaceChild(placeholder, iframe);
        }
        consentFrames.delete(iframe);
    }

    function syncConsentFrames() {
        if (hasSocialConsent()) {
            documentRef.querySelectorAll(CONSENT_FRAME_SELECTOR)
                .forEach(mountConsentFrame);
            return;
        }
        Array.from(consentFrames.keys()).forEach(unmountConsentFrame);
    }

    function unmount(root) {
        var instance = mounted.get(root);
        var iframe = instance && instance.iframe
            ? instance.iframe
            : root.querySelector(FRAME_SELECTOR);
        var trigger = instance && instance.trigger
            ? instance.trigger
            : root.querySelector(TRIGGER_SELECTOR);

        if (iframe && typeof iframe.remove === 'function') {
            iframe.remove();
        }
        if (trigger) {
            trigger.hidden = false;
        }
        delete root.dataset.blogYoutubeMounted;
        mounted.delete(root);
    }

    function mount(root, trigger, config) {
        unmount(root);

        var iframe = createYoutubeFrame(config);
        trigger.hidden = true;
        root.appendChild(iframe);
        root.dataset.blogYoutubeMounted = 'true';
        mounted.set(root, { iframe: iframe, trigger: trigger });

        if (typeof iframe.focus === 'function') {
            try {
                iframe.focus({ preventScroll: true });
            } catch (error) {
                iframe.focus();
            }
        }
    }

    function syncSocialConsent() {
        if (hasSocialConsent()) {
            syncConsentFrames();
            return;
        }

        Array.from(mounted.keys()).forEach(unmount);
        documentRef.querySelectorAll(
            ROOT_SELECTOR + '[data-blog-youtube-mounted="true"]'
        ).forEach(unmount);
        syncConsentFrames();
    }

    function handleClick(event) {
        var target = eventTargetElement(event);
        var trigger = target && target.closest(TRIGGER_SELECTOR);
        var root = trigger && trigger.closest(ROOT_SELECTOR);

        if (
            !trigger
            || !root
            || isNativeNavigation(event)
            || !hasSocialConsent()
        ) {
            return;
        }

        var config = youtubeConfig(root, trigger);
        if (config === null) {
            return;
        }

        event.preventDefault();
        mount(root, trigger, config);
    }

    function handleVisibilityChange() {
        if (documentRef.visibilityState === 'visible') {
            syncSocialConsent();
        }
    }

    function init() {
        if (controller !== null) {
            return destroy;
        }

        controller = new AbortController();
        var listener = { signal: controller.signal };
        documentRef.addEventListener('click', handleClick, listener);
        documentRef.addEventListener(
            'visibilitychange',
            handleVisibilityChange,
            listener
        );
        windowRef.addEventListener(
            CONSENT_EVENT,
            syncSocialConsent,
            listener
        );
        windowRef.addEventListener(
            CONSENT_EVENT,
            syncAnalyticsConsent,
            listener
        );
        windowRef.addEventListener(
            'focus',
            syncSocialConsent,
            listener
        );
        windowRef.addEventListener(
            'pageshow',
            syncSocialConsent,
            listener
        );
        windowRef.addEventListener('pagehide', function (event) {
            if (!event.persisted) {
                destroy();
            }
        }, listener);

        syncSocialConsent();
        syncAnalyticsConsent();
        mountHeroParallax();
        documentRef.querySelectorAll('.artBlogArticle01-reading')
            .forEach(mountReading);
        return destroy;
    }

    function destroy() {
        if (controller !== null) {
            controller.abort();
            controller = null;
        }
        Array.from(mounted.keys()).forEach(unmount);
        mounted.clear();
        Array.from(consentFrames.keys()).forEach(unmountConsentFrame);
        consentFrames.clear();
        Array.from(heroParallax.values()).forEach(function (cleanup) {
            cleanup();
        });
        heroParallax.clear();
        readingCleanups.forEach(function (cleanup) { cleanup(); });
        readingCleanups.length = 0;

        var analytics = windowRef[ANALYTICS_RUNTIME_KEY];
        if (analytics && typeof analytics.destroy === 'function') {
            analytics.destroy();
        }
        removeAnalyticsScript();

        if (windowRef[RUNTIME_KEY] === runtime) {
            delete windowRef[RUNTIME_KEY];
        }
    }

    var runtime = {
        init: init,
        destroy: destroy,
        syncConsent: function () {
            syncSocialConsent();
            syncAnalyticsConsent();
        }
    };
    windowRef[RUNTIME_KEY] = runtime;
    init();
}(window, document));
