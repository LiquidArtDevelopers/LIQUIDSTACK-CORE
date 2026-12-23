<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class TranslationHrefContractTest extends TestCase
{
    public function testLanguagePreferenceRequiresExplicitCustomConsent(): void
    {
        $node = new Process(['node', '--version']);
        $node->run();
        if (!$node->isSuccessful()) {
            self::markTestSkipped('Node.js no está disponible.');
        }

        $module = dirname(__DIR__, 2)
            . '/resources/js/_languagePreference.mjs';
        $script = <<<'JS'
import { pathToFileURL } from 'node:url';

const preference = await import(pathToFileURL(process.argv[1]).href);
const writes = [];
const deletions = [];
const cookie = (consent) => ({
  getCookie(name) {
    if (name !== 'cookie_custom') throw new Error('unexpected cookie');
    return consent;
  },
  setCookie(...args) { writes.push(args); },
  deleteCookie(name) { deletions.push(name); },
});

const result = {
  missing: preference.persistLanguagePreference(undefined, 'en'),
  denied: preference.persistLanguagePreference(cookie('false'), 'en'),
  absent: preference.persistLanguagePreference(cookie(''), 'en'),
  accepted: preference.persistLanguagePreference(cookie('true'), 'en'),
  brokenRead: preference.persistLanguagePreference({
    getCookie() { throw new Error('CookieLAD failed'); },
    setCookie(...args) { writes.push(args); },
  }, 'eu'),
  brokenWrite: preference.persistLanguagePreference({
    getCookie() { return 'true'; },
    setCookie() { throw new Error('CookieLAD failed'); },
  }, 'eu'),
  writes,
  deletions,
};

process.stdout.write(JSON.stringify(result));
JS;

        $process = new Process([
            'node',
            '--input-type=module',
            '--eval',
            $script,
            $module,
        ]);
        $process->mustRun();

        $result = json_decode(
            $process->getOutput(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertFalse($result['missing']);
        self::assertFalse($result['denied']);
        self::assertFalse($result['absent']);
        self::assertTrue($result['accepted']);
        self::assertFalse($result['brokenRead']);
        self::assertFalse($result['brokenWrite']);
        self::assertSame([
            ['cookie_custom_lang', 'en', 90],
        ], $result['writes']);
        self::assertSame([
            'cookie_custom_lang',
            'cookie_custom_lang',
        ], $result['deletions']);
    }

    public function testLatestLanguageRequestWinsOutOfOrderResponses(): void
    {
        $node = new Process(['node', '--version']);
        $node->run();
        if (!$node->isSuccessful()) {
            self::markTestSkipped('Node.js no está disponible.');
        }

        $module = dirname(__DIR__, 2)
            . '/resources/js/_languagePreference.mjs';
        $script = <<<'JS'
import { pathToFileURL } from 'node:url';

const preference = await import(pathToFileURL(process.argv[1]).href);
const tracker = preference.createLatestLanguageRequestTracker();
const deferred = () => {
  let resolve;
  let reject;
  const promise = new Promise((resolveValue, rejectValue) => {
    resolve = resolveValue;
    reject = rejectValue;
  });
  return { promise, resolve, reject };
};
const commits = [];
const fallbacks = [];
const settle = async (label, request, token) => {
  try {
    await request.promise;
    if (tracker.isCurrent(token)) commits.push(label);
  } catch {
    if (tracker.isCurrent(token)) fallbacks.push(label);
  }
};

const first = deferred();
const firstToken = tracker.next();
const firstRun = settle('first', first, firstToken);
const second = deferred();
const secondToken = tracker.next();
const secondRun = settle('second', second, secondToken);
second.resolve();
await secondRun;
first.resolve();
await firstRun;

const third = deferred();
const thirdToken = tracker.next();
const thirdRun = settle('third', third, thirdToken);
const fourth = deferred();
const fourthToken = tracker.next();
const fourthRun = settle('fourth', fourth, fourthToken);
fourth.resolve();
await fourthRun;
third.reject(new Error('stale request failed'));
await thirdRun;

process.stdout.write(JSON.stringify({
  commits,
  fallbacks,
  firstIsCurrent: tracker.isCurrent(firstToken),
  fourthIsCurrent: tracker.isCurrent(fourthToken),
}));
JS;

        $process = new Process([
            'node',
            '--input-type=module',
            '--eval',
            $script,
            $module,
        ]);
        $process->mustRun();
        $result = json_decode(
            $process->getOutput(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame(['second', 'fourth'], $result['commits']);
        self::assertSame([], $result['fallbacks']);
        self::assertFalse($result['firstIsCurrent']);
        self::assertTrue($result['fourthIsCurrent']);
    }

    public function testLanguageFallbackOnlyNavigatesToValidSameOriginHref(): void
    {
        $node = new Process(['node', '--version']);
        $node->run();
        if (!$node->isSuccessful()) {
            self::markTestSkipped('Node.js no está disponible.');
        }

        $module = dirname(__DIR__, 2)
            . '/resources/js/_languagePreference.mjs';
        $script = <<<'JS'
import { pathToFileURL } from 'node:url';

const preference = await import(pathToFileURL(process.argv[1]).href);
const assigned = [];
const windowRef = {
  location: {
    href: 'https://example.test/es/noticias?page=2',
    assign(href) { assigned.push(href); },
  },
};

const result = {
  relative: preference.navigateToLanguageHref(windowRef, '/en/news'),
  sameOriginAbsolute: preference.navigateToLanguageHref(
    windowRef,
    'https://example.test/eu/albisteak'
  ),
  hash: preference.navigateToLanguageHref(windowRef, '#language'),
  javascript: preference.navigateToLanguageHref(
    windowRef,
    'javascript:alert(1)'
  ),
  external: preference.navigateToLanguageHref(
    windowRef,
    'https://external.test/en'
  ),
  empty: preference.navigateToLanguageHref(windowRef, ''),
  assigned,
};

process.stdout.write(JSON.stringify(result));
JS;

        $process = new Process([
            'node',
            '--input-type=module',
            '--eval',
            $script,
            $module,
        ]);
        $process->mustRun();

        $result = json_decode(
            $process->getOutput(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertTrue($result['relative']);
        self::assertTrue($result['sameOriginAbsolute']);
        self::assertFalse($result['hash']);
        self::assertFalse($result['javascript']);
        self::assertFalse($result['external']);
        self::assertFalse($result['empty']);
        self::assertSame([
            'https://example.test/en/news',
            'https://example.test/eu/albisteak',
        ], $result['assigned']);
    }

    public function testBoundPublicNavigationSuppressesLegacyLanguagePost(): void
    {
        $node = new Process(['node', '--version']);
        $node->run();
        if (!$node->isSuccessful()) {
            self::markTestSkipped('Node.js no está disponible.');
        }

        $module = dirname(__DIR__, 2)
            . '/resources/js/_languagePreference.mjs';
        $script = <<<'JS'
import { pathToFileURL } from 'node:url';

const preference = await import(pathToFileURL(process.argv[1]).href);
const windowListeners = new Map();
const assigned = [];
const legacyPosts = [];

class ElementFixture {
  closest(selector) {
    return selector === 'a.btn_idioma'
      && this instanceof AnchorFixture
      ? this
      : null;
  }
}

class AnchorFixture extends ElementFixture {
  constructor(id, href) {
    super();
    this.id = id;
    this.href = href;
    this.target = '';
    this.attributes = new Map([['href', href]]);
    this.listeners = [];
  }

  addEventListener(type, handler, capture = false) {
    this.listeners.push({ type, handler, capture: capture === true });
  }

  removeEventListener(type, handler, capture = false) {
    this.listeners = this.listeners.filter((listener) => !(
      listener.type === type
      && listener.handler === handler
      && listener.capture === (capture === true)
    ));
  }

  getAttribute(name) {
    return this.attributes.get(name) ?? null;
  }

  hasAttribute(name) {
    return this.attributes.has(name);
  }

  dispatchClick(overrides = {}) {
    const event = {
      button: 0,
      metaKey: false,
      ctrlKey: false,
      shiftKey: false,
      altKey: false,
      target: this,
      currentTarget: null,
      defaultPrevented: false,
      propagationStopped: false,
      preventDefault() { this.defaultPrevented = true; },
      stopImmediatePropagation() { this.propagationStopped = true; },
      ...overrides,
    };

    for (const listener of windowListeners.get('click') ?? []) {
      listener(event);
      if (event.propagationStopped) return event;
    }

    const ordered = [...this.listeners].sort(
      (left, right) => Number(right.capture) - Number(left.capture)
    );
    for (const listener of ordered) {
      event.currentTarget = this;
      listener.handler(event);
      if (event.propagationStopped) break;
    }

    return event;
  }
}

const english = new AnchorFixture('en', '/en/news/the-matrix');
const spanish = new AnchorFixture('es', '/es/noticias/matrix');
const legacyHandler = (event) => {
  event.preventDefault();
  legacyPosts.push({ url: '/languages', method: 'POST' });
};
english.addEventListener('click', legacyHandler);
spanish.addEventListener('click', legacyHandler);

const windowRef = {
  Element: ElementFixture,
  HTMLAnchorElement: AnchorFixture,
  location: {
    href: 'https://example.test/es/noticias/matrix',
    assign(href) { assigned.push(href); },
  },
  addEventListener(type, handler) {
    const listeners = windowListeners.get(type) ?? [];
    listeners.push(handler);
    windowListeners.set(type, listeners);
  },
  removeEventListener(type, handler) {
    windowListeners.set(
      type,
      (windowListeners.get(type) ?? []).filter(
        (listener) => listener !== handler
      )
    );
  },
};
const documentRef = {
  readyState: 'complete',
  querySelectorAll() { return [english, spanish]; },
  addEventListener() {},
  removeEventListener() {},
};

const unbind = preference.bindLanguageNavigation(windowRef, documentRef);
const normal = english.dispatchClick();
const modified = spanish.dispatchClick({ ctrlKey: true });
const postsWhileBound = [...legacyPosts];
unbind();
const afterCleanup = english.dispatchClick();

process.stdout.write(JSON.stringify({
  assigned,
  postsWhileBound,
  legacyPosts,
  normalDefaultPrevented: normal.defaultPrevented,
  modifiedDefaultPrevented: modified.defaultPrevented,
  afterCleanupDefaultPrevented: afterCleanup.defaultPrevented,
  windowClickListeners: (windowListeners.get('click') ?? []).length,
}));
JS;

        $process = new Process([
            'node',
            '--input-type=module',
            '--eval',
            $script,
            $module,
        ]);
        $process->mustRun();

        $result = json_decode(
            $process->getOutput(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame([
            'https://example.test/en/news/the-matrix',
        ], $result['assigned']);
        self::assertSame([], $result['postsWhileBound']);
        self::assertSame([
            ['url' => '/languages', 'method' => 'POST'],
        ], $result['legacyPosts']);
        self::assertTrue($result['normalDefaultPrevented']);
        self::assertFalse($result['modifiedDefaultPrevented']);
        self::assertTrue($result['afterCleanupDefaultPrevented']);
        self::assertSame(0, $result['windowClickListeners']);

        $source = (string) file_get_contents($module);
        $binding = substr(
            $source,
            (int) strpos($source, 'export function bindLanguageNavigation')
        );
        self::assertStringNotContainsString('/languages', $binding);
        self::assertStringNotContainsString('fetch(', $binding);
    }

    public function testLanguageCatalogLoadingIsAtomicAndRejectsInvalidResponses(): void
    {
        $node = new Process(['node', '--version']);
        $node->run();
        if (!$node->isSuccessful()) {
            self::markTestSkipped('Node.js no está disponible.');
        }

        $module = dirname(__DIR__, 2)
            . '/resources/js/_languagePreference.mjs';
        $script = <<<'JS'
import { pathToFileURL } from 'node:url';

const preference = await import(pathToFileURL(process.argv[1]).href);
const calls = [];
const catalogs = await preference.loadLanguageCatalogs(
  async (url, options) => {
    const body = new URLSearchParams(options.body);
    calls.push({
      url,
      route: body.get('route'),
      lang: body.get('lang'),
      method: options.method,
      contentType: options.headers['Content-Type'],
    });
    return {
      ok: true,
      status: 200,
      async text() {
        return JSON.stringify({ route: body.get('route') });
      },
    };
  },
  ['global', 'noticias', 'global'],
  'en'
);

const rejected = async (fetcher, routes = ['global']) => {
  try {
    await preference.loadLanguageCatalogs(fetcher, routes, 'en');
    return false;
  } catch {
    return true;
  }
};

const result = {
  calls,
  catalogs,
  httpRejected: await rejected(async () => ({
    ok: false,
    status: 503,
    async text() { return '{}'; },
  })),
  jsonRejected: await rejected(async () => ({
    ok: true,
    status: 200,
    async text() { return '{'; },
  })),
  arrayRejected: await rejected(async () => ({
    ok: true,
    status: 200,
    async text() { return '[]'; },
  })),
  missingRouteRejected: await rejected(async () => ({
    ok: true,
    status: 200,
    async text() { return '{}'; },
  }), []),
};

process.stdout.write(JSON.stringify(result));
JS;

        $process = new Process([
            'node',
            '--input-type=module',
            '--eval',
            $script,
            $module,
        ]);
        $process->mustRun();

        $result = json_decode(
            $process->getOutput(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame([
            [
                'url' => '/languages',
                'route' => 'global',
                'lang' => 'en',
                'method' => 'POST',
                'contentType' =>
                    'application/x-www-form-urlencoded;charset=UTF-8',
            ],
            [
                'url' => '/languages',
                'route' => 'noticias',
                'lang' => 'en',
                'method' => 'POST',
                'contentType' =>
                    'application/x-www-form-urlencoded;charset=UTF-8',
            ],
        ], $result['calls']);
        self::assertSame([
            ['route' => 'global'],
            ['route' => 'noticias'],
        ], $result['catalogs']);
        self::assertTrue($result['httpRejected']);
        self::assertTrue($result['jsonRejected']);
        self::assertTrue($result['arrayRejected']);
        self::assertTrue($result['missingRouteRejected']);
    }

    public function testLanguageClickDoesNotGateTranslationOnCookieLad(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/resources/js/_traducciones.js'
        );

        self::assertStringContainsString('persistLanguagePreference(window.CookieLAD, language);', $source);
        self::assertStringNotContainsString("if (typeof window.CookieLAD === 'undefined')", $source);
        self::assertStringContainsString('void changeLanguage(link.id, link.href);', $source);
        self::assertStringContainsString('const token = languageRequests.next();', $source);
        self::assertStringContainsString('await traduccionClass.getInstance().traducirTodo(language, token, {historyMode, href});', $source);
        self::assertStringContainsString('if (languageRequests.isCurrent(token))', $source);
        self::assertStringContainsString('navigateToLanguageHref(window, href);', $source);
        $method = substr($source, (int) strpos($source, 'async traducirTodo(idioma, requestToken = null,'));
        $previous = -1;
        foreach ([
            'await loadLanguageCatalogs(',
            'if (!languageRequests.isCurrent(activeRequestToken))',
            "new CustomEvent('app:beforelanguagechange'",
            'this.aplicarCatalogo(',
            'history.pushState(',
            'updateLanguageMetadata(',
            'new CustomEvent("app:languagechange"',
        ] as $step) {
            $offset = strpos($method, $step);
            self::assertIsInt($offset, $step);
            self::assertGreaterThan($previous, $offset, $step);
            $previous = $offset;
        }
    }

    public function testTranslationRuntimePreservesNonLocalizedHrefForms(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/resources/js/_traducciones.js'
        );

        self::assertStringContainsString(
            'resolveLocalizedHref(pathOrigin, idioma, rawHref)',
            $source
        );

        foreach (['"/"', '"#"', '"?"', '"//"'] as $prefix) {
            self::assertStringContainsString(
                "href.startsWith({$prefix})",
                $source
            );
        }

        self::assertStringContainsString(
            '/^[a-z][a-z\\d+.-]*:/i.test(href)',
            $source
        );
        self::assertStringContainsString(
            'return `${pathOrigin}/${lang}/${href}`;',
            $source
        );
        self::assertSame(
            2,
            substr_count($source, 'this.resolveLocalizedHref('),
            'El helper debe usarse en los flujos de traducción activos'
        );
    }

    public function testTranslationRuntimeCanLocalizeAriaLabelsWithoutReplacingContent(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/resources/js/_traducciones.js'
        );

        $catalog = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/js/_languageCatalog.mjs');
        self::assertStringContainsString('resolveLanguageCatalogHref(value, origin, language, config)', $catalog);
        self::assertStringNotContainsString('innerHTML = entry.ariaLabel', $catalog);
        self::assertSame(4, substr_count(
            $source,
            'objGroupJson[dataLangValue]["ariaLabel"]'
        ));
        self::assertStringContainsString(
            "set(node, 'aria-label', entry.ariaLabel)",
            $catalog
        );
        self::assertStringNotContainsString(
            'datalang.innerHTML = entry.ariaLabel',
            $source
        );
    }

    public function testAmbiguousLegacyRoutesFollowOnlyTheLocalNavigationHref(): void
    {
        $script = <<<'JS'
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
import {createLatestLanguageRequestTracker, navigateToLanguageHref, resolveReactiveLanguagePage}
  from './resources/js/_languagePreference.mjs';

const source = readFileSync('resources/js/_traducciones.js', 'utf8');
const assigned = [];
const state = {
  URL, navigateToLanguageHref, resolveReactiveLanguagePage,
  languageRequests: createLatestLanguageRequestTracker(),
  rutas: {
    es: {'/es/templates': 'templates', '/es/showroom': 'templates'},
    eu: {'/eu/templates': 'templates', '/eu/showroom': 'templates'},
  },
  document: {body: {dataset: {showroomCategory: 'modules-sections'}}},
  window: {location: {
    origin: 'https://demo.test',
    pathname: '/es/showroom/modules-sections',
    href: 'https://demo.test/es/showroom/modules-sections',
    assign: href => assigned.push(href),
  }},
};
const runtime = vm.runInNewContext(
  source.slice(source.indexOf('class traduccionClass')) + '\nnew traduccionClass()', state
);
const target = '/eu/showroom/modules-sections?view=week#calendar';
await runtime.traducirTodo('eu', null, {href: target});
await runtime.traducirTodo('eu', null, {href: '//other.example/foreign'});
await runtime.traducirTodo('eu', null, {href: 'javascript:alert(1)'});
await runtime.traducirTodo('eu', 1, {href: target});
assert.deepEqual(assigned, ['https://demo.test' + target]);
state.window.__APP_CONFIG__ = {languagePages: {eu: {url: '/eu/agenda', route: 'agenda'}}};
assert.equal(runtime.resolveRouteContext(state.window.location.pathname, 'es', 'eu').path, '/eu/agenda');
JS;
        $process = new Process(['node', '--input-type=module', '-e', $script], dirname(__DIR__, 2));
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
    }

    public function testTranslationRuntimePreservesSegmentedShowroomRoute(): void
    {
        $root = dirname(__DIR__, 2);
        $source = (string) file_get_contents(
            $root . '/resources/js/_traducciones.js'
        );
        $shell = (string) file_get_contents(
            $root . '/stubs/App/views/_showroom.php'
        );

        self::assertStringContainsString(
            'resolveRouteContext(pathActual, currentLang, targetLang = currentLang)',
            $source
        );
        self::assertStringContainsString(
            'document.body?.dataset.showroomCategory',
            $source
        );
        self::assertStringContainsString(
            'const parentPath = decodedPath.slice(0, -(category.length + 1));',
            $source
        );
        self::assertStringContainsString(
            'path: `${targetParent.replace(/\\/$/, "")}/${category}`',
            $source
        );
        self::assertSame(2, substr_count($source, 'this.resolveRouteContext('));

        self::assertStringContainsString(
            'data-showroom-category=',
            $shell
        );
        self::assertStringContainsString(
            'data-lang="showroom_catalog_title"',
            $shell
        );
        self::assertStringContainsString(
            'data-lang="showroom_catalog_nav"',
            $shell
        );
        self::assertStringContainsString(
            'data-showroom-link="index"',
            $shell
        );
        self::assertStringNotContainsString(
            'class="showroomCatalog-nav" data-lang=',
            $shell
        );
        self::assertStringNotContainsString(
            'class="showroomCatalog-index" data-lang=',
            $shell
        );

        foreach (['es', 'en', 'eu'] as $language) {
            $catalog = json_decode(
                (string) file_get_contents(
                    $root
                    . "/stubs/App/config/languages/templates/{$language}.json"
                ),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            self::assertArrayHasKey('showroom_catalog_title', $catalog);
            self::assertArrayHasKey('showroom_catalog_intro', $catalog);
            self::assertArrayHasKey('showroom_catalog_nav', $catalog);
            self::assertArrayHasKey('showroom_catalog_index', $catalog);

            foreach ([
                'heroes',
                'particles',
                'gsap_specials',
                'common',
                'cards_grids',
                'media',
                'forms_interactive',
                'modules_sections',
            ] as $category) {
                self::assertArrayHasKey(
                    "showroom_catalog_category_{$category}_label",
                    $catalog
                );
                self::assertArrayHasKey(
                    "showroom_catalog_category_{$category}_description",
                    $catalog
                );
            }
        }
    }

    public function testShowroomLinksFollowTheLocalizedParentWithoutReload(): void
    {
        $node = new Process(['node', '--version']);
        $node->run();
        if (!$node->isSuccessful()) {
            self::markTestSkipped('Node.js no está disponible.');
        }

        $module = dirname(__DIR__, 2)
            . '/src/js/showroom/catalog-routing.mjs';
        $script = <<<'JS'
import { pathToFileURL } from 'node:url';

const routing = await import(pathToFileURL(process.argv[1]).href);
const links = [
  {
    dataset: { showroomLink: 'index' },
    setAttribute(name, value) { this[name] = value; },
  },
  {
    dataset: { showroomLink: 'heroes' },
    setAttribute(name, value) { this[name] = value; },
  },
  {
    dataset: { showroomLink: 'media' },
    setAttribute(name, value) { this[name] = value; },
  },
];
const listeners = {};
const documentRef = {
  body: { dataset: { showroomCategory: 'media' } },
  querySelectorAll() { return links; },
};
const windowRef = {
  location: { pathname: '/es/showroom/media' },
  addEventListener(name, handler) { listeners[name] = handler; },
  removeEventListener(name, handler) {
    if (listeners[name] === handler) delete listeners[name];
  },
};

const cleanup = routing.installShowroomLanguageLinks(
  windowRef,
  documentRef,
);
listeners['app:languagechange']({
  detail: { path: '/en/showroom/media' },
});

const result = {
  hrefs: links.map((link) => link.href),
  aliasBase: routing.resolveShowroomBasePath(
    '/eu/templates/forms-interactive',
    'forms-interactive',
  ),
  invalidTarget: routing.resolveShowroomLink('/en/showroom', '../private'),
  listenerBeforeCleanup:
    typeof listeners['app:languagechange'] === 'function',
};
cleanup();
result.listenerAfterCleanup =
  typeof listeners['app:languagechange'] === 'function';

process.stdout.write(JSON.stringify(result));
JS;

        $process = new Process([
            'node',
            '--input-type=module',
            '--eval',
            $script,
            $module,
        ]);
        $process->mustRun();

        $result = json_decode(
            $process->getOutput(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame([
            '/en/showroom',
            '/en/showroom/heroes',
            '/en/showroom/media',
        ], $result['hrefs']);
        self::assertSame('/eu/templates', $result['aliasBase']);
        self::assertSame('/en/showroom', $result['invalidTarget']);
        self::assertTrue($result['listenerBeforeCleanup']);
        self::assertFalse($result['listenerAfterCleanup']);
    }
}
