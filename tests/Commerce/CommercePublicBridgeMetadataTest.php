<?php

declare(strict_types=1);

use App\Core\Commerce\CategoryLocalizationDraft;
use App\Core\Commerce\CommerceCatalogService;
use App\Core\Commerce\CommercePublicProduct;
use App\Core\Commerce\Http\CommercePublicItemPage;
use App\Core\Commerce\LocalizedProduct;
use App\Core\Commerce\Persistence\CommerceTableNames;
use App\Core\Commerce\Persistence\PdoCommerceCatalogRepository;
use App\Core\Commerce\ProductAvailabilityStatus;
use App\Core\Commerce\ProductEditorialStatus;
use App\Core\Commerce\ProductLocalizationDraft;
use App\Core\Modules\Commerce\CommerceMigrationProvider;
use App\Core\Modules\Migrations\MigrationScope;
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
        $product = new LocalizedProduct(
            '10000000-0000-4000-8000-000000000001', 'REF-1',
            $locale, $locale, false, 'Product', 'product', 'Summary', 'Description',
            null, null, ProductEditorialStatus::ACTIVE, ProductAvailabilityStatus::AVAILABLE,
            null, rtrim($alternates[$locale], '/'), 1
        );
        $metadata = $this->renderMetadata($product, $locale, $alternates);
        self::assertSame('http://localhost:1309' . $expectedPath, $metadata['x_default']);
        self::assertSame('http://localhost:1309' . $alternates[$locale], $metadata['canonical']);
        self::assertContains($metadata['x_default'], $metadata['alternates']);
        self::assertNotSame('http://localhost:1309/comercio/', $metadata['x_default']);
    }

    #[DataProvider('productDescriptions')]
    public function testPublishedItemUsesTheBestAvailableDescription(
        ?string $summary,
        ?string $description,
        ?string $seo,
        string $expected
    ): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $scope = MigrationScope::forTablePrefix('commerce', 'ls_commerce_');
        foreach (CommerceMigrationProvider::migrations() as $migration) {
            if ($migration->targetScopeModuleId() === 'webadmin') {
                continue;
            }
            foreach ($migration->statementsFor('sqlite', $scope) as $sql) {
                $pdo->exec($sql);
            }
        }
        $repository = new PdoCommerceCatalogRepository(
            $pdo,
            CommerceTableNames::fromPdo($pdo, 'ls_commerce_')
        );
        $catalog = new CommerceCatalogService($repository, 'es', ['es']);
        $now = new DateTimeImmutable('2026-01-01 10:00:00 UTC');
        $category = $catalog->createCategory(
            CategoryLocalizationDraft::source('es', 'Mesas', 'mesas'), null, $now
        );
        $item = $catalog->createProduct(
            ProductLocalizationDraft::source(
                'es', 'Mesa', 'mesa', $summary, $description, null, $seo
            ),
            'REF-1', null, $now
        );
        $id = $item->publicId();
        $catalog->assignCategories($id, [$category], $category, $now);
        $published = $catalog->activateProduct(
            $id, $catalog->product($id, 'es')->lockVersion(), ['es' => '/comercio'], $now
        );
        self::assertNotNull($published->publicPath());
        $metadata = $this->renderMetadata($published, 'es', ['es' => $published->publicPath() . '/']);
        self::assertSame('Mesa', $metadata['title']);
        self::assertSame($expected, $metadata['description']);
    }

    public static function productDescriptions(): array
    {
        return [
            'title only' => [null, null, null, 'Mesa'],
            'description' => [null, 'Description', null, 'Description'],
            'summary' => ['Summary', 'Description', null, 'Summary'],
            'seo' => ['Summary', 'Description', 'SEO', 'SEO'],
        ];
    }

    private function renderMetadata(
        LocalizedProduct $product,
        string $locale,
        array $alternates
    ): array {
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
            return $metadata;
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
