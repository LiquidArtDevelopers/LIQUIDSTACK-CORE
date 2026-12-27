<?php

declare(strict_types=1);

use App\CommercePresentation\CommerceCatalogQuery;
use App\CommercePresentation\CommerceCatalogViewModel;
use App\CommercePresentation\CommerceSelection;
use App\Core\Commerce\CommercePublicMediaReference;
use App\CommercePresentation\CommerceItemViewModel;
use App\CommercePresentation\CommercePresentationAdapterInterface;
use App\CommercePresentation\CommerceProductViewModel;
use App\Core\Commerce\Http\CommercePublicMediaRoute;
use PHPUnit\Framework\TestCase;

final class CommerceSelectionTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/modules/commerce/resources/project/App/app/commerce/CommerceSelection.php';
    }

    private function product(string $id, string $path, bool $available = true, string $src = ''): CommerceProductViewModel
    {
        return new CommerceProductViewModel(
            $id, $path, "Modelo $id", '', '', 'REF-' . strtoupper($id), 'Disponible', 'Consultar',
            $src, '', '', [], [], $available
        );
    }

    /** @param list<CommerceProductViewModel> $products */
    private function adapter(string $lang, array $products): CommercePresentationAdapterInterface
    {
        $adapter = $this->createMock(CommercePresentationAdapterInterface::class);
        $adapter->expects(self::once())->method('catalog')->with($lang, null)->willReturn(
            new CommerceCatalogViewModel($products, '', '', '', [], CommerceCatalogQuery::fromInput([]))
        );
        $adapter->expects(self::never())->method('inquiry');
        $adapter->expects(self::never())->method('item');
        return $adapter;
    }

    private function photo(int $id, string $role = 'gallery', string $locale = 'es', bool $portrait = false): CommercePublicMediaReference
    {
        $uuid = sprintf('b273bbcc-b6ea-4141-bac7-%012d', $id);
        $variants = [];
        foreach ([480, 900] as $width) {
            $variants[] = ['width' => $width, 'height' => $width / 3 * ($portrait ? 4 : 2),
                'path' => CommercePublicMediaRoute::path($uuid, $width)];
        }
        return new CommercePublicMediaReference(
            $uuid, $role, $id, $locale, $locale, false, "Foto $id \" & <test>", '<script>Foto</script>', $variants
        );
    }

    public function testLimitDoesNotAffectTheBasketOrRequestDatabaseAccessForEmptyCookies(): void
    {
        $items = [$this->product('a', '/en/products/a'), $this->product('b', '/en/products/b')];
        $catalog = new CommerceCatalogViewModel($items, '', '', '', [], CommerceCatalogQuery::fromInput([]), basketProductIds: ['b']);
        self::assertSame([[$items[0]], ['b']], CommerceSelection::fromCatalog($catalog, 1));
        self::assertSame([[], ['b']], CommerceSelection::fromCatalog($catalog, -1));
        self::assertSame([[], []], CommerceSelection::load('/missing', 'en', false, []));
    }

    public function testRelatedKeepsPublicOrderAndExcludesTheCurrentProductDuplicatesAndOtherLanguages(): void
    {
        $current = $this->product('a', '/en/products/a');
        $item = new CommerceItemViewModel($current, '/en/products', '/en/products/list', []);
        $second = $this->product('b', '/en/products/b');
        $third = $this->product('c', '/en/products/c');
        $adapter = $this->adapter('en', [
            $current, $this->product('a', '/en/products/alias'), $this->product('aa', '/en/products/a/'),
            $this->product('de', '/de/products/de'), $this->product('x', '/en/products/x', false),
            $second, $this->product('dupe', '/en/products/b/'), $this->product('d', '/en/products/d'),
            $this->product('list', '/en/products/list'), $third,
        ]);
        self::assertSame([], CommerceSelection::related(__DIR__, $item, 'eu', $adapter));
        self::assertSame([$second, $third], CommerceSelection::related(
            __DIR__, $item, 'en', $adapter, static fn ($product): bool => $product->id() !== 'd'
        ));
    }

    public function testGalleryExcludesCoversAndDeduplicatesByPublicId(): void
    {
        $photo = $this->photo(2, portrait: true);
        $items = CommerceSelection::gallery([$this->photo(1, 'cover'), $photo, $photo]);
        self::assertCount(1, $items);
        self::assertSame([900, 1200], [$items[0]['width'], $items[0]['height']]);
        self::assertSame(CommercePublicMediaRoute::path($photo->publicId(), 900), $items[0]['src']);
        self::assertStringContainsString('480w, ', $items[0]['srcset']);
        self::assertSame($photo->altText(), $items[0]['alt']);
    }
}
