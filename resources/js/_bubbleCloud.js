// The canvas is decorative. Each moving term remains its real SSR button so
// keyboard focus, translated copy and the native inline editor stay in sync.
const clamp = (n, low, high) => Math.max(low, Math.min(high, n));
const gap = 10;

function separate(a, b, bounce) {
    const dx = b.x - a.x;
    const dy = b.y - a.y;
    const distance = Math.hypot(dx, dy);
    const overlap = a.r + b.r + gap - distance;
    if (overlap <= 0) return;
    const nx = distance ? dx / distance : 1;
    const ny = distance ? dy / distance : 0;
    // Inverse masses make a grabbed bubble immovable and heavier terms slower.
    const wa = a.held ? 0 : 1 / (a.r * a.r);
    const wb = b.held ? 0 : 1 / (b.r * b.r);
    const relative = (b.vx - a.vx) * nx + (b.vy - a.vy) * ny;
    const impulse = -(1 + bounce) * Math.min(0, relative);
    const share = wa / (wa + wb);
    a.x -= nx * overlap * share;
    a.y -= ny * overlap * share;
    b.x += nx * overlap * (1 - share);
    b.y += ny * overlap * (1 - share);
    a.vx -= nx * impulse * share;
    a.vy -= ny * impulse * share;
    b.vx += nx * impulse * (1 - share);
    b.vy += ny * impulse * (1 - share);
}

function mount(root, createLinks) {
    const canvas = root.querySelector(':scope > div > canvas');
    const context = canvas?.getContext('2d');
    const balls = Array.from(root.querySelectorAll(':scope > div > ul > li > button'), button => ({
        button, node: button.parentElement, vx: 0, vy: 0, held: false,
    }));
    if (!context || !balls.length) return () => {};
    const field = canvas.parentElement;
    const links = createLinks(root, balls);
    const gravity = Number(root.dataset.gravity);
    const bounce = Number(root.dataset.bounce);
    const scrollPush = Number(root.dataset.scrollPush ?? .65);
    const pointerPush = Number(root.dataset.pointerPush ?? .6);
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const events = new AbortController();
    const listen = (element, type, fn, options) => element.addEventListener(type, fn, { ...options, signal: events.signal });
    let width = 0, height = 0, frame = 0, last = 0, until = 0;
    let visible = false, interactive = false, drag = null;
    let pointer = null, fieldTop = 0, scrollingUntil = 0;

    function confine(p) {
        const x = clamp(p.x, p.r + gap, width - p.r - gap);
        const y = clamp(p.y, p.r + gap, height - p.r - gap);
        if (x !== p.x) p.vx *= -bounce;
        if (y !== p.y) p.vy *= -bounce;
        p.x = x;
        p.y = y;
    }

    function paint() {
        if (links) context.clearRect(0, 0, width, height);
        for (const p of balls) {
            p.node.style.transform = `translate3d(${p.x - p.r}px,${p.y - p.r}px,0)`;
        }
        links?.paint(context);
    }

    // Sample the rendered field, including ScrollSmoother's easing after a wheel
    // or touch gesture ends. The page keeps full control of native scrolling.
    function pushFromScroll() {
        const top = field.getBoundingClientRect().top;
        const shift = clamp(top - fieldTop, -95, 95);
        fieldTop = top;
        if (Math.abs(shift) < .02) return;
        for (const [index, p] of balls.entries()) {
            if (p.held) continue;
            const kick = shift * scrollPush * clamp(175 / p.r, 2, 4);
            p.vy = clamp(p.vy + kick, -1000, 1000);
            p.vx += kick * .14 * Math.sin((index + 1) * 2.4);
        }
    }

    // Test the swept segment so fast passes can also nudge a small bubble.
    function brush(event) {
        const prev = pointer;
        pointer = null;
        if (!interactive || !visible || reduced.matches || event.pointerType !== 'mouse' || drag
            || event.buttons || event.ctrlKey || event.metaKey || document.hidden) return;
        pointer = { x: event.clientX, y: event.clientY, time: event.timeStamp };
        if (!prev || pointer.time - prev.time > 160) return;
        const dx = pointer.x - prev.x, dy = pointer.y - prev.y;
        const length = Math.hypot(dx, dy);
        if (length < 1) return;
        const box = field.getBoundingClientRect();
        const speed = length / Math.max(8, pointer.time - prev.time);
        let touched = false;
        for (const p of balls) {
            const x = p.x + box.left - prev.x, y = p.y + box.top - prev.y;
            const t = clamp((x * dx + y * dy) / (length * length), 0, 1);
            const distance = Math.hypot(x - dx * t, y - dy * t);
            const influence = 1 - distance / (p.r + 18);
            if (influence <= 0 || p.held) continue;
            const kick = Math.min(290, length * (3 + Math.min(speed, 2))) * influence * pointerPush;
            p.vx = clamp(p.vx + dx / length * kick, -850, 850);
            p.vy = clamp(p.vy + dy / length * kick, -850, 850);
            touched = true;
        }
        if (touched) wake();
    }

    function solve() {
        // A few passes distribute a push across neighbouring bubbles.
        for (let pass = 0; pass < 4; pass += 1) {
            balls.forEach((p, index) => {
                for (let j = 0; j < index; j += 1) separate(p, balls[j], bounce);
                confine(p);
            });
        }
    }

    function tick(now) {
        frame = 0;
        if (!visible || document.hidden || !root.isConnected) return;
        const dt = clamp((now - last) / 1000, 0, .033);
        last = now;
        if (now < scrollingUntil) pushFromScroll();
        // Fixed upper bound on the step prevents fast throws from tunnelling.
        const steps = Math.max(1, Math.ceil(dt * 120));
        const step = dt / steps;
        for (let i = 0; i < steps; i += 1) {
            links?.pull?.(step);
            for (const p of balls) {
                if (p.held) continue;
                const pull = gravity * 5 * step;
                p.vx = (p.vx + (width / 2 - p.x) * pull) * Math.exp(-1.6 * step);
                p.vy = (p.vy + (height / 2 - p.y) * pull) * Math.exp(-1.6 * step);
                p.x += p.vx * step;
                p.y += p.vy * step;
            }
            solve();
        }
        paint();
        if (now < until) frame = requestAnimationFrame(tick);
    }

    function wake() {
        if (!interactive || !visible || document.hidden || reduced.matches || !width) {
            cancelAnimationFrame(frame);
            frame = 0;
            pointer = null;
            scrollingUntil = 0;
            return;
        }
        const now = performance.now();
        until = now + 3400;
        if (frame) return;
        last = now;
        frame = requestAnimationFrame(tick);
    }

    // Keep the original data-lang nodes reachable by Ctrl + double click.
    // Native disabled buttons suppress those events, so reserve disabled for teardown.
    function showList(dispose = false) {
        interactive = false;
        if (drag) {
            const { ball, id } = drag;
            drag = null;
            ball.held = false;
            if (ball.button.hasPointerCapture(id)) ball.button.releasePointerCapture(id);
        }
        wake();
        root.removeAttribute('data-active');
        field.style.removeProperty('height');
        canvas.removeAttribute('width');
        canvas.removeAttribute('height');
        for (const { button, node } of balls) {
            node.style.removeProperty('--diameter');
            node.style.removeProperty('transform');
            button.disabled = dispose;
            if (dispose) {
                button.removeAttribute('aria-disabled');
                button.removeAttribute('tabindex');
            } else {
                button.setAttribute('aria-disabled', 'true');
                button.tabIndex = -1;
            }
        }
        width = field.clientWidth;
        height = field.clientHeight;
    }

    function layout() {
        const available = field.clientWidth;
        if (available < 64) return showList();
        width = available;
        root.setAttribute('data-active', '');
        const rows = [];
        const style = getComputedStyle(balls[0].button);
        context.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
        const base = clamp(width * .144, 70, 150);
        for (const [index, p] of balls.entries()) {
            const text = context.measureText(p.button.textContent.trim()).width;
            const size = base * [1.12, .92, 1, .82][index % 4];
            const diameter = Math.min(width - 2 * gap, Math.ceil(Math.max(size, Math.min(text * 1.4, 185))));
            p.node.style.setProperty('--diameter', diameter + 'px');
            p.r = diameter / 2;
            p.vx = p.vy = 0;
            let row = rows.at(-1);
            if (!row || row.width + diameter + gap > width - 2 * gap) {
                row = { balls: [], width: 0, height: 0 };
                rows.push(row);
            }
            row.width += diameter + (row.balls.length ? gap : 0);
            row.height = Math.max(row.height, diameter);
            row.balls.push(p);
            p.button.disabled = false;
            p.button.removeAttribute('aria-disabled');
            p.button.removeAttribute('tabindex');
        }
        // Measure wrapped text with the actual font and padding, also after
        // catalogue edits, language changes and resizes. Never clip a label.
        if (balls.some(({ button }) => button.scrollHeight > button.clientHeight + 1
            || button.scrollWidth > button.clientWidth + 1)) return showList();
        interactive = true;
        const required = rows.reduce((total, row) => total + row.height + gap, gap);
        field.style.height = required + 'px';
        height = field.clientHeight;
        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        canvas.width = width * dpr;
        canvas.height = height * dpr;
        context.setTransform(dpr, 0, 0, dpr, 0, 0);
        context.strokeStyle = style.color;
        let y = gap;
        for (const row of rows) {
            const spacing = (width - row.width) / (row.balls.length + 1);
            let x = spacing;
            const extra = (height - required) / rows.length;
            for (const [index, p] of row.balls.entries()) {
                p.x = x + p.r;
                p.y = y + row.height / 2 + extra * (index % 2 ? .72 : .28);
                x += 2 * p.r + gap + spacing;
            }
            y += row.height + gap + extra;
        }
        links?.reset?.();
        fieldTop = field.getBoundingClientRect().top;
        paint();
        wake();
    }

    function impulse(p, x, y) {
        if (reduced.matches) {
            p.x += 30 * x;
            p.y += 30 * y;
            confine(p);
            solve();
            paint();
            return;
        }
        p.vx = 640 * x;
        p.vy = 640 * y;
        wake();
    }

    for (const p of balls) {
        let moved = false;
        listen(p.button, 'pointerdown', event => {
            if (!interactive || drag || event.button !== 0 || event.ctrlKey) return;
            pointer = null;
            p.button.setPointerCapture(event.pointerId);
            drag = { ball: p, id: event.pointerId, x: event.clientX, y: event.clientY, time: event.timeStamp };
            p.held = true;
            p.vx = p.vy = 0;
            moved = false;
        });
        listen(p.button, 'pointermove', event => {
            if (drag?.ball !== p || drag.id !== event.pointerId) return;
            const dx = event.clientX - drag.x, dy = event.clientY - drag.y;
            if (!moved && Math.hypot(dx, dy) < 3) return;
            moved = true;
            const speed = 1000 / Math.max(8, event.timeStamp - drag.time);
            p.vx = clamp(dx * speed, -1150, 1150);
            p.vy = clamp(dy * speed, -1150, 1150);
            p.x += dx;
            p.y += dy;
            Object.assign(drag, { x: event.clientX, y: event.clientY, time: event.timeStamp });
            confine(p);
            solve();
            paint();
            if (links?.pull && !frame) wake();
        });
        const release = event => {
            if (drag?.ball !== p || drag.id !== event.pointerId) return;
            if (event.type !== 'pointerup' || event.timeStamp - drag.time > 90) p.vx = p.vy = 0;
            p.held = false;
            drag = null;
            if (moved) wake();
        };
        listen(p.button, 'pointerup', release);
        listen(p.button, 'pointercancel', release);
        listen(p.button, 'lostpointercapture', release);
        listen(p.button, 'click', event => {
            if (!interactive || event.ctrlKey || (event.detail && moved)) return;
            impulse(p, p.x < width / 2 ? .6 : -.6, p.y < height / 2 ? .8 : -.8);
        });
        listen(p.button, 'keydown', event => {
            const vector = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[event.key];
            if (!interactive || !vector || event.ctrlKey || event.metaKey || event.altKey) return;
            event.preventDefault();
            impulse(p, ...vector);
        });
    }

    if (pointerPush) {
        listen(field, 'pointermove', brush, { passive: true });
        listen(field, 'pointerleave', () => { pointer = null; });
    }
    if (scrollPush) listen(document, 'scroll', () => {
        if (reduced.matches || document.hidden) return;
        // A single wheel event can precede the field entering the viewport.
        // Keep the remaining glide, but never start frames while offscreen.
        scrollingUntil = performance.now() + 2200;
        if (visible) wake();
    }, { capture: true, passive: true });

    const observer = new IntersectionObserver(([entry]) => {
        visible = entry.isIntersecting;
        fieldTop = field.getBoundingClientRect().top;
        wake();
    });
    const resize = new ResizeObserver(() => {
        if (width !== field.clientWidth || height !== field.clientHeight) layout();
    });
    const copy = new MutationObserver(layout);
    copy.observe(field.querySelector('ul'), { childList: true, subtree: true, characterData: true });
    observer.observe(root);
    resize.observe(field);
    function resume() {
        fieldTop = field.getBoundingClientRect().top;
        wake();
    }
    listen(document, 'visibilitychange', resume);
    listen(reduced, 'change', resume);
    document.fonts.ready.then(() => { if (!events.signal.aborted) layout(); });
    layout();

    return () => {
        events.abort();
        observer.disconnect();
        resize.disconnect();
        copy.disconnect();
        showList(true);
    };
}

// Each variant keeps its own mounts. Replacing a demo must not affect its neighbour.
export function createBubbleCloud(selector, createLinks) {
    const instances = new Map();
    function cleanup(scope = document) {
        for (const [root, dispose] of instances) {
            if (root !== scope && !scope.contains(root) && root.isConnected) continue;
            dispose();
            instances.delete(root);
        }
    }
    function init(scope = document) {
        cleanup(scope);
        const roots = scope.matches?.(selector) ? [scope] : scope.querySelectorAll(selector);
        for (const root of roots) instances.set(root, mount(root, createLinks));
        return () => cleanup(scope);
    }
    return { init, cleanup };
}
