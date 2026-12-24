<?php

declare(strict_types=1);

use App\CommercePresentation\CommerceProductViewModel;
use App\CommercePresentation\CommerceStockCard;
use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class CommerceStock01Test extends TestCase
{
    private array $backup = [];
    private string $previousRoot;
    private string $moduleRoot;

    protected function setUp(): void
    {
        $this->previousRoot = Paths::projectRoot();
        $this->moduleRoot = dirname(__DIR__, 2) . '/modules/commerce/resources/project';
        Paths::setProjectRoot($this->moduleRoot);
        require_once $this->moduleRoot . '/App/app/commerce/CommercePresentationAdapter.php';
        require_once $this->moduleRoot . '/App/app/commerce/CommerceStockCard.php';
    }

    private function loadCopy(string $locale, int $index): void
    {
        $file = dirname(__DIR__, 2) . '/stubs/App/config/languages/templates/' . $locale . '.json';
        $copy = json_decode(file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        foreach ($copy as $name => $entry) {
            if (!str_starts_with($name, 'sectionCommerceStock01_00_')) {
                continue;
            }
            $key = str_replace('_00_', sprintf('_%02d_', $index), $name);
            if (!array_key_exists($key, $this->backup)) {
                $this->backup[$key] = $GLOBALS[$key] ?? null;
            }
            $GLOBALS[$key] = $entry;
        }
    }

    protected function tearDown(): void
    {
        Paths::setProjectRoot($this->previousRoot);
        foreach ($this->backup as $key => $original) {
            if ($original === null) {
                unset($GLOBALS[$key]);
            } else {
                $GLOBALS[$key] = $original;
            }
        }
    }

    private function product(
        int $position,
        bool $enabled = true,
        string $sku = 'SKU',
        string $media = ''
    ): CommerceProductViewModel {
        return new CommerceProductViewModel(
            'item-' . $position, '/es/item-' . $position, 'Product <b>"' . $position . '"</b>',
            '', '', $sku, 'Disponible', 'Consultar', $media, 'A & B', '',
            [], [], $enabled
        );
    }

    private function params(string $locale): array
    {
        $this->loadCopy($locale, 0);
        return [
            'items_data' => [new CommerceStockCard($this->product(1), placeholder: '/media/placeholder.svg'), $this->product(2), $this->product(3, false), $this->product(4)],
            'selected_items' => ['item-2'],
            'locale' => $locale,
            'catalog_path' => "/$locale/products",
            'empty_path' => "/$locale/contact",
        ];
    }

    private function inspect(string $html): DOMXPath
    {
        self::assertNotSame('', $html);
        self::assertDoesNotMatchRegularExpression('/\{[a-z-]+}/', $html);
        $dom = new DOMDocument();
        self::assertTrue($dom->loadHTML('<!doctype html><meta charset="utf-8">' . $html, LIBXML_NOERROR));
        return new DOMXPath($dom);
    }

    public function testQuantityHeadingLevelsAndEmptyContact(): void
    {
        $params = $this->params('eu');
        $this->loadCopy('eu', 3);
        self::assertSame('', controller('sectionCommerceStock01', 3, ['items' => 0] + $params));
        self::assertSame('', controller('sectionCommerceStock01', 3, ['items_data' => [null]] + $params));
        $empty = $this->inspect(controller('sectionCommerceStock01', 3, ['items_data' => []] + $params));
        self::assertSame($params['empty_path'], $empty->evaluate('string(//a[span[@data-lang="sectionCommerceStock01_03_empty"]]/@href)'));
        self::assertSame(0, $empty->query('//form|//article')->length);
        self::assertSame(0, $empty->query('//section//*[@class]')->length);

        foreach ([1 => 1, 2 => 2, 3 => 3, 4 => 3] as $limit => $count) {
            $page = $this->inspect(controller('sectionCommerceStock01', 3, [
                'items' => $limit,
                'header_level' => 3,
                '{classVar}' => 'featured',
                '{content}' => '<script>ignored</script>',
            ] + $params));
            self::assertSame("sectionCommerceStock01 sectionCommerceStock01--items-$count featured", $page->evaluate('string(//section/@class)'));
            self::assertSame(0, $page->query('//section//*[@class]')->length);
            self::assertSame(1, $page->query('//section//header/h3[@data-lang="sectionCommerceStock01_03_stock"]')->length);
            self::assertSame($count, $page->query('//article//h4')->length);
            self::assertSame(0, $page->query('//b|//script')->length);
            self::assertSame('Product <b>"1"</b>', $page->evaluate('string(//article[1]//h4/span[1])'));
        }
    }

    public function testCallerCannotOverrideTheRenderedCardCountOrInjectAttributes(): void
    {
        $params = $this->params('en');
        foreach (['sectionCommerceStock01--items-3', 'featured" onclick="x'] as $value) {
            $page = $this->inspect(controller('sectionCommerceStock01', 0, [
                'items' => 1,
                '{count}' => '3',
                '{classVar}' => $value,
            ] + $params));
            self::assertSame('sectionCommerceStock01 sectionCommerceStock01--items-1', $page->evaluate('string(//section/@class)'));
            self::assertSame(0, $page->query('//*[@onclick]')->length);
        }
    }

    public function testSelectedAndAvailableProductsUseNativeCommercePostsInAllSampleLocales(): void
    {
        foreach (['es', 'eu', 'en'] as $locale) {
            $page = $this->inspect(controller('sectionCommerceStock01', 0, $this->params($locale)));
            self::assertSame(1, $page->query('//section//h2')->length);
            self::assertSame(3, $page->query('//article//h3')->length);
            self::assertSame(2, $page->query('//form[@method="post" and @data-commerce-interest-form]')->length);
            self::assertSame(1, $page->query('//article[3]/button[@disabled]')->length);
            self::assertSame(0, $page->query('//*[@data-commerce-development-fixture]')->length);
            self::assertSame(1, $page->query('//article[1]//img[@alt=""]')->length);
            self::assertSame(0, $page->query('//article[2]//img')->length);
            self::assertSame(1, $page->query('//article[1]//button//span[@data-lang="sectionCommerceStock01_00_add"]')->length);
            self::assertSame(1, $page->query('//article[2]//button//span[@data-lang="sectionCommerceStock01_00_remove"]')->length);
            foreach ($page->query('//article//button') as $button) {
                $ids = explode(' ', $button->getAttribute('aria-labelledby'));
                self::assertCount(2, $ids);
                self::assertSame(1, $page->query("./span[@id='{$ids[0]}']", $button)->length);
                self::assertSame(1, $page->query("ancestor::article//h3/span[@id='{$ids[1]}']", $button)->length);
            }
            foreach ([1 => 'add', 2 => 'remove'] as $index => $action) {
                $form = "//article[$index]/form";
                self::assertSame('/_liquidstack/commerce/basket/' . $action, $page->evaluate("string($form/@action)"));
                self::assertSame("item-$index", $page->evaluate("string($form/input[@name='product']/@value)"));
                self::assertSame($locale, $page->evaluate("string($form/input[@name='locale']/@value)"));
                self::assertSame("/$locale/products", $page->evaluate("string($form/input[@name='return_to']/@value)"));
                self::assertSame($index === 2 ? 'true' : 'false', $page->evaluate("string($form/button/@aria-pressed)"));
            }
        }
    }

    public function testOptionalMediaAndShiftedHeadingsKeepTheCatalogueAsSource(): void
    {
        $params = $this->params('es');
        foreach (['', '//invalid.example/asset.avif', '/media/official.avif'] as $image) {
            $params['items_data'] = [$this->product(1, media: $image)];
            $params['{header-primary}'] = '<h5>Title</h5>';
            $page = $this->inspect(controller('sectionCommerceStock01', 0, $params));
            self::assertSame(1, $page->query('//section//h5')->length);
            self::assertSame(1, $page->query('//article//h6')->length);
            self::assertSame(0, $page->query('//article//img[@data-lang]|//article//h6/span[@data-lang]')->length);
            self::assertSame($image === '/media/official.avif' ? 1 : 0, $page->query('//figure')->length);
            if ($image === '/media/official.avif') {
                self::assertSame($image, $page->evaluate('string(//article//img/@src)'));
                self::assertSame('A & B', $page->evaluate('string(//article//img/@alt)'));
            }
        }
    }

    private function renderShowroom(string $showroomLanguage, string $showroomBasePath, ?string $commerceShowroomBasePathOverride = null): DOMXPath
    {
        $query = $_GET;
        $_GET = [];
        ob_start();
        try {
            require $this->moduleRoot . '/App/views/showroom/_commerce.php';
            $html = ob_get_contents();
        } finally {
            ob_end_clean();
            $_GET = $query;
        }
        $dom = new DOMDocument();
        self::assertTrue($dom->loadHTML('<!doctype html><meta charset="utf-8">' . $html, LIBXML_NOERROR));
        return new DOMXPath($dom);
    }

    public function testShowroomIsIsolatedFromCommerceAndUsesEditableDummyFields(): void
    {
        foreach (['en', 'eu', 'es'] as $locale) {
            $this->loadCopy($locale, 0);
            foreach (['showroom', 'templates'] as $alias) {
                $base = "/$locale/$alias";
                $page = $this->renderShowroom($locale, $base);
                $matches = $page->query('//section[@data-stock-showroom]');
                self::assertSame(1, $matches->length);
                $stock = $matches->item(0);
                self::assertSame(0, $page->query('.//form|.//input|ancestor::section', $stock)->length);
                self::assertSame(3, $page->query('.//button[@type="button"]', $stock)->length);
                self::assertStringContainsString('sectionCommerceStock01', $page->evaluate('string(.//h2)', $stock));
                self::assertSame("$base/commerce#sectionCommerceCatalog01-00", $page->evaluate('string(.//header/a/@href)', $stock));
                self::assertSame("$base/commerce#showroom-commerce-item", $page->evaluate('string(.//article/a/@href)', $stock));
                foreach (['sectionCommerceCatalog01-00', 'showroom-commerce-item'] as $anchor) {
                    self::assertSame(1, $page->query("//*[@id='$anchor']")->length);
                }
                foreach (['a', 'b', 'c'] as $letter) {
                    $prefix = "sectionCommerceStock01_00_{$letter}_";
                    $src = $page->evaluate("string(.//img[@data-lang='{$prefix}image']/@src)", $stock);
                    self::assertStringStartsWith('/assets/img/dummy/', $src);
                    self::assertFileExists(dirname(__DIR__, 2) . '/resources/' . substr($src, strlen('/assets/')));
                    foreach (['title', 'price'] as $field) {
                        self::assertNotSame('', $page->evaluate("string(.//span[@data-lang='{$prefix}{$field}'])", $stock));
                    }
                }
            }

            // The public catalog fallback reuses this partial but has neither
            // the templates locale nor the showroom JS and must skip stock.
            $path = "/$locale/catalog";
            $public = $this->renderShowroom($locale, "/$locale/showroom", $path);
            self::assertSame(0, $public->query('//section[@data-stock-showroom]')->length);
            self::assertSame(1, $public->query('//*[@id="sectionCommerceCatalog01-00"]')->length);
            self::assertNotSame(0, $public->query("//form[@action='$path']")->length);
        }
    }

    public function testAdditionalLocaleAndCustomBasketPathsAreIndependentOfTheProject(): void
    {
        $this->loadCopy('en', 4);
        $params = [
            'locale' => 'en-gb',
            'items_data' => [$this->product(1), $this->product(2)],
            'selected_items' => ['item-2'],
            'catalog_path' => '/en-gb/products',
            'return_to' => '/en-gb/products/special',
            'basket_add_path' => '/basket/add',
            'basket_remove_path' => '/basket/remove',
        ];
        $page = $this->inspect(controller('sectionCommerceStock01', 4, $params));
        self::assertSame('/basket/add', $page->evaluate('string(//article[1]/form/@action)'));
        self::assertSame('/basket/remove', $page->evaluate('string(//article[2]/form/@action)'));
        self::assertSame(2, $page->query('//input[@name="locale" and @value="en-gb"]')->length);
        self::assertSame(2, $page->query('//input[@name="return_to" and @value="/en-gb/products/special"]')->length);
        foreach (['return_to', 'basket_add_path', 'basket_remove_path', 'catalog_path'] as $key) {
            self::assertSame('', controller('sectionCommerceStock01', 4, [$key => '//invalid.example'] + $params));
        }
    }

    public function testPreviewListenersSurviveReinitializationWithoutChangingPublicForms(): void
    {
        $process = new Process(['node', __DIR__ . '/fixtures/stock-preview.test.mjs']);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());
    }
}
