<?php

declare(strict_types=1);

use App\Core\Commerce\CommercePublicProduct;
use App\Core\Commerce\Http\CommercePublicItemPage;
use App\Core\Commerce\LocalizedProduct;
use App\Core\Commerce\ProductAvailabilityStatus;
use App\Core\Commerce\ProductEditorialStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CommercePublicBridgeMetadataTest extends TestCase
{
    #[DataProvider('publishedVariants')]
    public function testItemXDefaultUsesAPublishedProductAndNeverTheCatalog(
        string $locale,
        array $alternates,
        string $expectedPath
    ): void {
        $source = dirname(__DIR__, 2) . '/modules/commerce/resources/project';
        require_once $source . '/App/app/commerce/CommercePresentationAdapter.php';
        $files = new Filesystem();
        $root = sys_get_temp_dir() . '/ls-commerce-meta-' . bin2hex(random_bytes(8));
        $originalEnv = $_ENV;
        $originalServer = $_SERVER;
        $catalog = json_decode(file_get_contents($source . '/App/config/languages/commerce/es.json'), true, 512, JSON_THROW_ON_ERROR);
        $globalKeys = [...array_keys($catalog), 'lang', 'url', 'urlWithQuery'];
        $saved = [];
        foreach ($globalKeys as $key) {
            $saved[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
        }

        try {
            $files->dumpFile($root . '/App/config/langs.php', "<?php return ['es', 'eu'];");
            $files->dumpFile($root . '/App/config/modules/commerce.php', "<?php return ['public' => ['enabled' => true], 'public_paths' => ['es' => '/es/comercio', 'eu' => '/eu/merkataritza']];");
            // Use the canonical adapter loaded above; never redeclare it per fixture.
            $files->dumpFile($root . '/App/app/commerce/CommercePresentationAdapter.php', '<?php');
            $files->copy($source . '/App/app/_moduleCommercePublic.php', $root . '/App/app/_moduleCommercePublic.php');
            foreach (['es', 'eu'] as $language) {
                $files->dumpFile($root . '/App/config/languages/global/' . $language . '.json', '{}');
                $files->copy($source . '/App/config/languages/commerce/' . $language . '.json', $root . '/App/config/languages/commerce/' . $language . '.json');
            }
            $_ENV = ['RAIZ' => 'http://localhost:1309', 'DEV_MODE' => '1', 'LANG_DEFAULT_PREFIX' => '0', 'URL_TRAILING_SLASH' => '1'];
            $_SERVER['REQUEST_URI'] = $alternates[$locale];
            $product = new LocalizedProduct(
                '10000000-0000-4000-8000-000000000001', 'REF-1',
                $locale, $locale, false, 'Product', 'product', 'Summary', 'Description',
                null, null, ProductEditorialStatus::ACTIVE, ProductAvailabilityStatus::AVAILABLE,
                null, rtrim($alternates[$locale], '/'), 1
            );
            $page = new CommercePublicItemPage(
                new CommercePublicProduct($product, [], [], [], []),
                'http://localhost:1309' . $alternates[$locale],
                'index, follow', $alternates, '/comercio/', '/comercio/inquiry/', null,
                publicProductPath: $alternates[$locale]
            );
            $metadata = (static function (string $hook, CommercePublicItemPage $commerceItemPage): array {
                $commerceSurface = 'item';
                require $hook;
                return $pageMeta;
            })($root . '/App/app/_moduleCommercePublic.php', $page);
            self::assertSame('http://localhost:1309' . $expectedPath, $metadata['x_default']);
            self::assertSame('http://localhost:1309' . $alternates[$locale], $metadata['canonical']);
            self::assertContains($metadata['x_default'], $metadata['alternates']);
            self::assertNotSame('http://localhost:1309/comercio/', $metadata['x_default']);
        } finally {
            $_ENV = $originalEnv;
            $_SERVER = $originalServer;
            foreach ($saved as $key => [$exists, $value]) {
                if ($exists) {
                    $GLOBALS[$key] = $value;
                } else {
                    unset($GLOBALS[$key]);
                }
            }
            $files->remove($root);
        }
    }

    public static function publishedVariants(): array
    {
        $both = ['es' => '/comercio/mesa/', 'eu' => '/eu/merkataritza/mahai/'];
        return [
            'default-published' => ['es', $both, $both['es']],
            'current-eu-default-published' => ['eu', $both, $both['es']],
            'only-eu-published' => ['eu', ['eu' => $both['eu']], $both['eu']],
        ];
    }
}
