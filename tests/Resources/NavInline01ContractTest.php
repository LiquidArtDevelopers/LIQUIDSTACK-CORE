<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

use function App\Core\Support\controller;

final class NavInline01ContractTest extends TestCase
{
    private string $previousRoot;
    private array $environment;
    private array $originals = [];

    protected function setUp(): void
    {
        $this->previousRoot = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/stubs');
        $this->environment = $_ENV;
        $_ENV['RAIZ'] = '/';
        $_ENV['DEV_MODE'] = 'true';
    }

    protected function tearDown(): void
    {
        foreach ($this->originals as $key => [$present, $value]) {
            if ($present) {
                $GLOBALS[$key] = $value;
            } else {
                unset($GLOBALS[$key]);
            }
        }
        Paths::setProjectRoot($this->previousRoot);
        $_ENV = $this->environment;
    }

    private function bind(string $key, mixed $record): void
    {
        $this->originals[$key] ??= [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
        $GLOBALS[$key] = $record;
    }

    private function dom(string $html): DOMXPath
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($document);
    }

    public function testTheCommonShowroomRendersEditableLocalizedNavigation(): void
    {
        foreach (['es', 'eu', 'en'] as $locale) {
            $catalog = json_decode((string) file_get_contents(Paths::appPath() . "/config/languages/templates/{$locale}.json"),
                false, 512, JSON_THROW_ON_ERROR);
            foreach ($catalog as $key => $record) {
                $this->bind($key, $record);
            }
            ob_start();
            try {
                require Paths::appPath() . '/views/showroom/_common.php';
                $html = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            $xpath = $this->dom($html);
            $nav = '//nav[@data-lang="navInline01_80_aria"]';
            self::assertCount(1, $xpath->query($nav), $locale);
            self::assertSame($catalog->navInline01_80_aria->ariaLabel, $xpath->evaluate("string($nav/@aria-label)"));
            $toggle = $nav . '//button[@data-nav-toggle and @aria-expanded="false" and @type="button"]';
            self::assertSame($catalog->navInline01_80_toggle->ariaLabel, $xpath->evaluate("string($toggle/@aria-label)"));
            self::assertSame('navInline01_80-links', $xpath->evaluate("string($toggle/@aria-controls)"));
            self::assertSame('navInline01_80-links', $xpath->evaluate("string($nav/div/ul/@id)"));
            self::assertCount(5, $xpath->query("$nav/div/ul/li/a[@href]"));
            self::assertCount(9, $xpath->query("$nav/descendant-or-self::*[@data-lang]"));
            self::assertSame($catalog->navInline01_80_brand_link->href, $xpath->evaluate("string($nav/div/a/@href)"));
            self::assertSame($catalog->navInline01_80_brand_img->alt, $xpath->evaluate("string($nav/div/a/img/@alt)"));
            foreach (range('a', 'e') as $letter) {
                $key = "navInline01_80_{$letter}_link";
                $link = $nav . '/div/ul/li/a[@data-lang="' . $key . '" and @data-lang-format="text"]';
                self::assertNotSame('', trim($catalog->{$key}->text));
                self::assertSame($catalog->{$key}->text, $xpath->evaluate("string($link)"), $locale . ' ' . $key);
                self::assertSame($catalog->{$key}->title, $xpath->evaluate("string($link/@title)"));
                self::assertSame($catalog->{$key}->href, $xpath->evaluate("string($link/@href)"));
            }
        }
        $root = dirname(__DIR__, 2);
        $js = (string) file_get_contents($root . '/src/js/showroom/common.js');
        self::assertStringContainsString('../resources/_navInline01.js', $js);
        self::assertStringContainsString('initNavInline01()', $js);
        self::assertStringContainsString('../resources/navInline01', (string) file_get_contents($root . '/src/scss/showroom/common.scss'));
    }

    public function testLabelsAndDestinationsAreEscapedWhileOnlyTheActionsSlotAllowsHtml(): void
    {
        $copy = 'A & B "mobile" <em>Demo</em>';
        $href = '/shop/?a=1&b=2';
        $this->bind('navInline01_41_aria', (object) ['ariaLabel' => $copy]);
        $this->bind('navInline01_41_toggle', (object) ['ariaLabel' => $copy]);
        $this->bind('navInline01_41_brand_link', (object) ['href' => '/', 'title' => $copy]);
        $this->bind('navInline01_41_brand_img', (object) ['src' => '/brand.svg', 'alt' => $copy, 'width' => 130, 'height' => 50]);
        $this->bind('navInline01_41_a_link', (object) ['text' => 'Invisible', 'href' => '']);
        $this->bind('navInline01_41_b_link', (object) ['text' => $copy, 'title' => $copy, 'href' => $href]);
        $this->bind('navInline01_41_c_link', (object) ['text' => 'More', 'href' => '#more']);
        $this->bind('navInline01_41_d_link', (object) ['text' => 'Docs', 'href' => 'https://example.com/']);
        $slot = '<details><summary>Account</summary><a href="/profile/">Profile</a></details>';
        $html = controller('navInline01', 41, ['active' => 1, 'modifier' => 'theme-dark', '{actions}' => $slot]);
        self::assertStringContainsString($slot, $html);
        self::assertStringContainsString('href="/shop/?a=1&amp;b=2"', $html);
        self::assertStringNotContainsString('<em>', $html);
        self::assertDoesNotMatchRegularExpression('/\{[a-z-]+\}/i', $html);
        $xpath = $this->dom($html);
        self::assertSame('navInline01 theme-dark', $xpath->evaluate('string(//nav/@class)'));
        self::assertCount(3, $xpath->query('//nav/div/ul/li/a'));
        self::assertCount(1, $xpath->query('//nav//a[@aria-current="page"]'));
        self::assertSame($href, $xpath->evaluate('string(//a[@aria-current="page"]/@href)'));
        foreach (['//nav/@aria-label', '//button/@aria-label', '//img/@alt', '//a[@aria-current]', '//a[@aria-current]/@title'] as $field) {
            self::assertSame($copy, $xpath->evaluate("string($field)"));
        }
        self::assertCount(1, $xpath->query('//img[@width="130" and @height="50"]'));
        self::assertSame('', controller('navInline01', 41, ['items' => 0]));
        self::assertSame('', controller('navInline01', 41, ['items' => 1]));
        self::assertSame(1, substr_count(controller('navInline01', 41, ['items' => 2]), '<li>'));
    }

    public function testIncompleteItemsAndInvalidDestinationsDoNotBecomeLinks(): void
    {
        $this->bind('navInline01_42_brand_link', (object) ['href' => '/']);
        foreach (['javascript:void(0)', '//outside.test', '/\\outside', '/%0a', 'https://a:b@example.org', '/bad"target'] as $url) {
            $this->bind('navInline01_42_a_link', (object) ['text' => 'Bad', 'href' => $url]);
            self::assertSame('', controller('navInline01', 42, ['items' => 1]));
        }
        $this->bind('navInline01_42_brand_img', (object) ['src' => '#fragment', 'alt' => 'Brand']);
        $this->bind('navInline01_42_a_link', (object) ['text' => '  ', 'href' => '/']);
        $this->bind('navInline01_42_b_link', (object) ['text' => 'Page', 'href' => '/page/']);
        $html = controller('navInline01', 42, ['items' => 2, 'active' => 0, 'modifier' => 'bad" class="other']);
        self::assertSame(1, substr_count($html, '<li>'));
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('aria-current', $html);
        self::assertStringNotContainsString('other', $html);
    }

    public function testMobileNavigationFocusClosingAndCleanup(): void
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null || !function_exists('proc_open')) {
            self::markTestSkipped('Node.js and proc_open are required to exercise the navigation runtime.');
        }
        $process = new Process([$node, '--input-type=module', '-'], dirname(__DIR__, 2));
        $process->setInput(<<<'JS'
            import assert from 'node:assert/strict';
            import {readFileSync} from 'node:fs';
            const source = readFileSync('resources/js/_navInline01.js').toString('base64');
            const {default: init} = await import('data:text/javascript;base64,' + source);
            const mobile = new EventTarget();
            globalThis.matchMedia = () => mobile;
            globalThis.document = new EventTarget();
            const nav = new EventTarget();
            const toggle = new EventTarget();
            const attrs = new Map([['aria-controls','links'], ['aria-expanded','false']]);
            toggle.getAttribute = key => attrs.get(key);
            toggle.setAttribute = (key, value) => attrs.set(key, value);
            let focused;
            const first = {focus: () => { focused = first; }};
            const summary = {focus: () => { focused = summary; }};
            const details = {open:false};
            toggle.focus = () => { focused = toggle; };
            const list = {id:'links', querySelector: () => first, contains: target => target === first};
            nav.contains = target => target === first || target === toggle;
            nav.dataset = {};
            nav.querySelector = query => ({
                '[data-nav-toggle]': toggle, 'ul[id]': list, 'details[open] > summary': details.open ? summary : null
            })[query];
            nav.querySelectorAll = () => details.open ? [details] : [];
            document.querySelectorAll = selector => selector === '.navInline01' ? [nav] : [];
            const expanded = () => attrs.get('aria-expanded');
            const click = () => toggle.dispatchEvent(new Event('click'));
            const escape = () => nav.dispatchEvent(Object.assign(new Event('keydown'), {key:'Escape'}));
            const cleanup = init();
            init()(); // Reinitialization must not attach duplicate handlers or dispose another owner's instance.
            assert.equal(nav.dataset.navReady, 'true');
            click();
            assert.equal(expanded(), 'true');
            assert.equal(focused, first);
            escape();
            assert.equal(expanded(), 'false');
            assert.equal(focused, toggle);
            details.open = true;
            escape();
            assert.equal(focused, summary);
            assert.equal(details.open, false);
            for (const [target, event] of [[document,'click'], [document,'focusin'], [mobile,'change']]) {
                click();
                assert.equal(expanded(), 'true');
                target.dispatchEvent(new Event(event));
                assert.equal(expanded(), 'false');
            }
            click();
            cleanup();
            assert.equal(expanded(), 'false');
            assert.equal(nav.dataset.navReady, undefined);
            click();
            assert.equal(expanded(), 'false');
            const dispose = init();
            click();
            assert.equal(expanded(), 'true');
            dispose();
            JS);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
    }
}
