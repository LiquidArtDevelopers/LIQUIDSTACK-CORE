<?php

declare(strict_types=1);

use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModulePublishedSourceFinder;
use App\Core\Modules\ModuleSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ModuleCatalogTest extends TestCase
{
    private string $fixtureRoot;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->fixtureRoot = sys_get_temp_dir()
            . '/liquidstack-module-catalog-'
            . bin2hex(random_bytes(8));
        $this->filesystem->mkdir($this->fixtureRoot);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->fixtureRoot);
    }

    public function testCanonicalCatalogDefinesLogicalPackagesAndDependency(): void
    {
        $coreRoot = dirname(__DIR__, 2);
        $catalog = ModuleCatalog::fromCoreRoot($coreRoot);

        self::assertSame(
            ['accounts', 'blog', 'commerce', 'podcast', 'webadmin'],
            array_keys($catalog->all())
        );
        self::assertSame(['webadmin'], $catalog->get('podcast')->dependencies());
        self::assertSame(['webadmin', 'podcast'],
            ModuleSelection::fromRequirementNames($catalog, ['liquidstack/podcast'])->enabledIds());
        self::assertSame([], $catalog->get('accounts')->dependencies());
        self::assertSame(['accounts'], ModuleSelection::fromRequirementNames($catalog, ['liquidstack/accounts'])->enabledIds());
        self::assertSame(
            'liquidstack/webadmin',
            $catalog->get('webadmin')->packageName()
        );
        self::assertSame(
            ['webadmin'],
            $catalog->get('blog')->dependencies()
        );
        self::assertSame(
            ['webadmin'],
            $catalog->get('commerce')->dependencies()
        );
        self::assertSame(
            ['webadmin', 'blog'],
            ModuleSelection::fromRequirementNames(
                $catalog,
                ['liquidstack/blog']
            )->enabledIds()
        );
        self::assertSame(
            ['webadmin', 'commerce'],
            ModuleSelection::fromRequirementNames(
                $catalog,
                ['liquidstack/commerce']
            )->enabledIds()
        );
    }

    public function testCatalogRejectsUnknownDependencies(): void
    {
        $this->writeManifest('blog', [
            'schema' => 1,
            'id' => 'blog',
            'package' => 'liquidstack/blog',
            'requires' => ['missing'],
            'providers' => [],
            'project_files' => [],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('módulo desconocido missing');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testWebadminPublishesOnlyAMissingPhpIniSeed(): void
    {
        $coreRoot = dirname(__DIR__, 2);
        $files = ModuleCatalog::fromCoreRoot($coreRoot)
            ->get('webadmin')->projectFiles();
        $seed = array_values(array_filter(
            $files,
            static fn (array $entry): bool => $entry['target'] === 'public/.php.ini'
        ));

        self::assertCount(1, $seed);
        self::assertSame('file', $seed[0]['type']);
        self::assertSame('install_if_missing', $seed[0]['policy']);
        self::assertSame(
            ['zend.exception_ignore_args' => true],
            parse_ini_file(
                $coreRoot . '/modules/webadmin/' . $seed[0]['source'],
                false,
                INI_SCANNER_TYPED
            )
        );
    }

    #[DataProvider('unsafePhpIniTargets')]
    public function testPhpIniSeedCannotExpandPublicationPermissions(
        string $id,
        string $target,
        string $type,
        string $policy
    ): void {
        $manifest = $this->manifest($id, 'liquidstack/' . $id);
        $manifest['project_files'] = [[
            'source' => 'published/.php.ini',
            'target' => $target,
            'type' => $type,
            'policy' => $policy,
        ]];
        $this->writeManifest($id, $manifest);

        $this->expectException(RuntimeException::class);
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public static function unsafePhpIniTargets(): array
    {
        return [
            'foreign module' => ['blog', 'public/.php.ini', 'file', 'install_if_missing'],
            'public directory' => ['webadmin', 'public', 'dir', 'install_if_missing'],
            'ini directory' => ['webadmin', 'public/.php.ini', 'dir', 'install_if_missing'],
            'other ini' => ['webadmin', 'public/php.ini', 'file', 'install_if_missing'],
            'private environment' => ['webadmin', '.env', 'file', 'install_if_missing'],
            'public environment' => ['webadmin', 'public/.env', 'file', 'install_if_missing'],
            'overwrite policy' => ['webadmin', 'public/.php.ini', 'file', 'managed_hash'],
        ];
    }

    public function testSelectionRejectsCircularDependencies(): void
    {
        $this->writeManifest('alpha', $this->manifest(
            'alpha',
            'liquidstack/alpha',
            ['beta']
        ));
        $this->writeManifest('beta', $this->manifest(
            'beta',
            'liquidstack/beta',
            ['alpha']
        ));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('alpha -> beta -> alpha');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testManifestRejectsProjectPathsOutsideModuleOrProject(): void
    {
        $manifest = $this->manifest(
            'unsafe',
            'liquidstack/unsafe'
        );
        $manifest['project_files'] = [[
            'source' => '../secret.php',
            'target' => 'App/secret.php',
            'type' => 'file',
        ]];
        $this->writeManifest('unsafe', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no puede escapar del módulo');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testManifestCannotPublishOverProjectOwnedConfiguration(): void
    {
        $manifest = $this->manifest(
            'unsafe',
            'liquidstack/unsafe'
        );
        $manifest['project_files'] = [[
            'source' => 'published/config.php',
            'target' => 'App/config/routes/get.php',
            'type' => 'file',
        ]];
        $this->writeManifest('unsafe', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'no pertenece al espacio público del módulo unsafe'
        );
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testManifestCanPublishOnlyExplicitlyDeclaredResources(): void
    {
        $manifest = $this->manifest('blog', 'liquidstack/blog');
        $manifest['resources'] = ['sectionBlogGrid01'];
        $manifest['project_files'] = [
            [
                'source' => 'published/_moduleBlogPublicIndex.php',
                'target' => 'App/app/_moduleBlogPublicIndex.php',
            ],
            [
                'source' => 'published/_moduleBlogResources.php',
                'target' => 'App/controllers/_moduleBlogResources.php',
            ],
            [
                'source' => 'published/sectionBlogGrid01.php',
                'target' => 'App/controllers/sectionBlogGrid01.php',
            ],
            [
                'source' => 'published/_sectionBlogGrid01.html',
                'target' => 'App/templates/_sectionBlogGrid01.html',
            ],
            [
                'source' => 'published/_sectionBlogGrid01.scss',
                'target' => 'src/scss/resources/_sectionBlogGrid01.scss',
            ],
            [
                'source' => 'published/_blog.php',
                'target' => 'App/views/showroom/_blog.php',
            ],
        ];
        $this->writeManifest('blog', $manifest);

        $definition = ModuleCatalog::fromModulesRoot(
            $this->fixtureRoot
        )->get('blog');

        self::assertSame(['sectionBlogGrid01'], $definition->resources());
        self::assertCount(6, $definition->projectFiles());
    }

    public function testBlogCanPublishItsExactPublicArticleShell(): void
    {
        $manifest = $this->manifest('blog', 'liquidstack/blog');
        $manifest['project_files'] = [
            [
                'source' => 'resources/project/App/views/blog-article.php',
                'target' => 'App/views/blog-article.php',
                'group' => 'public-article-shell',
            ],
            [
                'source' => 'resources/project/src/js/blogArticle.js',
                'target' => 'src/js/blogArticle.js',
                'group' => 'public-article-shell',
            ],
            [
                'source' => 'resources/project/src/scss/blogArticle.scss',
                'target' => 'src/scss/blogArticle.scss',
                'group' => 'public-article-shell',
            ],
        ];
        $this->writeManifest('blog', $manifest);

        $projectFiles = ModuleCatalog::fromModulesRoot(
            $this->fixtureRoot
        )->get('blog')->projectFiles();

        self::assertSame([
            'App/views/blog-article.php',
            'src/js/blogArticle.js',
            'src/scss/blogArticle.scss',
        ], array_column($projectFiles, 'target'));
        self::assertSame([
            'module:blog:public-article-shell',
            'module:blog:public-article-shell',
            'module:blog:public-article-shell',
        ], array_column($projectFiles, 'group'));
        self::assertSame([
            'managed_hash',
            'managed_hash',
            'managed_hash',
        ], array_column($projectFiles, 'policy'));
    }

    public function testBlogCannotPublishAnArbitraryProjectView(): void
    {
        $manifest = $this->manifest('blog', 'liquidstack/blog');
        $manifest['project_files'] = [[
            'source' => 'resources/project/App/views/blog.php',
            'target' => 'App/views/blog.php',
        ]];
        $this->writeManifest('blog', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no pertenece al espacio');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testForeignModuleCannotPublishTheBlogArticleShell(): void
    {
        $manifest = $this->manifest(
            'webadmin',
            'liquidstack/webadmin'
        );
        $manifest['project_files'] = [[
            'source' => 'resources/project/App/views/blog-article.php',
            'target' => 'App/views/blog-article.php',
        ]];
        $this->writeManifest('webadmin', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no pertenece al espacio');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testManifestCannotPublishAnArbitraryApplicationBackend(): void
    {
        $manifest = $this->manifest('blog', 'liquidstack/blog');
        $manifest['project_files'] = [[
            'source' => 'published/foreign.php',
            'target' => 'App/app/foreign.php',
            'type' => 'file',
        ]];
        $this->writeManifest('blog', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no pertenece al espacio');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testManifestRejectsUndeclaredResourceAndForeignShowroomHook(): void
    {
        $manifest = $this->manifest('blog', 'liquidstack/blog');
        $manifest['resources'] = ['sectionBlogGrid01'];
        $manifest['project_files'] = [[
            'source' => 'published/sectionBlogList01.php',
            'target' => 'App/controllers/sectionBlogList01.php',
        ]];
        $this->writeManifest('blog', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no pertenece al espacio');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testManifestRejectsInvalidResourceIdentifiers(): void
    {
        $manifest = $this->manifest('blog', 'liquidstack/blog');
        $manifest['resources'] = ['../sectionBlogGrid01'];
        $this->writeManifest('blog', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Recurso de m');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testManifestRequiresCanonicalLowercaseAssetNamespace(): void
    {
        $manifest = $this->manifest(
            'webadmin',
            'liquidstack/webadmin'
        );
        $manifest['project_files'] = [[
            'source' => 'published/app.js',
            'target' => 'PUBLIC/assets/modules/webadmin/app.js',
            'type' => 'file',
        ]];
        $this->writeManifest('webadmin', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no pertenece al espacio público');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testManifestRejectsUnknownProviderTypes(): void
    {
        $manifest = $this->manifest(
            'webadmin',
            'liquidstack/webadmin'
        );
        $manifest['providers'] = ['route' => []];
        $this->writeManifest('webadmin', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Proveedor de módulo inválido');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testManifestRejectsOverlappingPublishedTargets(): void
    {
        $manifest = $this->manifest(
            'webadmin',
            'liquidstack/webadmin'
        );
        $manifest['project_files'] = [
            [
                'source' => 'published/assets',
                'target' => 'public/assets/modules/webadmin',
                'type' => 'dir',
            ],
            [
                'source' => 'published/app.js',
                'target' => 'public/assets/modules/webadmin/app.js',
                'type' => 'file',
            ],
        ];
        $this->writeManifest('webadmin', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('colisiona con otra entrada');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testAdditiveJsonPolicyRejectsNonJsonOrDirectoryEntries(): void
    {
        $manifest = $this->manifest(
            'webadmin',
            'liquidstack/webadmin'
        );
        $manifest['project_files'] = [[
            'source' => 'published/app.js',
            'target' => 'public/assets/modules/webadmin/app.js',
            'type' => 'file',
            'policy' => 'merge_json_additive',
        ]];
        $this->writeManifest('webadmin', $manifest);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('solo admite ficheros JSON');
        ModuleCatalog::fromModulesRoot($this->fixtureRoot);
    }

    public function testPublishedSourceFinderExpandsManagedDirectoriesOnly(): void
    {
        $manifest = $this->manifest(
            'webadmin',
            'liquidstack/webadmin'
        );
        $manifest['project_files'] = [
            [
                'source' => 'bundle',
                'target' => 'public/assets/modules/webadmin',
                'type' => 'dir',
                'policy' => 'managed_hash',
            ],
            [
                'source' => 'seed.txt',
                'target' => 'src/js/modules/webadmin/seed.txt',
                'type' => 'file',
                'policy' => 'install_if_missing',
            ],
        ];
        $this->writeManifest('webadmin', $manifest);
        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/webadmin/bundle/nested/app.js',
            'app'
        );
        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/webadmin/seed.txt',
            'seed'
        );

        $files = ModulePublishedSourceFinder::currentManagedFiles(
            ModuleCatalog::fromModulesRoot($this->fixtureRoot)
        );
        self::assertSame(
            ['modules/webadmin/bundle/nested/app.js'],
            array_keys($files)
        );
        self::assertSame(
            str_replace(
                '\\',
                '/',
                $this->fixtureRoot
                    . '/webadmin/bundle/nested/app.js'
            ),
            str_replace(
                '\\',
                '/',
                $files['modules/webadmin/bundle/nested/app.js']
            )
        );
    }

    /**
     * @param list<string> $requires
     * @return array<string, mixed>
     */
    private function manifest(
        string $id,
        string $package,
        array $requires = []
    ): array {
        return [
            'schema' => 1,
            'id' => $id,
            'package' => $package,
            'requires' => $requires,
            'providers' => [],
            'project_files' => [],
        ];
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function writeManifest(string $id, array $manifest): void
    {
        $path = $this->fixtureRoot . '/' . $id . '/module.json';
        $this->filesystem->mkdir(dirname($path));
        $this->filesystem->dumpFile(
            $path,
            json_encode(
                $manifest,
                JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
            ) . PHP_EOL
        );
    }
}
