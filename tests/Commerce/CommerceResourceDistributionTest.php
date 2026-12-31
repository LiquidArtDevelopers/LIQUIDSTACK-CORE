<?php

declare(strict_types=1);

use App\Core\Composer\ManagedFileSynchronizer;
use App\Core\Composer\ModuleProjectFileSynchronizer;
use App\Core\Commerce\CommercePublicMediaReference;
use App\Core\Commerce\CommercePublicProduct;
use App\Core\Commerce\LocalizedProduct;
use App\Core\Commerce\ProductAvailabilityStatus;
use App\Core\Commerce\ProductEditorialStatus;
use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleSelection;
use Composer\IO\BufferIO;
use Composer\Util\Filesystem as ComposerFilesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CommerceResourceDistributionTest extends TestCase
{
    private const STOCK_FILES = [
        'App/controllers/sectionCommerceStock01.php',
        'App/app/commerce/CommerceStockCard.php',
        'App/templates/_sectionCommerceStock01.html',
        'App/templates/_sectionCommerceStock01Button.html',
        'App/templates/_sectionCommerceStock01Card.html',
        'App/templates/_sectionCommerceStock01Empty.html',
        'App/templates/_sectionCommerceStock01Form.html',
        'App/templates/_sectionCommerceStock01Image.html',
        'src/js/resources/_sectionCommerceStock01.js',
        'src/scss/resources/_sectionCommerceStock01.scss',
    ];

    private string $root;
    private string $project;
    private string $temporary;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->temporary = sys_get_temp_dir()
            . '/liquidstack-commerce-resources-'
            . bin2hex(random_bytes(8));
        $this->project = $this->temporary . '/project';
        (new Filesystem())->mkdir($this->project);
    }

    protected function tearDown(): void
    {
        (new ComposerFilesystem())->removeDirectory($this->temporary);
    }

    public function testManifestDeclaresACompleteRouteNeutralResourceFamily(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(
                $this->root . '/modules/commerce/module.json'
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame([
            'artCommerceItem01',
            'moduleCourseCatalog01',
            'sectionCommerceCatalog01',
            'sectionCommerceCatalog02',
            'sectionCommerceInquiry01',
            'sectionCommerceSlider01',
            'sectionCommerceStock01',
        ], $manifest['resources']);
        self::assertNotEmpty($manifest['project_files']);
        self::assertCount(76, $manifest['project_files']);
        $scheduled = array_filter(
            $manifest['project_files'],
            static fn (array $file): bool => ($file['group'] ?? '') === 'commerce-scheduled'
        );
        self::assertCount(27, $scheduled);
        self::assertContains('App/includes/_moduleCourseCatalog01.php', array_column($scheduled, 'target'));
        self::assertContains('src/js/scheduled.js', array_column($scheduled, 'target'));
        self::assertNotContains('App/config/scheduled.php', array_column($manifest['project_files'], 'target'));
        self::assertContains([
            'source' => 'published/assets',
            'target' => 'public/assets/modules/commerce',
            'type' => 'dir',
            'policy' => 'managed_hash',
            'group' => 'commerce-admin',
        ], $manifest['project_files']);
        foreach (['admin.css', 'admin.js'] as $asset) {
            self::assertFileExists($this->root . '/modules/commerce/published/assets/' . $asset);
        }
        self::assertContains('src/js/resources/_commerceBasket.js', array_column($manifest['project_files'], 'target'));

        $targets = [];
        foreach ($manifest['project_files'] as $entry) {
            self::assertFileExists(
                $this->root . '/modules/commerce/' . $entry['source']
            );
            self::assertNotContains($entry['target'], $targets);
            $targets[] = $entry['target'];
        }

        self::assertNotContains('App/config/routes/get.php', $targets);
        // The three hooks import the optional resource directly. They must
        // advance together, even if a consumer has only one custom stock file.
        $stock = array_filter(
            $manifest['project_files'],
            static fn (array $file): bool => $file['group'] === 'showroom-hooks'
        );
        self::assertEqualsCanonicalizing([
            ...self::STOCK_FILES,
            'App/views/showroom/_commerce.php',
            'src/js/showroom/commerce.js',
            'src/scss/showroom/commerce.scss',
        ], array_column($stock, 'target'));
        foreach ($stock as $file) {
            self::assertSame('managed_hash', $file['policy']);
            self::assertSame('file', $file['type']);
        }
        self::assertNotContains('App/config/rutas.js', $targets);
        self::assertContains('App/views/commerce.php', $targets);
        self::assertContains(
            'App/config/languages/commerce/en.json',
            $targets
        );
        self::assertContains('App/views/commerce-item.php', $targets);
        self::assertContains('App/views/commerce-inquiry.php', $targets);
        self::assertContains(
            'App/app/commerce/CommercePresentationAdapter.php',
            $targets
        );
        self::assertContains(
            'App/app/commerce/CommerceSelection.php',
            $targets
        );
        foreach ([
            'App/views/showroom/_commerce.php',
            'src/js/showroom/commerce.js',
            'src/scss/showroom/commerce.scss',
        ] as $showroomTarget) {
            self::assertContains($showroomTarget, $targets);
        }
    }

    public function testStockCompanionsAreRestrictedToTheirDeclaredResource(): void
    {
        $filesystem = new Filesystem();
        $resource = ['sectionCommerceStock01'];
        foreach ([
            ['commerce', [], 'App/app/commerce/CommerceStockCard.php'],
            ['commerce', [], 'App/templates/_sectionCommerceStock01Form.html'],
            ['blog', $resource, 'App/app/commerce/CommerceStockCard.php'],
            ['blog', $resource, 'App/templates/_sectionCommerceStock01Card.html'],
            ['commerce', $resource, 'App/app/commerce/OtherCard.php'],
            ['commerce', $resource, 'App/templates/_sectionCommerceStock01Other.html'],
            ['commerce', $resource, 'App/app/commerce/CommerceStockCard.php', 'dir'],
            ['blog', [], 'src/js/resources/_commerceBasket.js'],
            ['commerce', [], 'src/js/resources/_commerceBasketOther.js'],
        ] as $case) {
            [$id, $resources, $target] = $case;
            $manifest = $this->temporary . '/' . $id . '/module.json';
            $filesystem->dumpFile($manifest, json_encode([
                'schema' => 1,
                'id' => $id,
                'package' => 'liquidstack/' . $id,
                'resources' => $resources,
                'project_files' => [[
                    'source' => 'resources/project/' . $target,
                    'target' => $target,
                    'type' => $case[3] ?? 'file',
                ]],
            ], JSON_THROW_ON_ERROR));
            try {
                ModuleDefinition::fromManifest($manifest);
                self::fail("Unexpected access to $target for $id");
            } catch (RuntimeException $error) {
                self::assertStringContainsString($target, $error->getMessage());
                self::assertStringContainsString('no pertenece al espacio público', $error->getMessage());
            }
        }
    }

    public function testShowroomFixturesStayVisualAndDatabaseFree(): void
    {
        $projectResources = $this->root
            . '/modules/commerce/resources/project';
        $showroom = (string) file_get_contents(
            $projectResources . '/App/views/showroom/_commerce.php'
        );
        $javascript = (string) file_get_contents(
            $projectResources . '/src/js/showroom/commerce.js'
        );
        $styles = (string) file_get_contents(
            $projectResources . '/src/scss/showroom/commerce.scss'
        );

        self::assertSame(20, substr_count($showroom, "'MX-APP-"));
        foreach ([
            "controller('sectionCommerceCatalog01'",
            "controller('sectionCommerceCatalog02'",
            "controller('sectionCommerceSlider01'",
            "controller('sectionCommerceStock01'",
            "controller('artCommerceItem01'",
            "controller('sectionCommerceInquiry01'",
            "'development_fixture' => '1'",
        ] as $contract) {
            self::assertStringContainsString($contract, $showroom);
        }
        foreach ([
            'PDO',
            'mysqli',
            'CommercePresentationAdapter',
            'CommerceDevelopmentFixtureAdapter',
            'CommerceCorePresentationAdapter',
            '_moduleCommercePublic',
        ] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $showroom);
        }
        self::assertStringContainsString(
            "initCommerce(document)",
            $javascript
        );
        self::assertSame(1, substr_count($javascript, 'initSectionCommerceStock01(document)'));
        self::assertStringContainsString('cleanupCommerceStock01();', $javascript);
        foreach ([
            "@use '../resources/artCommerceItem01';",
            "@use '../resources/sectionCommerceCatalog01';",
            "@use '../resources/sectionCommerceCatalog02';",
            "@use '../resources/sectionCommerceInquiry01';",
            "@use '../resources/sectionCommerceSlider01';",
            "@use '../resources/sectionCommerceStock01';",
        ] as $import) {
            self::assertStringContainsString($import, $styles);
        }
    }

    public function testPublicBridgeUsesCoreAndKeepsFixturesExplicit(): void
    {
        $projectResources = $this->root
            . '/modules/commerce/resources/project';
        $bridge = (string) file_get_contents(
            $projectResources . '/App/app/_moduleCommercePublic.php'
        );
        $adapter = (string) file_get_contents(
            $projectResources
                . '/App/app/commerce/CommercePresentationAdapter.php'
        );
        $item = (string) file_get_contents(
            $projectResources . '/App/controllers/artCommerceItem01.php'
        );
        $catalog = (string) file_get_contents(
            $projectResources
                . '/App/controllers/sectionCommerceCatalog01.php'
        );
        $javascript = (string) file_get_contents(
            $projectResources . '/src/js/resources/_commerce.js'
        );
        $inquiryController = (string) file_get_contents(
            $projectResources
                . '/App/controllers/sectionCommerceInquiry01.php'
        );
        $inquiryTemplate = (string) file_get_contents(
            $projectResources
                . '/App/templates/_sectionCommerceInquiry01.html'
        );

        self::assertStringContainsString(
            'CommercePublicHttpRuntimeFactory',
            $bridge
        );
        self::assertStringContainsString(
            'basketCookieName',
            $bridge
        );
        self::assertStringContainsString("\$commerceItemPage", $bridge);
        self::assertStringContainsString("\$commerceEnvFlag('DEV_MODE')", $bridge);
        self::assertStringContainsString(
            'LIQUIDSTACK_COMMERCE_DEVELOPMENT_FIXTURES',
            $bridge
        );
        self::assertStringContainsString(
            'CommercePublicItemPageAdapter',
            $adapter
        );
        self::assertStringContainsString(
            'CommerceCorePresentationAdapter',
            $adapter
        );
        self::assertStringContainsString('catalogPage(', $adapter);
        self::assertStringContainsString('altText()', $adapter);
        self::assertStringContainsString('acceptsInquiries()', $adapter);
        self::assertStringContainsString('inquiryCount()', $adapter);
        self::assertStringContainsString("'{count}'", $item);
        self::assertStringNotContainsString(' usuarios ', $item);
        self::assertStringContainsString('disabled aria-disabled', $item);
        self::assertStringContainsString('disabled aria-disabled', $catalog);
        self::assertStringNotContainsString('localStorage', $javascript);
        self::assertStringNotContainsString('sessionStorage', $javascript);
        self::assertStringNotContainsString('document.cookie', $javascript);
        self::assertStringContainsString(
            'data-commerce-pagination-link',
            (string) file_get_contents(
                $projectResources
                    . '/App/controllers/_moduleCommerceResources.php'
            )
        );
        self::assertStringContainsString(
            'installCatalogFilters(scope)',
            $javascript
        );
        self::assertGreaterThanOrEqual(2, substr_count(
            $javascript,
            'const documentRef = root.ownerDocument;'
        ));
        self::assertStringContainsString(
            "'{success-target-id}' => 'solicitud-enviada'",
            $inquiryController
        );
        self::assertStringContainsString(
            'id="{success-target-id}"',
            $inquiryTemplate
        );
    }

    public function testDistributedConfigDerivesRoutesFromActiveLanguages(): void
    {
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->project . '/App/config/modules');
        $filesystem->dumpFile(
            $this->project . '/App/config/langs.php',
            "<?php return ['es', 'eu', 'en', 'fr'];\n"
        );
        $filesystem->copy(
            $this->root
                . '/modules/commerce/resources/project/App/config/modules/'
                . 'commerce.php',
            $this->project . '/App/config/modules/commerce.php'
        );

        $config = require $this->project
            . '/App/config/modules/commerce.php';

        self::assertTrue($config['public']['enabled']);
        self::assertSame('/es/comercio', $config['public_paths']['es']);
        self::assertSame('/eu/merkataritza', $config['public_paths']['eu']);
        self::assertSame('/en/commerce', $config['public_paths']['en']);
        self::assertSame('/fr/commerce', $config['public_paths']['fr']);
        self::assertSame(
            '/fr/commerce/interest-list',
            $config['inquiry_paths']['fr']
        );
    }

    public function testModuleSyncPublishesResourcesAndPreservesProjectConfig(): void
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile(
            $this->project . '/App/config/modules/commerce.php',
            "<?php\nreturn ['project' => true];\n"
        );
        $filesystem->dumpFile(
            $this->project . '/App/config/languages/commerce/es.json',
            '{"title":{"text":"Proyecto"}}'
        );
        $history = $this->temporary . '/history.json';
        $filesystem->dumpFile(
            $history,
            "{\n  \"schema\": 1,\n  \"files\": []\n}\n"
        );

        $sync = $this->synchronize($history);

        self::assertSame([], $sync->blockers());
        self::assertSame(
            "<?php\nreturn ['project' => true];\n",
            file_get_contents(
                $this->project . '/App/config/modules/commerce.php'
            )
        );
        $catalog = json_decode(
            (string) file_get_contents(
                $this->project
                    . '/App/config/languages/commerce/es.json'
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertSame('Proyecto', $catalog['title']['text']);
        self::assertArrayHasKey('commerce_action_add', $catalog);
        self::assertFileExists(
            $this->project . '/App/config/languages/commerce/en.json'
        );
        self::assertFileExists(
            $this->project . '/App/views/commerce-item.php'
        );
        self::assertFileExists(
            $this->project . '/src/js/resources/_commerce.js'
        );
        self::assertFileEquals(
            $this->root . '/modules/commerce/resources/project/src/js/resources/_commerceBasket.js',
            $this->project . '/src/js/resources/_commerceBasket.js'
        );
        self::assertFileExists(
            $this->project
                . '/src/scss/resources/_sectionCommerceCatalog01.scss'
        );
        foreach ([
            ...self::STOCK_FILES,
            'App/controllers/sectionCommerceCatalog02.php',
            'App/templates/_sectionCommerceCatalog02.html',
            'src/scss/resources/_sectionCommerceCatalog02.scss',
            'App/controllers/sectionCommerceSlider01.php',
            'App/templates/_sectionCommerceSlider01.html',
            'src/js/resources/_sectionCommerceSlider01.js',
            'src/scss/resources/_sectionCommerceSlider01.scss',
        ] as $resourceTarget) {
            self::assertFileExists(
                $this->project . '/' . $resourceTarget
            );
        }
        foreach ([
            'App/views/showroom/_commerce.php',
            'src/js/showroom/commerce.js',
            'src/scss/showroom/commerce.scss',
        ] as $showroomTarget) {
            self::assertFileExists(
                $this->project . '/' . $showroomTarget
            );
        }

        $second = $this->synchronize($history);
        self::assertSame([], $second->blockers());
        self::assertSame('Proyecto', json_decode(
            (string) file_get_contents(
                $this->project
                    . '/App/config/languages/commerce/es.json'
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        )['title']['text']);
    }

    public function testStockAndShowroomUpgradeTogetherWithoutBlockingIndependentCommerceUpdates(): void
    {
        $filesystem = new Filesystem();
        $history = $this->temporary . '/history.json';
        $root = $this->root . '/modules/commerce/resources/project/';
        $hooks = [
            'App/views/showroom/_commerce.php' => "<?php // Previous showroom\n",
            'src/js/showroom/commerce.js' => "// Previous showroom\n",
            'src/scss/showroom/commerce.scss' => "/* Previous showroom */\n",
        ];
        $support = 'src/js/resources/_commerce.js';
        $previous = $hooks + [$support => "// Previous commerce runtime\n"];
        $fingerprints = [];
        foreach ($previous as $target => $content) {
            $filesystem->dumpFile($this->project . '/' . $target, $content);
            $fingerprints['modules/commerce/resources/project/' . $target] = ['sha256:' . hash('sha256', $content)];
        }
        $filesystem->dumpFile($history, json_encode([
            'schema' => 1,
            'algorithm' => 'sha256-eol-lf-v1',
            'files' => $fingerprints,
        ], JSON_THROW_ON_ERROR));
        $style = 'src/scss/resources/_sectionCommerceStock01.scss';
        $local = $this->project . '/' . $style;
        $filesystem->dumpFile($local, '/* Local stock customization */');
        $sync = $this->synchronize($history);
        self::assertSame([], $sync->blockers());
        self::assertSame('/* Local stock customization */', file_get_contents($local));
        self::assertFileDoesNotExist($this->project . '/App/controllers/sectionCommerceStock01.php');
        foreach ($hooks as $target => $content) {
            self::assertSame($content, file_get_contents($this->project . '/' . $target));
        }
        self::assertFileEquals($root . $support, $this->project . '/' . $support);

        // Once the owner has reconciled the local file, adopt a byte-identical
        // LAB copy and install the remaining pieces and hooks exactly once.
        $filesystem->dumpFile($local, file_get_contents($root . $style));
        self::assertSame([], $this->synchronize($history)->blockers());
        foreach ([...self::STOCK_FILES, ...array_keys($hooks)] as $target) {
            self::assertFileEquals($root . $target, $this->project . '/' . $target);
        }
    }

    public function testCustomShowroomDoesNotBlockThePublicCatalog(): void
    {
        $filesystem = new Filesystem();
        $hook = $this->project . '/src/js/showroom/commerce.js';
        $filesystem->dumpFile($hook, '// Custom showroom');
        $history = $this->temporary . '/history.json';
        $filesystem->dumpFile($history, '{"schema":1,"files":[]}');
        $sync = $this->synchronize($history);
        self::assertSame([], $sync->blockers());
        self::assertSame('// Custom showroom', file_get_contents($hook));
        self::assertFileDoesNotExist($this->project . '/src/js/resources/_sectionCommerceStock01.js');
        foreach ([
            'App/controllers/sectionCommerceCatalog01.php',
            'App/app/commerce/CommercePresentationAdapter.php',
            'App/app/commerce/CommerceSelection.php',
            'src/js/resources/_commerce.js',
        ] as $target) {
            self::assertFileEquals(
                $this->root . '/modules/commerce/resources/project/' . $target,
                $this->project . '/' . $target
            );
        }
    }

    public function testPresentationAdapterConsumesTheTypedPublicProjection(): void
    {
        require_once $this->root
            . '/modules/commerce/resources/project/App/app/commerce/'
            . 'CommercePresentationAdapter.php';

        $product = new CommercePublicProduct(
            new LocalizedProduct(
                '10000000-0000-4000-8000-000000000001',
                'REF-1',
                'en',
                'en',
                false,
                'Example product',
                'example-product',
                'Example summary',
                'Example description',
                null,
                null,
                ProductEditorialStatus::ACTIVE,
                ProductAvailabilityStatus::SOLD,
                null,
                '/en/commerce/example-product',
                1
            ),
            [],
            [],
            [],
            [new CommercePublicMediaReference(
                '20000000-0000-4000-8000-000000000002',
                'cover',
                0,
                'en',
                'en',
                false,
                'Localized alternative text',
                'Localized caption',
                [[
                    'width' => 640,
                    'height' => 480,
                    'path' => '/_liquidstack/commerce/media/'
                        . '20000000-0000-4000-8000-000000000002/640.avif',
                ]]
            )]
        );
        $view = \App\CommercePresentation\CommercePublicProductAdapter::adapt(
            $product,
            static fn (string $key): string => match ($key) {
                'commerce_availability_sold' => 'Sold',
                'commerce_commercial_inquiry' => 'Price on request',
                default => $key,
            }
        );

        self::assertNotNull($view);
        self::assertSame('Localized alternative text', $view->imageAlt());
        self::assertSame('Localized caption', $view->imageTitle());
        self::assertFalse($view->acceptsInquiries());
        self::assertCount(1, $view->imageVariants());
    }

    private function synchronize(
        string $history
    ): ManagedFileSynchronizer {
        $io = new BufferIO();
        $catalog = ModuleCatalog::fromModulesRoot($this->root . '/modules');
        $selection = ModuleSelection::fromRequirementNames(
            $catalog,
            ['liquidstack/commerce']
        );
        $sync = new ManagedFileSynchronizer(
            $this->project,
            $this->root,
            $io,
            $history,
            $this->project . '/.liquidstack/core/managed-files.json'
        );
        (new ModuleProjectFileSynchronizer(
            $this->project,
            $io
        ))->queue($selection, $sync);
        $sync->apply();

        return $sync;
    }
}
