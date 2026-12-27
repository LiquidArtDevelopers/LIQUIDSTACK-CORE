<?php
declare(strict_types=1);
namespace Tests\Accounts;

use App\Core\Accounts\Configuration\{AccountsConfig, AccountsConfigException};
use App\Core\Accounts\Http\Admin\AccountsAccessCatalog;
use App\Core\Accounts\Http\AccountsPageState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountsPublicPathTest extends TestCase
{
    private const PATHS = [
        'home' => '/es/cuenta', 'login' => '/es/cuenta/acceder', 'recover' => '/es/cuenta/recuperar',
        'reset' => '/es/cuenta/restablecer', 'documents' => '/es/cuenta/docs', 'communications' => '/es/cuenta/avisos',
    ];

    public function testBothSpellingsWorkWithoutRewritingLinksOrOperationalEndpoints(): void
    {
        foreach (['', '/'] as $suffix) {
            $paths = array_map(static fn(string $p) => $p . $suffix, self::PATHS);
            $config = new AccountsConfig(publicPaths: ['es' => $paths]);
            new AccountsAccessCatalog(['portal' => ['label' => 'Portal', 'paths' => ['es' => ['/', $paths['home']]]]]);
            $state = new AccountsPageState($config, 'es', 'login');
            self::assertSame($paths['home'], $state->path('area'));
            self::assertSame($paths['recover'], $state->path('recovery'));
            self::assertSame($config->backendPath() . '/login', $state->action());
        }
    }

    public static function invalidPaths(): iterable
    {
        foreach (['/', '//host', '/es//foo', '/es/foo//', '/es/foo?', '/es/foo#', '/es/x/../y',
            '/es/cuenta/acceder/', '/backend', '/backend/x', '/es/%20', "/es/foo\n"] as $path) yield [$path];
    }

    #[DataProvider('invalidPaths')]
    public function testRejectsAmbiguousOrInvalidPaths(string $path): void
    {
        $this->expectException(AccountsConfigException::class);
        new AccountsConfig(basePath: '/backend', publicPaths: ['es' => ['home' => $path] + self::PATHS]);
    }
}
