<?php

declare(strict_types=1);

use App\Core\Modules\ModuleCatalog;
use PHPUnit\Framework\TestCase;

final class ComposerPackageModuleContractTest extends TestCase
{
    public function testCorePhysicallyContainsBothLogicalModuleSelectors(): void
    {
        $coreRoot = dirname(__DIR__, 2);
        $composer = json_decode(
            (string) file_get_contents($coreRoot . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame('liquidstack/core', $composer['name']);
        self::assertSame(
            'self.version',
            $composer['replace']['liquidstack/webadmin'] ?? null
        );
        self::assertSame(
            'self.version',
            $composer['replace']['liquidstack/blog'] ?? null
        );
        self::assertSame(
            'self.version',
            $composer['replace']['liquidstack/commerce'] ?? null
        );
        self::assertArrayNotHasKey(
            'liquidstack/webadmin',
            $composer['require']
        );
        self::assertArrayNotHasKey(
            'liquidstack/blog',
            $composer['require']
        );
        self::assertArrayNotHasKey(
            'liquidstack/commerce',
            $composer['require']
        );
        self::assertArrayNotHasKey('ext-dom', $composer['require']);
        self::assertSame(
            '^1.31',
            $composer['require']['symfony/polyfill-intl-normalizer'] ?? null,
            'La identidad canónica de etiquetas no puede depender de que '
                . 'ext-intl esté instalada en el stack consumidor.'
        );
        self::assertSame(
            'Required for WebAdmin Calendar description validation and, when Blog is enabled, structured HTML '
                . 'sanitization and consent-safe iframe projection.',
            $composer['suggest']['ext-dom'] ?? null
        );
        self::assertSame(
            [
                'Composer\\Config::disableProcessTimeout',
                '@php tools/build-managed-file-history.php',
            ],
            $composer['scripts']['release:prepare'] ?? null
        );
        foreach (['test', 'test:mysql-integration', 'test:module-e2e'] as $script) {
            self::assertSame(
                'Composer\\Config::disableProcessTimeout',
                $composer['scripts'][$script][0] ?? null,
                sprintf('%s debe admitir suites superiores a 300 segundos.', $script)
            );
        }

        $catalog = ModuleCatalog::fromCoreRoot($coreRoot);
        $catalogSelectors = array_map(
            static fn ($definition): string => $definition->packageName(),
            array_values($catalog->all())
        );
        $replaceSelectors = array_keys($composer['replace']);
        sort($catalogSelectors, SORT_STRING);
        sort($replaceSelectors, SORT_STRING);
        self::assertSame($catalogSelectors, $replaceSelectors);
        self::assertSame(
            'webadmin',
            $catalog->forPackage('liquidstack/webadmin')?->id()
        );
        self::assertSame(
            'blog',
            $catalog->forPackage('liquidstack/blog')?->id()
        );
        self::assertSame(
            'commerce',
            $catalog->forPackage('liquidstack/commerce')?->id()
        );
    }
}
