<?php

declare(strict_types=1);

use App\Core\Routing\LocalizedRouteMap;
use PHPUnit\Framework\TestCase;

final class LocalizedRouteMapTest extends TestCase
{
    public function testExplicitIdentityDoesNotDependOnArrayPosition(): void
    {
        $routes = [
            'es' => [
                '/orphan/' => ['translation_key' => 'orphan'],
                '/tenis/' => ['translation_key' => 'tenis'],
            ],
            'eu' => ['/eu/tenisa/' => ['translation_key' => 'tenis']],
        ];
        self::assertSame(['es' => '/tenis/', 'eu' => '/eu/tenisa/'], LocalizedRouteMap::equivalents('es', '/tenis/', $routes));
        self::assertSame(['es' => '/orphan/'], LocalizedRouteMap::equivalents('es', '/orphan/', $routes));
        self::assertSame(['es' => '/tenis/', 'eu' => '/eu/tenisa/'], LocalizedRouteMap::equivalents('eu', '/eu/tenisa/', $routes));
    }

    public function testAmbiguousTargetIsOmittedInsteadOfPickingFirst(): void
    {
        $routes = [
            'es' => ['/tenis/' => ['translation_key' => 'tenis']],
            'eu' => [
                '/eu/tenisa/' => ['translation_key' => 'tenis'],
                '/eu/tenisa-old/' => ['translation_key' => 'tenis'],
            ],
        ];
        self::assertSame(['es' => '/tenis/'], LocalizedRouteMap::equivalents('es', '/tenis/', $routes));
    }

    public function testRoutesWithoutNewAttributeKeepLegacyMapping(): void
    {
        $routes = ['es' => ['/es/tenis' => []], 'eu' => ['/eu/tenisa' => []]];
        self::assertSame(['es' => '/es/tenis', 'eu' => '/eu/tenisa'], LocalizedRouteMap::equivalents('es', '/es/tenis', $routes));
    }
}
