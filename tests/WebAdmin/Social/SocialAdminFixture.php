<?php

declare(strict_types=1);

use App\Core\Http\Response;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminSocialProvider;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminHttpRuntime;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;

require_once dirname(__DIR__) . '/Forms/FormsFixture.php';

/** Test-only in-memory WebAdmin. Never loads the consumer database. */
final class SocialAdminFixture implements WebAdminHttpRuntimeFactoryInterface
{
    public readonly FormsFixture $f;
    public readonly ModuleRouteCollection $routes;
    public readonly WebAdminHttpRuntime $runtime;

    public function __construct(string $projectRoot, array $environment = [])
    {
        $f = $this->f = new FormsFixture();
        $tables = WebAdminTableNames::fromPdo($f->pdo, 'wa_');
        $config = WebAdminConfig::defaults();
        $registry = ModuleRegistry::forProject($projectRoot, dirname(__DIR__, 3));
        $this->runtime = new WebAdminHttpRuntime(
            $config,
            new WebAdminAuthenticationService(
                new WebAdminAuthenticationRepository($f->pdo, $tables), $config,
                $f->securityKey, $f->clock, new RandomUuidV4Generator()
            ),
            new WebAdminAuthorizationService($f->pdo, $tables, $f->clock),
            navigation: WebAdminNavigationCatalogFactory::fromRegistry($registry)
        );
        $this->routes = new ModuleRouteCollection();
        $this->routes->claimPrefix('webadmin', '/admin', static fn() => new Response(404), static fn() => new Response(405));
        (new WebAdminSocialProvider($this))->registerRoutes($this->routes, new ModuleRuntimeContext(
            $projectRoot, $environment + ['RAIZ' => 'https://example.test', 'DEV_MODE' => '0']
        ));
    }

    public function create(ModuleRuntimeContext $context, WebAdminConfig $config): WebAdminHttpRuntime
    {
        return $this->runtime;
    }
}
