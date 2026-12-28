<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\Http\Admin\{AccountsAccessCatalogLoader,AccountsAdminRuntime,AccountsAdminRuntimeFactory,AccountsAdminRuntimeFactoryInterface};
use App\Core\Http\Request;
use App\Core\Modules\Accounts\{AccountsAdminRouteProvider,AccountsAdminNavigationProvider};
use App\Core\Modules\WebAdmin\WebAdminRouteProvider;
use App\Core\Modules\{ModuleRegistry,ModuleRuntimeContext};
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Configuration\{WebAdminConfig,WebAdminConfigLoader};
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use PHPUnit\Framework\TestCase;
final class AccountsAdminProviderTest extends TestCase
{
    private string $root; private string $core;
    protected function setUp(): void
    {
        $this->core = dirname(__DIR__, 2); $this->root = sys_get_temp_dir() . '/ls-accounts-admin-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/App/config/modules', 0777, true); file_put_contents($this->root . '/App/config/langs.php', "<?php return ['es','eu'];");
    }
    protected function tearDown(): void
    {
        $root = realpath($this->root); $temp = realpath(sys_get_temp_dir());
        if ($root !== false && $temp !== false && dirname($root) === $temp && str_starts_with(basename($root), 'ls-accounts-admin-')) $this->remove($root);
    }
    private function remove(string $path): void { foreach (new \DirectoryIterator($path) as $entry) if (!$entry->isDot()) { if ($entry->isDir() && !$entry->isLink()) $this->remove($entry->getPathname()); else unlink($entry->getPathname()); } rmdir($path); }
    private function configure(array $modules): ModuleRuntimeContext
    {
        $requirements = ['liquidstack/core' => '*']; foreach ($modules as $module) $requirements['liquidstack/' . $module] = '*';
        file_put_contents($this->root . '/composer.json', json_encode(['require' => $requirements], JSON_THROW_ON_ERROR));
        return new ModuleRuntimeContext($this->root, ['RAIZ' => 'https://portal.example.invalid', 'DEV_MODE' => 'false']);
    }
    private function spy(): AccountsAdminRuntimeFactoryInterface
    {
        return new class implements AccountsAdminRuntimeFactoryInterface { public int $calls = 0; public function create(ModuleRuntimeContext $context, WebAdminConfig $config): AccountsAdminRuntime { $this->calls++; throw new \LogicException('Runtime must not be constructed.'); } };
    }
    private function request(string $method, string $path, array $form = [], array $query = [], array $headers = [], array $cookies = []): Request
    {
        return Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'HTTP_HOST' => 'portal.example.invalid', 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'], $query, $form, $cookies, $headers + ($method === 'POST' ? ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://portal.example.invalid'] : []), $method === 'POST' ? http_build_query($form) : '');
    }
    public function testAccountsOnlyClaimsNoAdminRoutesOrNavigation(): void
    {
        $context = $this->configure(['accounts']); $spy = $this->spy(); $routes = new ModuleRouteCollection();
        (new AccountsAdminRouteProvider($spy))->registerRoutes($routes, $context);
        self::assertNull($routes->dispatch($this->request('GET', '/admin/accounts'))); self::assertSame(0, $spy->calls);
        $registry = ModuleRegistry::forProject($this->root, $this->core); self::assertFalse($registry->isEnabled('webadmin')); self::assertSame([], $registry->webAdminNavigationProviders());
    }
    public function testAdminChildClaimCanRegisterBeforeParentAndRejectsHostileRequestsBeforePdo(): void
    {
        $context = $this->configure(['accounts', 'webadmin']); $spy = $this->spy(); $routes = new ModuleRouteCollection();
        (new AccountsAdminRouteProvider($spy))->registerRoutes($routes, $context); (new WebAdminRouteProvider())->registerRoutes($routes, $context);
        $anonymous = $routes->dispatch($this->request('GET', '/admin/accounts')); self::assertSame(303, $anonymous->status()); self::assertSame('/admin/login', $anonymous->headers()['Location']);
        $portalOnly = $routes->dispatch($this->request('GET', '/admin/accounts', cookies: ['LS_ACCOUNTS_SID' => str_repeat('x', 43)])); self::assertSame(303, $portalOnly->status());
        $payload = ['csrf' => str_repeat('a', 43), 'code' => 'socio', 'revision' => '0', 'label' => 'Socio', 'permissions' => ['portal']];
        foreach ([
            $this->request('POST', '/admin/accounts/users/delete', ['id' => 'not-a-uuid', 'version' => '1']),
            $this->request('POST', '/admin/accounts/users/categories', ['id' => '33333333-3333-4333-8333-333333333333', 'revision' => '0', 'new_category' => 'Example'], headers: ['origin' => 'null']),
            $this->request('POST', '/admin/accounts/users/delete', ['id' => '33333333-3333-4333-8333-333333333333', 'version' => '1'], headers: ['origin' => 'null']),
            $this->request('POST', '/admin/accounts/users/invite', ['email' => 'family@example.invalid', 'locale' => 'eu'], headers: ['origin' => 'null']),
            $this->request('POST', '/admin/accounts/users/invite', ['email' => 'family@example.invalid', 'locale' => 'es', 'permissions' => ['portal']]),
            $this->request('POST', '/admin/accounts/roles/save', $payload, headers: ['origin' => 'https://attacker.example.invalid']),
            $this->request('POST', '/admin/accounts/roles/save', $payload, headers: ['origin' => 'null']),
            $this->request('POST', '/admin/accounts/roles/save', $payload, headers: ['host' => 'wrong.example.invalid']),
            $this->request('POST', '/admin/accounts/roles/save', $payload + ['admin_role' => 'owner']),
            $this->request('POST', '/admin/accounts/roles/save', array_replace($payload, ['permissions' => ['nested' => ['bad']]])),
            $this->request('GET', '/admin/accounts', query: ['unexpected' => 'value']),
        ] as $request) self::assertSame(400, $routes->dispatch($request)->status());
        self::assertSame(0, $spy->calls);
        self::assertSame(405, $routes->dispatch($this->request('GET', '/admin/accounts/users/delete'))->status());
        self::assertSame(405, $routes->dispatch($this->request('GET', '/admin/accounts/users/categories'))->status());
        self::assertSame(405, $routes->dispatch($this->request('GET', '/admin/accounts/roles/save'))->status());
        $head = $routes->dispatch($this->request('HEAD', '/admin/accounts')); self::assertSame(303, $head->status()); self::assertSame('', $head->body());
    }
    public function testCustomAdminBaseIsUsedWithoutClaimingTheDefault(): void
    {
        $context = $this->configure(['accounts', 'webadmin']); file_put_contents($this->root . '/App/config/modules/webadmin.php', "<?php return ['path'=>'/gestor'];");
        $spy = $this->spy(); $routes = new ModuleRouteCollection(); (new AccountsAdminRouteProvider($spy))->registerRoutes($routes, $context);
        self::assertNull($routes->dispatch($this->request('GET', '/admin/accounts')));
        $response = $routes->dispatch($this->request('GET', '/gestor/accounts')); self::assertSame(303, $response->status()); self::assertSame('/gestor/login', $response->headers()['Location']); self::assertSame(0, $spy->calls);
    }
    public function testExplicitCapabilityOwnerSupportsAccountsWithoutChangingTheDefaultConstraint(): void
    {
        $item = (new AccountsAdminNavigationProvider())->webAdminNavigationItem(); self::assertSame('accounts', $item->module()); self::assertSame('webadmin', $item->capabilityOwner()); self::assertSame('webadmin.users.capabilities.manage', $item->requiredCapability());
        $normal = new WebAdminNavigationItem('blog', 'Blog', '/blog', 'blog.articles.view'); self::assertSame('blog', $normal->capabilityOwner());
        $this->expectException(\InvalidArgumentException::class); new WebAdminNavigationItem('accounts', 'Accounts', '/accounts', 'webadmin.users.capabilities.manage');
    }
    public function testCatalogLoaderIsPrivateDataOnlyAndRejectsOutputOrInvalidPaths(): void
    {
        file_put_contents($this->root . '/App/config/accounts-access.php', "<?php return ['permissions'=>['portal'=>['label'=>'Portal','paths'=>['es'=>['/area-socio/','/area-socio/otra-zona/'],'eu'=>['/eu/bazkide-gunea/']]]]];");
        $catalog = (new AccountsAccessCatalogLoader())->load($this->root); self::assertSame(['portal'], $catalog->codes());
        self::assertSame(['/area-socio/', '/area-socio/otra-zona/'], $catalog->entries()['portal']['paths']['es']);
        file_put_contents($this->root . '/App/config/accounts-access.php', "<?php echo 'private-output'; return ['permissions'=>[]];");
        ob_start();
        try { (new AccountsAccessCatalogLoader())->load($this->root); self::fail('Output was accepted.'); } catch (\RuntimeException $error) { self::assertSame('accounts.access_catalog_unavailable', $error->getMessage()); }
        finally { self::assertSame('', ob_get_clean()); }
    }
    public function testManualInvitationsOnlyAllowDeclaredDirectPermissionsAndRequireOptIn(): void
    {
        $file = $this->root . '/App/config/accounts-access.php';
        $loader = new AccountsAccessCatalogLoader();
        self::assertSame([], $loader->load($this->root)->invitationPermissions());
        $config = ['permissions' => ['portal' => ['label' => 'Zona privada']]];
        file_put_contents($file, '<?php return ' . var_export($config + ['invitations' => ['permissions' => ['portal']]], true) . ';');
        self::assertSame(['portal'], $loader->load($this->root)->invitationPermissions());
        foreach ([null, [], ['roles' => ['portal']], ['permissions' => []], ['permissions' => ['unknown']],
                  ['permissions' => ['webadmin.access']], ['permissions' => ['portal', 'portal']]] as $invalid) {
            file_put_contents($file, '<?php return ' . var_export($config + ['invitations' => $invalid], true) . ';');
            try { $loader->load($this->root); self::fail('Invalid opt-in accepted.'); }
            catch (\RuntimeException $error) { self::assertSame('accounts.access_catalog_unavailable', $error->getMessage()); }
        }
    }
}
