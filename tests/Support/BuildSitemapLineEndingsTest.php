<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class BuildSitemapLineEndingsTest extends TestCase
{
    private string $fixtureRoot;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->fixtureRoot = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'liquidstack-sitemap-'
            . bin2hex(random_bytes(8));

        $this->filesystem->mkdir([
            $this->fixtureRoot . '/App/config/routes',
            $this->fixtureRoot . '/App/config/modules',
            $this->fixtureRoot . '/App/tools',
            $this->fixtureRoot . '/public',
            $this->fixtureRoot . '/vendor',
        ]);

        $coreRoot = dirname(__DIR__, 2);
        $this->filesystem->copy(
            $coreRoot . '/stubs/App/tools/build-sitemap.php',
            $this->fixtureRoot . '/App/tools/build-sitemap.php'
        );

        $autoload = '<?php require '
            . var_export($coreRoot . '/vendor/autoload.php', true)
            . ';';
        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/vendor/autoload.php',
            $autoload
        );

        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/App/config/routes/get.php',
            <<<'PHP'
<?php

return [
    'es' => [
        '/' => [
            'content' => 'home',
            'view' => '../App/views/home.php',
        ],
    ],
];
PHP
        );

        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/.env',
            "RAIZ=https://example.test\nLANG_DEFAULT=es\n"
        );
        $this->writeComposerRequirements(['liquidstack/core' => '^1.0']);
        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/public/robots.txt',
            "User-agent: *\r\nAllow: /\r\n\r\n"
                . "Sitemap: https://old.test/sitemap.xml\r\n"
        );
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->fixtureRoot);
    }

    public function testRepeatedBuildsDoNotDuplicateWindowsLineBreaks(): void
    {
        $expected = implode(PHP_EOL, [
            'User-agent: *',
            'Allow: /',
            '',
            'Sitemap: https://example.test/sitemap.xml',
            '',
        ]);

        $this->runBuild();
        self::assertSame(
            $expected,
            file_get_contents($this->fixtureRoot . '/public/robots.txt')
        );

        $this->runBuild();
        self::assertSame(
            $expected,
            file_get_contents($this->fixtureRoot . '/public/robots.txt')
        );
    }

    public function testStaticBuildPreservesAnExistingBlogSitemapLine(): void
    {
        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/public/robots.txt',
            "User-agent: *\r\nAllow: /\r\n\r\n"
                . "Sitemap: https://old.test/sitemap.xml\r\n"
                . "Sitemap: https://old.test/blog-sitemap.xml\r\n"
        );

        $this->runBuild();

        self::assertSame(
            implode(PHP_EOL, [
                'User-agent: *',
                'Allow: /',
                '',
                'Sitemap: https://example.test/sitemap.xml',
                'Sitemap: https://old.test/blog-sitemap.xml',
                '',
            ]),
            file_get_contents($this->fixtureRoot . '/public/robots.txt')
        );
    }

    public function testEnabledBlogAddsAndUpdatesItsConfiguredSitemap(): void
    {
        $this->writeComposerRequirements([
            'liquidstack/core' => '^1.0',
            'liquidstack/blog' => '*',
        ]);
        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/App/config/modules/blog.php',
            <<<'PHP'
<?php

return [
    'public_paths' => ['es' => '/es/noticias'],
    'sitemap_path' => '/blog-sitemap.xml',
];
PHP
        );
        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/public/robots.txt',
            "User-agent: *\r\nAllow: /\r\n\r\n"
                . "Sitemap: https://old.test/sitemap.xml\r\n"
                . "Sitemap: https://old.test/blog-sitemap.xml\r\n"
        );

        $this->runBuild();
        $this->runBuild();

        self::assertSame(
            implode(PHP_EOL, [
                'User-agent: *',
                'Allow: /',
                '',
                'Sitemap: https://example.test/sitemap.xml',
                'Sitemap: https://example.test/blog-sitemap.xml',
                '',
            ]),
            file_get_contents($this->fixtureRoot . '/public/robots.txt')
        );
    }

    public function testIndexIsOptInAndOriginalProjectFilesArePreserved(): void
    {
        $root = $this->fixtureRoot;
        $index = $root . '/public/sitemap_index.xml';
        $this->filesystem->dumpFile($index, 'project index');
        $this->runBuild();
        self::assertSame('project index', file_get_contents($index));
        $this->filesystem->dumpFile($root . '/App/config/sitemaps.php',
            "<?php return ['index_path'=>'/sitemap_index.xml', 'additional_paths'=>['/maps/custom.xml']];");
        $process = new Process([PHP_BINARY, $root . '/App/tools/build-sitemap.php'], $root);
        $process->run();
        self::assertFalse($process->isSuccessful());
        self::assertSame('project index', file_get_contents($index));
        $this->filesystem->remove($index);
        $this->runBuild();
        $first = file_get_contents($index);
        $this->runBuild();
        self::assertSame($first, file_get_contents($index));
        self::assertStringContainsString('<loc>https://example.test/maps/custom.xml</loc>', $first);
        self::assertSame(2, substr_count($first, '<loc>'));
        self::assertSame(1, substr_count(file_get_contents($root . '/public/robots.txt'), 'sitemap_index.xml'));
    }

    public function testBadOriginCannotOverwriteArtifactsAndExplicitHostIsUsedThroughout(): void
    {
        $root = $this->fixtureRoot;
        $this->filesystem->dumpFile($root . '/.env', "RAIZ=http://localhost:1309\nDEV_MODE=1\n");
        $this->filesystem->dumpFile($root . '/public/sitemap.xml', 'previous');
        $process = new Process([PHP_BINARY, $root . '/App/tools/build-sitemap.php'], $root);
        $process->run();
        self::assertFalse($process->isSuccessful());
        self::assertSame('previous', file_get_contents($root . '/public/sitemap.xml'));
        $this->filesystem->dumpFile($root . '/.env', "RAIZ=http://localhost:1309\nHOST_PRODUCCION=https://prod.example/\n");
        $this->runBuild();
        self::assertStringContainsString('<loc>https://prod.example/</loc>', file_get_contents($root . '/public/sitemap.xml'));
        self::assertStringContainsString('Sitemap: https://prod.example/sitemap.xml', file_get_contents($root . '/public/robots.txt'));
    }

    public function testCalendarCanPublishDiscoveryWithOnlyWebAdmin(): void
    {
        $this->writeComposerRequirements(['liquidstack/core'=>'^1.0','liquidstack/webadmin'=>'*']);
        $root = $this->fixtureRoot;
        $this->filesystem->dumpFile($root . '/App/config/sitemaps.php', "<?php return ['index_path'=>'/sitemap_index.xml'];");
        $this->filesystem->dumpFile($root . '/App/config/modules/calendar.php',
            "<?php return ['public_enabled'=>true, 'sitemap_path'=>'/calendar.xml',"
            . "'public_paths'=>['es'=>['index'=>'/agenda/','event'=>'/evento/{slug}/']]];");
        foreach (['index','event'] as $name) $this->filesystem->dumpFile($root . "/App/views/calendar-$name.php", "<?php\n");
        $this->runBuild();
        $index = file_get_contents($root . '/public/sitemap_index.xml');
        self::assertStringContainsString('<loc>https://example.test/calendar.xml</loc>', $index);
        self::assertStringNotContainsString('blog-sitemap.xml', $index);
        self::assertStringNotContainsString('commerce-sitemap.xml', $index);
    }

    public function testInvalidAdditionalPathsAndEmptyStaticInventoryFailBeforePublishing(): void
    {
        $root = $this->fixtureRoot;
        $this->filesystem->dumpFile($root . '/public/sitemap.xml', 'old');
        foreach (['//other.test/x.xml','/maps/../x.xml', '/sitemap.xml','/x.xml?foo','/x'] as $child) {
            $this->filesystem->dumpFile($root . '/App/config/sitemaps.php',
                "<?php return ['additional_paths'=>[" . var_export($child, true) . "]];");
            $process = new Process([PHP_BINARY, $root . '/App/tools/build-sitemap.php'], $root);
            self::assertNotSame(0, $process->run());
            self::assertSame('old', file_get_contents($root . '/public/sitemap.xml'));
        }
        $this->filesystem->dumpFile($root . '/App/config/sitemaps.php', '<?php return [];');
        $this->filesystem->dumpFile($root . '/App/config/routes/get.php', "<?php return ['es'=>['/'=>['sitemap'=>false]]];");
        $process = new Process([PHP_BINARY, $root . '/App/tools/build-sitemap.php'], $root);
        self::assertNotSame(0, $process->run());
        self::assertSame('old', file_get_contents($root . '/public/sitemap.xml'));
    }

    /** @param array<string, string> $requirements */
    private function writeComposerRequirements(array $requirements): void
    {
        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/composer.json',
            json_encode(
                ['name' => 'liquidstack/sitemap-fixture', 'require' => $requirements],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ) . PHP_EOL
        );
    }

    private function runBuild(): void
    {
        $process = new Process(
            [PHP_BINARY, $this->fixtureRoot . '/App/tools/build-sitemap.php'],
            $this->fixtureRoot
        );
        $process->setTimeout(20);
        $process->run();

        self::assertTrue(
            $process->isSuccessful(),
            trim($process->getErrorOutput() . PHP_EOL . $process->getOutput())
        );
    }
}
