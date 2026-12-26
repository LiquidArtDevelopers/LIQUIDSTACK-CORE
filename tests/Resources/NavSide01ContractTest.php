<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;

use function App\Core\Support\controller;

final class NavSide01ContractTest extends TestCase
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
        unset($_ENV['URL_TRAILING_SLASH']);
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

    public function testEditableShowroomAndInstanceSeparation(): void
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
            $doc = new DOMDocument('1.0', 'UTF-8');
            $doc->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $html . controller('navSide01')
                . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($doc);
            foreach (['80', '00'] as $pad) {
                $id = 'navSide01-' . $pad;
                $prefix = 'navSide01_' . $pad . '_';
                $panel = '//dialog[@id="' . $id . '" and @popover="auto"]';
                self::assertCount(1, $xpath->query($panel), $locale);
                self::assertCount(1, $xpath->query('//button[@data-side-open and @aria-controls="' . $id . '"]'));
                self::assertCount(2, $xpath->query('//button[@popovertarget="' . $id . '"]'));
                self::assertCount(5, $xpath->query($panel . '/nav/ul/li/a'));
                foreach (['open', 'close', 'a_link', 'b_link', 'c_link', 'd_link', 'e_link'] as $suffix) {
                    $key = $prefix . $suffix;
                    $target = '//*[@data-lang="' . $key . '" and @data-lang-format="text"]';
                    self::assertSame($catalog->{$key}->text, $xpath->evaluate("string($target)"), $key);
                    if (str_ends_with($key, '_link')) {
                        self::assertSame($catalog->{$key}->title, $xpath->evaluate("string($target/@title)"));
                        self::assertSame($catalog->{$key}->href, $xpath->evaluate("string($target/@href)"));
                    }
                }
            }
        }
        $root = dirname(__DIR__, 2);
        $js = file_get_contents($root . '/src/js/showroom/common.js');
        self::assertSame(1, substr_count($js, 'initNavSide01()'));
        self::assertStringContainsString('disposeSide?.()', $js);
        self::assertStringContainsString('../resources/navSide01', file_get_contents($root . '/src/scss/showroom/common.scss'));
    }

    public function testTrustedSlotsAndSafeVariableLinks(): void
    {
        $this->bind('navSide01_52_open', (object) ['text' => '<em>Open</em>']);
        $this->bind('navSide01_52_close', (object) ['text' => 'Close']);
        foreach (['javascript:void(0)', '//outside.test', '/\\outside', '/%0a', 'https://a:b@example.org', '/bad"target'] as $url) {
            $this->bind('navSide01_52_a_link', (object) ['text' => 'Invalid', 'href' => $url]);
            self::assertSame('', controller('navSide01', 52, ['items' => 1]));
        }
        foreach (range('a', 'z') as $letter) {
            $this->bind("navSide01_52_{$letter}_link", (object) [
                'text' => '<em>Page</em>', 'title' => 'A & "B"', 'href' => '/index/?a=1&b=2',
            ]);
        }
        self::assertSame('', controller('navSide01', 52, ['items' => 0]));
        self::assertSame(1, substr_count(controller('navSide01', 52, ['items' => 1]), '<li>'));
        $html = controller('navSide01', 52, [
            'items' => 30, 'active' => 25, 'modifier' => 'bad" class="other', '{panel-id}' => 'other',
            '{links}' => '<em>other</em>', '{top}' => '<b>Brand</b>', '{footer}' => '<p>Credit</p>',
        ]);
        self::assertSame(26, substr_count($html, '<li>'));
        self::assertSame(1, substr_count($html, 'aria-current="page"'));
        self::assertStringContainsString('href="/index/?a=1&amp;b=2"', $html);
        self::assertStringContainsString('title="A &amp; &quot;B&quot;"', $html);
        self::assertStringContainsString('<b>Brand</b>', $html);
        self::assertStringContainsString('<p>Credit</p>', $html);
        self::assertStringNotContainsString('other', $html);
        self::assertStringNotContainsString('<em>', $html);
        self::assertDoesNotMatchRegularExpression('/\{[a-z-]+\}/i', $html);
    }
}
