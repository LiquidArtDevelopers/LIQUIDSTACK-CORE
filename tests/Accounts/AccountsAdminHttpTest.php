<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\AccountsRoleService;
use App\Core\Accounts\AccountsService;
use App\Core\Accounts\{AccountsCategories,AccountsProfileStore};
use App\Core\Accounts\Persistence\AccountsProfileRepository;
use App\Core\Accounts\Domain\{AccountsPolicy,AdmissionProvider,MailDelivery,ResetMessage};
use App\Core\Accounts\Security\LocalCredentialVerifier;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Accounts\Http\Admin\{AccountsAccessCatalog,AccountsAccessCatalogLoader,AccountsAdminAccess,AccountsAdminActor,AccountsAdminController,AccountsAdminDenied,AccountsAdminRequestPolicy,AccountsAdminRuntime,AccountsAdminRuntimeFactoryInterface};
use App\Core\Accounts\Persistence\{AccountsRepository,AccountsRoleRepository};
use App\Core\Http\{Request,Response};
use App\Core\Modules\Accounts\{AccountsAdminRouteProvider,AccountsAdminNavigationProvider,AccountsMigrationProvider};
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Http\{WebAdminPageAssets,WebAdminShellContext};
use PDO;
use PHPUnit\Framework\TestCase;

final class AccountsAdminTestAccess implements AccountsAdminAccess
{
    public bool $manage = true; public bool $suspend = true; public bool $mutationAllowed = true; public int $mutations = 0;
    public string $sid; public string $csrf;
    public function __construct(private readonly PDO $pdo) { $this->sid = str_repeat('a', 43); $this->csrf = str_repeat('b', 43); }
    public function resolve(Request $request): AccountsAdminActor|Response
    {
        if ($request->cookie('LS_WEBADMIN_SID') !== $this->sid) return new Response(303, '', ['Location' => '/admin/login']);
        if (!$this->manage) return new Response(403, 'Forbidden');
        return new AccountsAdminActor($this->sid, $request->method() === 'HEAD' ? '' : $this->csrf, 'test-operator');
    }
    public function can(AccountsAdminActor $actor, string $capability): bool { return $capability === self::SUSPEND ? $this->suspend : $this->manage; }
    public function authorizeMutation(AccountsAdminActor $actor, array $capabilities): void
    {
        if (!$this->pdo->inTransaction()) throw new \LogicException('Operator gate must run inside the mutation.');
        $this->mutations++;
        if (!$this->mutationAllowed) throw new AccountsAdminDenied();
    }
    public function shell(AccountsAdminActor $actor, string $activePath): WebAdminShellContext
    {
        return new WebAdminShellContext('/admin', $actor->csrfToken(), $activePath, moduleNavigation: [(new AccountsAdminNavigationProvider())->webAdminNavigationItem()], assets: new WebAdminPageAssets(['/assets/modules/accounts/accounts-admin.css'], ['/assets/modules/accounts/accounts-admin.js']));
    }
}
final class AccountsAdminHttpTest extends TestCase
{
    private PDO $pdo;
    private AccountsRepository $accounts;
    private AccountsRoleService $roles;
    private AccountsAdminTestAccess $access;
    private AccountsAdminRuntime $runtime;
    private AccountsAdminController $controller;
    private string $id = '11111111-1111-4111-8111-111111111111';
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->pdo->exec('CREATE TABLE ls_webadmin_state (state_key TEXT PRIMARY KEY, value_text TEXT NOT NULL, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        foreach (AccountsMigrationProvider::migrations() as $migration) foreach ($migration->statementsFor('sqlite', MigrationScope::forTablePrefix('accounts', 'ls_accounts_')) as $sql) $this->pdo->exec($sql);
        $this->accounts = new AccountsRepository($this->pdo);
        $this->accounts->provision($this->id, 'member@example.invalid', 'Member <script>', null, [], time());
        $catalog = new AccountsAccessCatalog(['portal' => ['label' => 'Área de socios', 'description' => 'Acceso al portal', 'paths' => ['es' => ['/area-socio/', '/area-socio/segunda-zona/'], 'eu' => ['/eu/bazkide-gunea/', '/eu/bazkide-gunea/beste-gunea/']]], 'documents.read' => ['label' => 'Documentos', 'paths' => ['es' => '/area-socio/documentos-club/']], 'communications.read' => ['label' => 'Comunicados']]);
        $this->roles = new AccountsRoleService(new AccountsRoleRepository($this->pdo), $catalog->codes());
        $this->access = new AccountsAdminTestAccess($this->pdo);
        $this->runtime = new AccountsAdminRuntime(WebAdminConfig::defaults(), new AccountsConfig(), $this->roles, $this->access, $catalog,
            categories: new AccountsCategories(new AccountsProfileRepository($this->pdo, admin: \App\Core\WebAdmin\Persistence\WebAdminTableNames::fromPdo($this->pdo, 'ls_webadmin_')), ['Grupo A', 'Grupo B']));
        $this->controller = new AccountsAdminController($this->runtime);
    }
    private function request(string $method, string $path, array $form = [], array $query = [], array $headers = [], ?array $cookies = null): Request
    {
        return Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'HTTP_HOST' => 'portal.example.invalid', 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'], $query, $form, $cookies ?? ['LS_WEBADMIN_SID' => $this->access->sid], $headers + ($method === 'POST' ? ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://portal.example.invalid'] : []), $method === 'POST' ? http_build_query($form) : '');
    }
    public function testPanelLanguageChangesOnlyAccountsLabelsAndPreservesInvitationLocaleAndUserData(): void
    {
        $dir = sys_get_temp_dir() . '/account-panel-' . bin2hex(random_bytes(6));
        $file = $dir . '/App/config/webadmin-brand.php';
        self::assertTrue(mkdir(dirname($file), 0700, true));
        try {
            file_put_contents($file, "<?php return ['panel_languages' => ['es', 'eu']];");
            $middleware = WebAdminUi::forProject($dir, '/admin', []);
        } finally {
            unlink($file);
            rmdir(dirname($file));
            rmdir($dir . '/App');
            rmdir($dir);
        }
        self::assertNotNull($middleware);
        $paths = [];
        foreach (AccountsConfig::PUBLIC_PATH_NAMES as $name) $paths['es'][$name] = "/es/portal/$name/";
        $copy = ['prefix'=>'Acepto las', 'terms_label'=>'condiciones', 'terms_url'=>'/uso/', 'between'=>'y he leído la',
            'privacy_label'=>'información de privacidad', 'privacy_url'=>'/privacidad/', 'suffix'=>'.'];
        $config = new AccountsConfig(publicPaths:$paths, registrationMode:'invitation', acceptanceVersion:'v3', acceptance:['es'=>$copy]);
        $catalog = new AccountsAccessCatalog($this->runtime->catalog->entries(), ['portal']);
        $controller = new AccountsAdminController(new AccountsAdminRuntime(WebAdminConfig::defaults(),
            $config, $this->roles, $this->access, $catalog, static fn() => throw new \LogicException('Unexpected mail operation'),
            $this->runtime->categories));
        $this->roles->createRole('socios', 'Usuarios web', ['portal']);
        $this->roles->setAdminAlias($this->id, 'Cuentas', 1);
        $cookies = ['LS_WEBADMIN_SID' => $this->access->sid, 'ls_wa_lang' => 'eu'];
        $get = function (string $operation, string $suffix = '', array $query = []) use ($controller, $middleware, $cookies): string {
            $request = $this->request('GET', '/admin/accounts' . $suffix, query:$query, cookies:$cookies);
            $response = $middleware($request, fn(Request $r) => $controller->handle($operation, $r));
            self::assertSame(200, $response->status());
            return $response->body();
        };
        $directory = $get('index');
        self::assertStringContainsString('Webguneko erabiltzaileak', $directory);
        self::assertStringContainsString('Gonbidapen berria', $directory);
        self::assertStringContainsString('Mezuaren hizkuntza', $directory);
        self::assertStringContainsString('value="es">Gaztelania', $directory);
        self::assertStringContainsString('Ezizena · Cuentas', $directory);
        self::assertStringContainsString('Member &lt;script&gt;', $directory);
        self::assertStringContainsString('Kategoria guztiak', $directory);
        $user = $get('user', '/user', ['id' => $this->id, 'alias_saved' => '1']);
        self::assertStringContainsString('Barneko ezizena gorde da.', $user);
        self::assertStringContainsString('Banaketa-kategoriak', $user);
        self::assertStringContainsString('Kategoriak gorde', $user);
        self::assertStringContainsString('Gonbidapena berriro bidali', $user);
        self::assertStringContainsString('Grupo A', $user);
        $roles = $get('roles', '/roles', ['role' => 'socios']);
        self::assertStringContainsString('Rolak eta sarbideak', $roles);
        self::assertStringContainsString('>Usuarios web</strong>', $roles);
        self::assertStringContainsString('value="portal"', $roles);
        self::assertStringContainsString('>Rola gorde</button>', $roles);
        $post = $this->request('POST', '/admin/accounts/users/alias', [
            'id' => $this->id, 'version' => '1', 'admin_alias' => 'Test', 'csrf' => str_repeat('c', 43),
        ], cookies:$cookies);
        $failed = $middleware($post, fn(Request $r) => $controller->handle('alias', $r));
        self::assertSame(403, $failed->status());
        self::assertStringContainsString('Inprimakia iraungi da.', $failed->body());
        self::assertSame(0, $this->access->mutations);
        self::assertSame('Cuentas', $this->roles->account($this->id)['admin_alias']);
        self::assertSame('es', WebAdminUi::language());
    }

    public function testCampaignAcceptsEarlierRecordedActivationsAndStillRequiresAccess(): void
    {
        $paths = [];
        foreach (AccountsConfig::PUBLIC_PATH_NAMES as $name) $paths['es'][$name] = "/es/portal/$name/";
        $copy = ['prefix'=>'Acepto las', 'terms_label'=>'condiciones', 'terms_url'=>'/uso/', 'between'=>'y he leído la',
            'privacy_label'=>'información de privacidad', 'privacy_url'=>'/privacidad/', 'suffix'=>'.'];
        $config = new AccountsConfig(publicPaths:$paths, registrationMode:'invitation', acceptanceVersion:'v3', acceptance:['es'=>$copy]);
        $runtime = new AccountsAdminRuntime(WebAdminConfig::defaults(), $config, $this->roles, $this->access,
            $this->runtime->catalog, categories:$this->runtime->categories);
        $audience = new \App\Core\Communications\CampaignAudience($runtime, 'portal');
        $old = '22222222-2222-4222-8222-222222222222';
        $new = '33333333-3333-4333-8333-333333333333';
        $missing = '44444444-4444-4444-8444-444444444444';
        foreach ([$old=>'v2', $new=>'v3', $missing=>null] as $id=>$version) {
            $this->accounts->provision($id, $id.'@example.test', 'Example', 'synthetic', ['portal'], time());
            if ($version !== null) {
                $this->pdo->prepare("INSERT INTO ls_accounts_activation (account_id,admin_alias,accepted_at,accepted_version) VALUES (?,'',?,?)")
                    ->execute([$id,time(),$version]);
            }
        }
        $draft = ['scope'=>'all'];
        self::assertSame([$old,$new], array_column($audience->recipients($draft), 'id'));
        self::assertNull($audience->resolve($missing, $draft));
        self::assertSame('v2', $this->roles->account($old)['accepted_version']);
        $this->roles->suspendAccount($old, 1);
        self::assertNull($audience->resolve($old, $draft));
    }

    public function testCampaignReviewUsesCurrentPermissionsAndUniqueRecipients(): void
    {
        $root = sys_get_temp_dir() . '/campaign-review-' . bin2hex(random_bytes(6));
        mkdir($root . '/app/App/config', 0700, true);
        try {
            file_put_contents($root . '/app/App/config/communications.php', "<?php return ['permission'=>'portal'];");
            $context = new ModuleRuntimeContext($root . '/app', [
                'LIQUIDSTACK_WEBADMIN_SECURITY_KEY'=>str_repeat('k', 43),
                'LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'=>$root . '/media',
            ]);
            $tables = \App\Core\WebAdmin\Persistence\WebAdminTableNames::fromPdo($this->pdo, 'ls_webadmin_');
            $runtime = new AccountsAdminRuntime($this->runtime->webadmin, $this->runtime->accounts, $this->roles,
                $this->access, $this->runtime->catalog, categories:$this->runtime->categories,
                activity:new \App\Core\Communications\MailActivity($this->pdo, $tables));
            $controller = new \App\Core\Communications\CommunicationsController($runtime, $context);
            $service = new \App\Core\Communications\Communications($context);
            $audience = $service->audience($runtime);
            $id = '22222222-2222-4222-8222-222222222222';
            $this->accounts->provision($id, 'active@example.test', 'Example', 'synthetic', ['portal'], time());
            $this->accounts->provision('33333333-3333-4333-8333-333333333333', 'other@example.test', '', 'synthetic', [], time());
            $runtime->categories->replace($id, [], 'Taller', 0, static fn()=>null);
            $group = array_key_first($runtime->categories->memberships($id));
            $post = ['csrf'=>$this->access->csrf, 'action'=>'review', 'subject'=>'Aviso', 'body'=>"A\nB", 'scope'=>'selection',
                'categories'=>[$group], 'people'=>[$id]];
            $send = fn(array $p) => $controller->handle($this->request('POST', '/admin/communications', $p));
            self::assertCount(1, $audience->directory()['people']);
            self::assertCount(1, $audience->recipients($post));
            self::assertSame(403, $send(['csrf'=>'bad']+$post)->status());
            $this->access->manage = false;
            self::assertSame(403, $send($post)->status());
            $this->access->manage = true;
            $response = $send($post);
            self::assertSame(200, $response->status(), $response->body());
            self::assertSame(1, preg_match('/name="id" value="([^"]+)"/', $response->body(), $m));
            $confirm = ['action'=>'confirm', 'confirm'=>'1', 'id'=>$m[1]] + $post;
            self::assertSame(200, $send(['subject'=>'Unreviewed']+$confirm)->status());
            self::assertSame([], $service->queue()->history());
            $this->access->mutationAllowed = false;
            self::assertSame(403, $send($confirm)->status());
            $this->access->mutationAllowed = true;
            self::assertSame(303, $send(['body'=>"A\r\nB"]+$confirm)->status());
            self::assertSame(303, $send($confirm)->status());
            self::assertCount(1, $service->queue()->history());
            $onlyCategory = ['people'=>[]]+$post;
            $before = $audience->resolve($id, $onlyCategory);
            $runtime->categories->replace($id, [], '', 1, static fn()=>null);
            self::assertNull($audience->resolve($id, $onlyCategory));
            $runtime->categories->replace($id, [], 'Taller', 2, static fn()=>null);
            self::assertNotSame($before['eligibility'], $audience->resolve($id, $onlyCategory)['eligibility']);
            $this->roles->suspendAccount($id, 1);
            self::assertNull($audience->resolve($id, $post));
            self::assertSame(200, $send($confirm)->status());
            self::assertCount(1, $service->queue()->history());
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($root);
        }
    }

    private function post(string $operation, array $input, bool $json = false): Response
    {
        return $this->controller->handle($operation, $this->request('POST', '/admin/accounts/action', ['csrf' => $this->access->csrf] + $input, headers: $json ? ['accept' => 'application/json', 'x-liquidstack-accounts-admin' => 'async'] : []));
    }
    private function role(string $code = 'socio', array $permissions = ['portal']): void { $this->roles->createRole($code, 'Socio', $permissions); }
    public function testDistributionCategoriesPersistAndFilterWithoutChangingAnyGrant(): void
    {
        $other = '22222222-2222-4222-8222-222222222222';
        $this->accounts->provision($other, 'other@example.invalid', 'Other', null, [], time());
        $store = new AccountsProfileStore(new AccountsProfileRepository($this->pdo, admin: \App\Core\WebAdmin\Persistence\WebAdminTableNames::fromPdo($this->pdo, 'ls_webadmin_')));
        $store->put($this->id, 'consumer.profile', ['secret' => 'UNRELATED PROFILE'], 0);
        $service = $this->runtime->categories;
        [$group, $second] = array_keys($service->directory([])['labels']);
        $get = fn(array $query = []) => $this->controller->handle('index', $this->request('GET', '/admin/accounts', query: $query))->body();
        $detail = fn() => $this->controller->handle('user', $this->request('GET', '/admin/accounts/user', query: ['id' => $this->id]))->body();
        self::assertStringContainsString('#accounts-categories', $get());
        self::assertStringContainsString('action="/admin/accounts/users/categories"', $detail());
        self::assertStringNotContainsString('UNRELATED PROFILE', $detail());
        $before = $this->roles->accountRoles($this->id);
        $input = ['id' => $this->id, 'revision' => '0', 'categories' => [$group], 'new_category' => '  Taller   &  música  '];
        $result = $this->post('categories', $input);
        self::assertSame(303, $result->status());
        self::assertSame('/admin/accounts/user?id=' . $this->id . '&categories_saved=1', $result->headers()['Location']);
        $fresh = new AccountsCategories(new AccountsProfileRepository($this->pdo, admin: \App\Core\WebAdmin\Persistence\WebAdminTableNames::fromPdo($this->pdo, 'ls_webadmin_')));
        $members = $fresh->memberships($this->id);
        self::assertCount(2, $members);
        self::assertStringContainsString('Taller &amp; música', $detail());
        self::assertStringContainsString('name="categories[]" value="' . $group . '" checked', $detail());
        self::assertStringNotContainsString($members[$group], $detail() . $get());
        $filtered = $get(['category' => $group, 'status' => 'pending', 'q' => 'example']);
        self::assertStringContainsString('1 cuenta encontrada', $filtered);
        self::assertStringContainsString('value="' . $group . '" selected', $filtered);
        self::assertStringContainsString('member@example.invalid', $filtered);
        self::assertStringNotContainsString('other@example.invalid', $filtered);
        self::assertStringContainsString('0 cuentas encontradas', $get(['category' => $second]));
        $same = $this->post('categories', array_replace($input, ['revision' => '1', 'new_category' => 'TALLER & MÚSICA']), true);
        self::assertSame(200, $same->status());
        self::assertSame($members, $fresh->memberships($this->id));
        self::assertSame(1, $store->get($this->id, AccountsCategories::PROFILE)->revision());
        self::assertSame(303, $this->post('categories', array_replace($input, ['id' => $other, 'new_category' => '']))->status());
        self::assertNotSame($members[$group], $fresh->memberships($other)[$group]);
        $page = $this->roles->listAccounts(page: 2, perPage: 1, category: $group);
        self::assertSame(2, $page->total());
        self::assertSame($other, $page->items()[0]['id']);
        self::assertSame(303, $this->post('categories', ['id' => $this->id, 'revision' => '1', 'new_category' => ''])->status());
        self::assertSame([], $fresh->memberships($this->id));
        self::assertSame(303, $this->post('categories', array_replace($input, ['revision' => '2']))->status());
        self::assertNotSame($members[$group], $fresh->memberships($this->id)[$group]);
        self::assertSame($before->authVersion(), $this->roles->accountRoles($this->id)->authVersion());
        self::assertSame([], $this->roles->accountRoles($this->id)->effectivePermissions());
        self::assertSame([], $this->roles->accountRoles($this->id)->roles());
        self::assertSame(['secret' => 'UNRELATED PROFILE'], $store->get($this->id, 'consumer.profile')->data());
        $this->roles->suspendAccount($this->id, $before->authVersion());
        self::assertSame(303, $this->post('deleteAccount', [
            'id' => $this->id, 'version' => (string)$this->roles->accountRoles($this->id)->authVersion(),
            'confirm_email' => 'member@example.invalid', 'confirm' => 'delete',
        ])->status());
        self::assertSame([], $fresh->memberships($this->id));
        self::assertCount(1, $fresh->memberships($other));
    }

    /** Submit just the page of accounts visible to an operator when the form opened. */
    private function catalogForm(string $key, string $label, array $visible, array $checked): array
    {
        $directory = $this->runtime->categories->directory($visible);
        $payload = ['category' => $key, 'label' => $label, 'revision' => (string)$directory['catalog_revision']];
        foreach ($directory['accounts'] as $id => $row) $payload['versions'][$id] = (string)$row['revision'];
        if ($checked) $payload['checked'] = $checked;
        return $payload;
    }

    public function testCatalogPreservesMembershipAcrossPagesAndRenameButNeverRevivesRevokedDeliveries(): void
    {
        $other = '22222222-2222-4222-8222-222222222222';
        $this->accounts->provision($other, 'other@example.invalid', 'Other', null, [], time());
        $categories = $this->runtime->categories;
        $before = $this->roles->accountRoles($this->id);
        $all = [$this->id, $other];
        $labels = static fn() => $categories->directory([])['labels'];
        $initial = array_key_first($labels());
        self::assertSame(303, $this->post('categories', [
            'id' => $this->id, 'revision' => '0', 'new_category' => '', 'categories' => [$initial],
        ])->status());
        $unrelated = $categories->memberships($this->id);
        $create = $this->catalogForm('', '  Taller   de  teatro  ', $all, $all);
        self::assertSame(200, $this->post('catalog', $create, true)->status());
        $key = array_search('Taller de teatro', $labels(), true);
        self::assertIsString($key);
        $first = $categories->memberships($this->id)[$key];
        $second = $categories->memberships($other)[$key];
        self::assertNotSame($first, $second);
        self::assertSame(2, $this->roles->listAccounts(category: $key)->total());

        $rename = $this->catalogForm($key, 'Teatro y danza', [$this->id], [$this->id]);
        self::assertSame(303, $this->post('catalog', $rename)->status());
        self::assertSame('Teatro y danza', $labels()[$key]);
        self::assertSame($first, $categories->memberships($this->id)[$key]);
        self::assertSame($second, $categories->memberships($other)[$key]);

        $withdraw = $this->catalogForm($key, 'Teatro y danza', [$this->id], []);
        self::assertSame(303, $this->post('catalog', $withdraw)->status());
        self::assertSame($unrelated, $categories->memberships($this->id));
        self::assertSame($second, $categories->memberships($other)[$key]);
        $admit = $this->catalogForm($key, 'Teatro y danza', [$this->id], [$this->id]);
        self::assertSame(303, $this->post('catalog', $admit)->status());
        self::assertNotSame($first, $categories->memberships($this->id)[$key]);

        $delete = $this->catalogForm($key, 'Teatro y danza', [$this->id], [$this->id]) + ['remove' => '1'];
        self::assertSame(400, $this->post('catalog', $delete)->status());
        self::assertSame(303, $this->post('catalog', $delete + ['confirm' => 'delete'])->status());
        self::assertArrayNotHasKey($key, $labels());
        self::assertSame($unrelated, $categories->memberships($this->id));
        self::assertSame([], $categories->memberships($other));
        self::assertSame(0, $this->roles->listAccounts(category: $key)->total());

        $again = $this->catalogForm('', 'Taller de teatro', $all, [$other]);
        self::assertSame(303, $this->post('catalog', $again)->status());
        $replacement = array_search('Taller de teatro', $labels(), true);
        self::assertIsString($replacement);
        self::assertNotSame($key, $replacement);
        self::assertNotSame($second, $categories->memberships($other)[$replacement]);
        self::assertSame($before->authVersion(), $this->roles->accountRoles($this->id)->authVersion());
        self::assertSame($before->effectivePermissions(), $this->roles->accountRoles($this->id)->effectivePermissions());
    }

    public function testCatalogRejectsDuplicatesStaleEditsAndUnauthorizedChangesAtomically(): void
    {
        $categories = $this->runtime->categories;
        $ids = [$this->id];
        $labels = static fn() => $categories->directory([])['labels'];
        $create = $this->catalogForm('', 'Música', $ids, []);
        self::assertSame(303, $this->post('catalog', $create)->status());
        $key = array_search('Música', $labels(), true);
        self::assertIsString($key);
        $duplicate = $this->catalogForm('', ' MÚSICA ', $ids, $ids);
        self::assertSame(422, $this->post('catalog', $duplicate, true)->status());
        $rename = $this->catalogForm($key, 'Cine', $ids, $ids);
        $this->access->mutationAllowed = false;
        self::assertSame(403, $this->post('catalog', $rename)->status());
        $this->access->mutationAllowed = true;
        self::assertSame('Música', $labels()[$key]);
        self::assertSame([], $categories->memberships($this->id));
        self::assertSame(303, $this->post('catalog', $rename)->status());
        $saved = $categories->memberships($this->id);
        self::assertArrayHasKey($key, $saved);
        $rename['label'] = 'Otra versión';
        $stale = $this->post('catalog', $rename, true);
        self::assertSame(409, $stale->status());
        self::assertSame('/admin/accounts', json_decode($stale->body(), true, 8, JSON_THROW_ON_ERROR)['reload_url']);
        self::assertSame('Cine', $labels()[$key]);
        self::assertSame($saved, $categories->memberships($this->id));

        $staleProfile = $this->catalogForm($key, 'Teatro', $ids, $ids);
        $revision = $staleProfile['versions'][$this->id];
        self::assertSame(303, $this->post('categories', [
            'id' => $this->id, 'revision' => $revision, 'new_category' => '',
        ])->status());
        self::assertSame(409, $this->post('catalog', $staleProfile)->status());
        self::assertSame('Cine', $labels()[$key]);
        self::assertSame([], $categories->memberships($this->id));
    }

    public function testCategoryMutationsRequireStrictFieldsCsrfRevisionAndOperatorInsideTransaction(): void
    {
        $service = $this->runtime->categories;
        $group = array_key_first($service->directory([])['labels']);
        $form = ['id' => $this->id, 'revision' => '0', 'new_category' => '', 'categories' => [$group]];
        foreach ([
            ['permissions' => ['portal']], ['revision' => '-1'], ['id' => 'invalid'], ['categories' => 'not-a-list'],
            ['categories' => ['a' => $group]], ['categories' => [['bad']]], ['categories' => array_fill(0, 33, $group)],
            ['categories' => ['portal']], ['new_category' => []],
        ] as $invalid) self::assertSame(400, $this->post('categories', array_replace($form, $invalid))->status());
        foreach ([
            ['new_category' => '<script>'], ['new_category' => '   '], ['new_category' => str_repeat('a', 61)],
            ['categories' => [$group, $group]], ['categories' => ['c' . str_repeat('a', 32)]],
        ] as $invalid) self::assertSame(422, $this->post('categories', array_replace($form, $invalid))->status());
        self::assertSame(403, $this->controller->handle('categories', $this->request('POST', '/admin/accounts/users/categories', $form + ['csrf' => 'wrong']))->status());
        $this->access->manage = false;
        self::assertSame(403, $this->post('categories', $form)->status());
        self::assertSame(0, $this->access->mutations);
        $this->access->manage = true;
        $this->access->mutationAllowed = false;
        self::assertSame(403, $this->post('categories', $form)->status());
        self::assertSame(1, $this->access->mutations);
        self::assertSame([], $service->memberships($this->id));
        $this->access->mutationAllowed = true;
        self::assertSame(303, $this->post('categories', $form)->status());
        self::assertSame(409, $this->post('categories', array_replace($form, ['categories' => []]))->status());
        self::assertSame([$group], array_keys($service->memberships($this->id)));
        self::assertSame(400, $this->controller->handle('index', $this->request('GET', '/admin/accounts', query: ['category' => '$.memberships.*']))->status());
    }
    public function testListFiltersPaginationEscapingAndNativeShell(): void
    {
        $response = $this->controller->handle('index', $this->request('GET', '/admin/accounts', query: ['q' => 'member', 'status' => 'pending']));
        self::assertSame(200, $response->status()); self::assertStringContainsString('Member &lt;script&gt;', $response->body()); self::assertStringNotContainsString('Member <script>', $response->body());
        self::assertStringContainsString('1 cuenta encontrada', $response->body()); self::assertStringContainsString('accountsAdmin-tableScroll', $response->body());
        self::assertStringContainsString('webadminShell', $response->body()); self::assertStringContainsString('/assets/modules/accounts/accounts-admin.js', $response->body());
        self::assertStringContainsString('no-store', $response->headers()['Cache-Control']);
        $empty = $this->controller->handle('index', $this->request('GET', '/admin/accounts', query: ['q' => 'missing'])); self::assertStringContainsString('No hay cuentas', $empty->body());
    }
    public function testNativeRoleCreateEditAndDeleteRoundTrip(): void
    {
        $created = $this->post('saveRole', ['code' => 'socio', 'revision' => '0', 'label' => 'Socio', 'permissions' => ['portal', 'documents.read']]);
        self::assertSame(303, $created->status()); self::assertSame('/admin/accounts/roles?role=socio&saved=1', $created->headers()['Location']);
        self::assertSame(['documents.read', 'portal'], $this->roles->role('socio')->permissions());
        $edit = $this->controller->handle('roles', $this->request('GET', '/admin/accounts/roles', query: ['role' => 'socio']));
        self::assertStringContainsString('value="1"', $edit->body()); self::assertStringContainsString('/area-socio/documentos-club/', $edit->body());
        self::assertStringContainsString('name="confirm"', $edit->body());
        self::assertStringContainsString('/area-socio/segunda-zona/', $edit->body());
        self::assertStringContainsString('/eu/bazkide-gunea/beste-gunea/', $edit->body());
        $updated = $this->post('saveRole', ['code' => 'socio', 'revision' => '1', 'label' => 'Socio nuevo', 'permissions' => ['portal']]); self::assertSame(303, $updated->status());
        self::assertSame('Socio nuevo', $this->roles->role('socio')->label()); self::assertSame(2, $this->roles->role('socio')->revision());
        $unconfirmed = $this->post('deleteRole', ['code' => 'socio', 'revision' => '2']); self::assertSame(422, $unconfirmed->status()); self::assertNotNull($this->roles->role('socio'));
        $deleted = $this->post('deleteRole', ['code' => 'socio', 'revision' => '2', 'confirm' => 'delete']); self::assertSame(303, $deleted->status()); self::assertNull($this->roles->role('socio'));
        self::assertSame(3, $this->access->mutations);
    }
    public function testInvitationFormAndResendRequireOperatorAndRemainRevocableWhilePending(): void
    {
        $input = ['email' => 'family@example.invalid', 'locale' => 'eu'];
        $index = fn() => $this->controller->handle('index', $this->request('GET', '/admin/accounts'))->body();
        self::assertStringNotContainsString('/users/invite', $index());
        self::assertSame(404, $this->post('invite', $input)->status());
        $mail = new class($this->pdo) implements MailDelivery {
            public array $messages = [];
            public function __construct(private PDO $pdo) {}
            public function deliver(ResetMessage $message): void
            {
                if ($this->pdo->inTransaction()) throw new \LogicException('Mail inside mutation.');
                $this->messages[] = $message;
            }
        };
        $admission = $this->createMock(AdmissionProvider::class);
        $admission->expects(self::never())->method('admit');
        $service = new AccountsService($this->accounts, new LocalCredentialVerifier(), $admission, $mail, new AccountsPolicy(str_repeat('a', 32)));
        $paths = [];
        foreach (['eu', 'es'] as $lang) foreach (AccountsConfig::PUBLIC_PATH_NAMES as $name) $paths[$lang][$name] = "/$lang/portal/$name/";
        $catalog = new AccountsAccessCatalog($this->runtime->catalog->entries(), ['portal']);
        $this->controller = new AccountsAdminController(new AccountsAdminRuntime(WebAdminConfig::defaults(),
            new AccountsConfig(publicPaths: $paths), $this->roles, $this->access, $catalog, static fn() => $service));
        $form = $index();
        self::assertStringContainsString('action="/admin/accounts/users/invite"', $form);
        self::assertStringContainsString('value="eu">Euskara', $form);
        self::assertStringContainsString('value="es">Castellano', $form);
        self::assertSame(400, $this->post('invite', $input + ['permissions' => ['documents.read']])->status());
        self::assertSame(422, $this->post('invite', ['locale' => 'fr'] + $input)->status());
        $invalid = $this->post('invite', ['email' => '<b>test</b>'] + $input);
        self::assertSame(422, $invalid->status());
        self::assertStringContainsString('&lt;b&gt;test&lt;/b&gt;', $invalid->body());
        self::assertSame(403, $this->controller->handle('invite', $this->request('POST', '/admin/accounts/users/invite', $input + ['csrf' => 'wrong']))->status());
        $this->access->manage = false;
        self::assertSame(403, $this->post('invite', $input)->status());
        $this->access->manage = true;
        $this->access->mutationAllowed = false;
        self::assertSame(403, $this->post('invite', $input)->status());
        self::assertNull($this->accounts->credentialByEmail($input['email']));
        self::assertCount(0, $mail->messages);
        $this->access->mutationAllowed = true;
        $first = $this->post('invite', $input);
        self::assertSame(303, $first->status());
        $id = $this->accounts->credentialByEmail($input['email'])['id'];
        self::assertSame('/admin/accounts/user?id=' . $id . '&invited=1', $first->headers()['Location']);
        $receipt = $this->controller->handle('user', $this->request('GET', '/admin/accounts/user', query: ['id' => $id, 'invited' => '1']));
        self::assertSame(200, $receipt->status());
        self::assertStringContainsString('Invitación enviada', $receipt->body());
        self::assertStringContainsString('/admin/accounts#accounts-invite', $receipt->body());
        self::assertStringContainsString('/admin/accounts#accounts-list', $receipt->body());
        self::assertStringContainsString('Gestionar esta cuenta', $receipt->body());
        self::assertStringNotContainsString('data-accounts-admin-form', $receipt->body());
        self::assertStringNotContainsString('name="admin_alias"', $receipt->body());
        self::assertSame(['portal'], $this->accounts->permissions($id));
        $detail = fn() => $this->controller->handle('user', $this->request('GET', '/admin/accounts/user', query: ['id' => $id]))->body();
        self::assertStringContainsString('Reenviar invitación', $detail());
        $second = $this->post('invite', ['locale' => 'es'] + $input, true);
        self::assertSame(200, $second->status());
        self::assertSame($first->headers()['Location'], json_decode($second->body(), true)['redirect_url']);
        self::assertSame('es', $mail->messages[1]->locale());
        self::assertStringNotContainsString($mail->messages[1]->token(), $second->body());
        self::assertFalse($service->resetTokenIsValid($mail->messages[0]->token()));
        self::assertTrue($service->resetTokenIsValid($mail->messages[1]->token()));
        self::assertSame(303, $this->post('suspend', ['id' => $id, 'version' => '1'])->status());
        self::assertFalse($service->resetTokenIsValid($mail->messages[1]->token()));
        self::assertStringNotContainsString('Reenviar invitación', $detail());
        self::assertSame(409, $this->post('invite', $input, true)->status());
        self::assertSame('suspended', $this->roles->account($id)['status']);
        self::assertCount(2, $mail->messages);
    }
    public function testInvitationModeTracksActivationWithoutExposingAliasesOrReportingLiveSessions(): void
    {
        $input = ['email' => 'guest@example.invalid', 'locale' => 'es', 'admin_alias' => 'Grupo A & B'];
        $index = fn(string $search = '') => $this->controller->handle('index', $this->request('GET', '/admin/accounts', query: ['q' => $search]))->body();
        self::assertStringNotContainsString('Solo por invitación', $index());
        self::assertStringNotContainsString('Último acceso', $index());
        self::assertSame(404, $this->post('alias', ['id' => $this->id, 'version' => '1', 'admin_alias' => 'Alias'])->status());
        $mail = new class implements MailDelivery {
            public array $messages = [];
            public function deliver(ResetMessage $message): void { $this->messages[] = $message; }
        };
        $policy = new AccountsPolicy(str_repeat('a', 32), acceptanceVersion: 'v3', invitationOnly: true);
        $service = new AccountsService($this->accounts, new LocalCredentialVerifier(), $this->createMock(AdmissionProvider::class), $mail, $policy);
        $paths = [];
        foreach (AccountsConfig::PUBLIC_PATH_NAMES as $name) $paths['es'][$name] = "/es/portal/$name/";
        $copy = ['prefix' => 'Acepto las', 'terms_label' => 'condiciones', 'terms_url' => '/uso/', 'between' => 'y he leído la',
            'privacy_label' => 'información de privacidad', 'privacy_url' => '/privacidad/', 'suffix' => '.'];
        $config = new AccountsConfig(publicPaths: $paths, registrationMode: 'invitation', acceptanceVersion: 'v3', acceptance: ['es' => $copy]);
        $catalog = new AccountsAccessCatalog($this->runtime->catalog->entries(), ['portal']);
        $this->controller = new AccountsAdminController(new AccountsAdminRuntime(WebAdminConfig::defaults(),
            $config, $this->roles, $this->access, $catalog, static fn() => $service));
        $form = $index();
        self::assertStringContainsString('Solo por invitación', $form);
        self::assertStringContainsString('name="admin_alias" maxlength="120"', $form);
        self::assertStringContainsString('id="accounts-invite"', $form);
        self::assertStringContainsString('href="/admin/accounts" aria-current="page"', $form);
        self::assertStringNotContainsString('href="/admin/accounts/roles" aria-current="page"', $form);
        $rolesPage = $this->controller->handle('roles', $this->request('GET', '/admin/accounts/roles'))->body();
        self::assertStringContainsString('href="/admin/accounts/roles" aria-current="page"', $rolesPage);
        self::assertStringContainsString('Evita nombres de menores', $form);
        self::assertSame(422, $this->post('invite', ['admin_alias' => '<b>test</b>'] + $input)->status());
        self::assertCount(0, $mail->messages);
        self::assertSame(303, $this->post('invite', $input)->status());
        $id = $this->accounts->credentialByEmail($input['email'])['id'];
        $detail = fn() => $this->controller->handle('user', $this->request('GET', '/admin/accounts/user', query: ['id' => $id]))->body();
        self::assertStringContainsString('Grupo A &amp; B', $index('grupo'));
        self::assertStringContainsString('<details class="accountsAdmin-aliasEdit"', $detail());
        self::assertStringContainsString('Pendiente de aceptación', $detail());
        self::assertStringContainsString('Sin acceso registrado', $detail());
        self::assertStringContainsString('action="/admin/accounts/users/alias"', $detail());
        self::assertSame(1, substr_count($detail(), 'name="admin_alias"'));
        self::assertSame('', $this->accounts->credentialByEmail($input['email'])['display_name']);
        $alias = ['id' => $id, 'version' => '1', 'admin_alias' => 'Grupo C'];
        self::assertSame(400, $this->post('alias', ['id' => $id, 'version' => '1'])->status());
        self::assertSame(400, $this->post('alias', $alias + ['permissions' => ['portal']])->status());
        self::assertSame(422, $this->post('alias', ['admin_alias' => str_repeat('a', 121)] + $alias)->status());
        self::assertSame(403, $this->controller->handle('alias', $this->request('POST', '/admin/accounts/users/alias', $alias + ['csrf' => 'wrong']))->status());
        $this->access->mutationAllowed = false;
        self::assertSame(403, $this->post('alias', $alias, true)->status());
        self::assertSame($input['admin_alias'], $this->roles->account($id)['admin_alias']);
        $this->access->mutationAllowed = true;
        $result = $this->post('alias', $alias, true);
        self::assertSame(200, $result->status());
        self::assertStringContainsString('alias_saved=1', $result->body());
        self::assertSame('Grupo C', $this->roles->account($id)['admin_alias']);
        $token = $mail->messages[0]->token();
        self::assertTrue($service->resetTokenIsValid($token));
        $pre = $service->beginSession('127.0.0.1');
        $service->completePasswordReset($pre->token(), $pre->csrfToken(), $token, 'ValidPassword!42', 'ValidPassword!42', '127.0.0.1', true, 'v3');
        self::assertStringContainsString('Versión v3', $detail());
        self::assertStringContainsString('Sin acceso registrado', $detail());
        self::assertSame(409, $this->post('alias', $alias, true)->status());
        $session = $service->login($pre->token(), $pre->csrfToken(), $input['email'], 'ValidPassword!42', '127.0.0.1');
        $service->logout($session->token(), $session->csrfToken());
        $listed = $index('Grupo C');
        self::assertSame(3, substr_count($listed, 'class="accountsAdmin-complete"'));
        self::assertSame(3, substr_count($listed, '<time datetime='));
        self::assertStringContainsString('Último acceso', $listed);
        self::assertStringNotContainsString('Sin acceso registrado', $listed);
        self::assertStringContainsString('La sesión puede haberse cerrado', $detail());
        self::assertStringNotContainsString($token, $detail());
        self::assertSame(303, $this->post('alias', ['version' => '2', 'admin_alias' => ''] + $alias)->status());
        self::assertSame('', $this->roles->account($id)['admin_alias']);
    }

    public function testAssignRolesShowsEffectiveAndIndividualPermissionsAndRejectsStaleWrite(): void
    {
        $this->role();
        $saved = $this->post('assign', ['id' => $this->id, 'version' => '1', 'roles' => ['socio']]); self::assertSame(303, $saved->status());
        $state = $this->roles->accountRoles($this->id); self::assertSame(['socio'], $state->roles()); self::assertSame(['portal'], $state->effectivePermissions());
        $page = $this->controller->handle('user', $this->request('GET', '/admin/accounts/user', query: ['id' => $this->id]));
        self::assertSame(200, $page->status()); self::assertStringContainsString('Accesos efectivos', $page->body()); self::assertStringContainsString('Accesos individuales', $page->body());
        $stale = $this->post('assign', ['id' => $this->id, 'version' => '1', 'roles' => []], true);
        self::assertSame(409, $stale->status()); $data = json_decode($stale->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($data['ok']); self::assertStringContainsString($this->id, $data['reload_url']); self::assertSame(['socio'], $this->roles->accountRoles($this->id)->roles());
    }
    public function testIndividualPermissionCanBeManagedSeparatelyAndNeverGrantsAdmin(): void
    {
        $this->role(); $this->roles->assignRoles($this->id, ['socio'], 1); $version = $this->roles->accountRoles($this->id)->authVersion();
        $direct = $this->post('direct', ['id' => $this->id, 'version' => (string)$version, 'permissions' => ['documents.read']]); self::assertSame(303, $direct->status());
        $state = $this->roles->accountRoles($this->id); self::assertSame(['socio'], $state->roles()); self::assertSame(['documents.read'], $state->directPermissions()); self::assertSame(['documents.read', 'portal'], $state->effectivePermissions());
        $bad = $this->post('direct', ['id' => $this->id, 'version' => (string)$state->authVersion(), 'permissions' => ['webadmin.access']], true); self::assertSame(422, $bad->status());
        self::assertSame(['documents.read'], $this->roles->accountRoles($this->id)->directPermissions());
    }
    public function testSuspensionRequiresItsOwnOperatorCapabilityAndCanResumePendingAccount(): void
    {
        $this->access->suspend = false;
        $denied = $this->post('suspend', ['id' => $this->id, 'version' => '1']); self::assertSame(403, $denied->status()); self::assertSame('pending', $this->roles->account($this->id)['status']);
        $this->access->suspend = true;
        $saved = $this->post('suspend', ['id' => $this->id, 'version' => '1']); self::assertSame(303, $saved->status()); self::assertSame('suspended', $this->roles->account($this->id)['status']);
        $version = $this->roles->accountRoles($this->id)->authVersion();
        $resumed = $this->post('resume', ['id' => $this->id, 'version' => (string)$version]); self::assertSame(303, $resumed->status()); self::assertSame('pending', $this->roles->account($this->id)['status']);
    }
    private function deletionPayload(): array
    {
        return [
            'id' => $this->id,
            'version' => (string) $this->roles->accountRoles($this->id)->authVersion(),
            'confirm_email' => 'member@example.invalid',
            'confirm' => 'delete',
        ];
    }

    public function testDeleteAccountRequiresSuspensionAndBothOperatorCapabilities(): void
    {
        $detail = fn() => $this->controller->handle('user', $this->request('GET', '/admin/accounts/user', query: ['id' => $this->id]));
        self::assertStringNotContainsString('/users/delete', $detail()->body());
        self::assertSame(409, $this->post('deleteAccount', $this->deletionPayload())->status());
        self::assertSame(303, $this->post('suspend', ['id' => $this->id, 'version' => '1'])->status());
        $form = $this->deletionPayload();
        $html = $detail()->body();
        self::assertStringContainsString('action="/admin/accounts/users/delete"', $html);
        self::assertStringContainsString('Eliminar cuenta definitivamente', $html);
        self::assertMatchesRegularExpression('/<input [^>]*name="confirm_email"[^>]*>/', $html);
        self::assertDoesNotMatchRegularExpression('/<input [^>]*name="confirm_email"[^>]*value="[^"]+"/', $html);
        foreach (['manage', 'suspend'] as $permission) {
            $this->access->{$permission} = false;
            self::assertStringNotContainsString('/users/delete', $detail()->body());
            self::assertSame(403, $this->post('deleteAccount', $form, true)->status());
            $this->access->{$permission} = true;
        }
        self::assertSame(403, $this->controller->handle('deleteAccount', $this->request('POST', '/admin/accounts/users/delete', ['csrf' => str_repeat('f', 43)] + $form))->status());
        $this->access->mutationAllowed = false;
        self::assertSame(403, $this->post('deleteAccount', $form, true)->status());
        self::assertSame('suspended', $this->roles->account($this->id)['status']);
    }

    public function testErasureChecksExplicitConfirmationAndRedirectsWithoutPersonalData(): void
    {
        self::assertSame(303, $this->post('suspend', ['id' => $this->id, 'version' => '1'])->status());
        $form = $this->deletionPayload();
        self::assertSame(422, $this->post('deleteAccount', array_diff_key($form, ['confirm' => '']))->status());
        self::assertSame(422, $this->post('deleteAccount', ['confirm_email' => 'another@example.invalid'] + $form, true)->status());
        self::assertSame(409, $this->post('deleteAccount', ['version' => '1'] + $form)->status());
        self::assertSame('suspended', $this->roles->account($this->id)['status']);
        $result = $this->post('deleteAccount', $form);
        self::assertSame(303, $result->status());
        self::assertSame('/admin/accounts?deleted=1', $result->headers()['Location']);
        self::assertNull($this->roles->account($this->id));
        $index = $this->controller->handle('index', $this->request('GET', '/admin/accounts', query: ['deleted' => '1']));
        self::assertStringContainsString('Cuenta web eliminada.', $index->body());
        self::assertStringNotContainsString($form['confirm_email'], $index->body());
        self::assertSame(404, $this->controller->handle('user', $this->request('GET', '/admin/accounts/user', query: ['id' => $this->id]))->status());
    }

    public function testAsynchronousDeleteUsesTheSameGateAndRedirect(): void
    {
        self::assertSame(303, $this->post('suspend', ['id' => $this->id, 'version' => '1'])->status());
        $result = $this->post('deleteAccount', $this->deletionPayload(), true);
        self::assertSame(200, $result->status());
        self::assertSame(['ok' => true, 'redirect_url' => '/admin/accounts?deleted=1'], json_decode($result->body(), true, flags: JSON_THROW_ON_ERROR));
        self::assertNull($this->roles->account($this->id));
    }

    public function testRoleInUseCannotBeDeletedAndSsrConflictRetainsSubmittedLabelAndRevision(): void
    {
        $this->role(); $this->roles->assignRoles($this->id, ['socio'], 1);
        $delete = $this->post('deleteRole', ['code' => 'socio', 'revision' => '1', 'confirm' => 'delete']); self::assertSame(409, $delete->status()); self::assertNotNull($this->roles->role('socio'));
        $this->roles->updateRole('socio', 1, 'Cambio externo', ['portal']);
        $stale = $this->post('saveRole', ['code' => 'socio', 'revision' => '1', 'label' => 'Mi <b>cambio</b>', 'permissions' => ['portal']]);
        self::assertSame(409, $stale->status()); self::assertStringContainsString('value="Mi &lt;b&gt;cambio&lt;/b&gt;"', $stale->body()); self::assertStringContainsString('name="revision" value="1"', $stale->body());
        self::assertStringContainsString('Cargar la versión guardada', $stale->body()); self::assertSame('Cambio externo', $this->roles->role('socio')->label());
    }
    public function testInvalidCsrfAndInTransactionRevocationNeverChangeRoles(): void
    {
        $bad = $this->controller->handle('saveRole', $this->request('POST', '/admin/accounts/roles/save', ['csrf' => 'wrong', 'code' => 'newrole', 'revision' => '0', 'label' => 'Conservar este nombre', 'permissions' => ['portal']]));
        self::assertSame(403, $bad->status()); self::assertStringContainsString('value="Conservar este nombre"', $bad->body()); self::assertNull($this->roles->role('newrole')); self::assertSame(0, $this->access->mutations);
        $this->access->mutationAllowed = false;
        $revoked = $this->post('saveRole', ['code' => 'newrole', 'revision' => '0', 'label' => 'Conservar', 'permissions' => ['portal']], true);
        self::assertSame(403, $revoked->status()); self::assertNull($this->roles->role('newrole')); self::assertSame(1, $this->access->mutations);
    }
    public function testHeadIsReadOnlyAndReflectsMissingDetailWithoutBody(): void
    {
        $head = $this->controller->handle('user', $this->request('HEAD', '/admin/accounts/user', query: ['id' => $this->id])); self::assertSame(200, $head->status()); self::assertSame('', $head->body());
        $missing = $this->controller->handle('user', $this->request('HEAD', '/admin/accounts/user', query: ['id' => '33333333-3333-4333-8333-333333333333'])); self::assertSame(404, $missing->status()); self::assertSame('', $missing->body()); self::assertSame(0, $this->access->mutations);
    }
    public function testPortalAndPhpSessionsCannotEnterTheAdminSurface(): void
    {
        $request = $this->request('GET', '/admin/accounts', cookies: ['LS_ACCOUNTS_SID' => str_repeat('c', 43), 'PHPSESSID' => 'legacy']);
        $response = $this->controller->handle('index', $request); self::assertSame(303, $response->status()); self::assertSame('/admin/login', $response->headers()['Location']); self::assertStringNotContainsString('member@example.invalid', $response->body());
        $this->access->manage = false;
        $denied = $this->controller->handle('index', $this->request('GET', '/admin/accounts')); self::assertSame(403, $denied->status());
    }
    public function testCatalogRejectsPublicUrlsAdminCapabilitiesAndOutputWithoutExposingIt(): void
    {
        foreach ([['webadmin.access' => ['label' => 'Bad']], ['portal' => ['label' => 'Bad', 'paths' => ['es' => 'https://external.example/']]] ] as $data) {
            try { new AccountsAccessCatalog($data); self::fail('Unsafe catalog accepted.'); } catch (\InvalidArgumentException) { self::assertTrue(true); }
        }
    }
    public function testEveryAccountsAdminHtmlResponseKeepsNativeHeadersAndAllowsOnlySameOriginFetch(): void
    {
        $this->role();
        $responses = [
            $this->controller->handle('index', $this->request('GET', '/admin/accounts')),
            $this->controller->handle('user', $this->request('GET', '/admin/accounts/user', query: ['id' => $this->id])),
            $this->controller->handle('roles', $this->request('GET', '/admin/accounts/roles')),
            $this->controller->handle('roles', $this->request('GET', '/admin/accounts/roles', query: ['role' => 'missing'])),
            $this->controller->handle('user', $this->request('HEAD', '/admin/accounts/user', query: ['id' => $this->id])),
            $this->controller->handle('user', $this->request('HEAD', '/admin/accounts/user', query: ['id' => '33333333-3333-4333-8333-333333333333'])),
            $this->controller->handle('saveRole', $this->request('POST', '/admin/accounts/roles/save', ['csrf' => 'wrong', 'code' => 'newrole', 'revision' => '0', 'label' => 'Draft', 'permissions' => ['portal']])),
            $this->post('saveRole', ['code' => 'socio', 'revision' => '0', 'label' => 'Duplicate', 'permissions' => ['portal']]),
            $this->post('saveRole', ['code' => 'newrole', 'revision' => '0', 'label' => '', 'permissions' => ['portal']]),
        ];
        $this->pdo->exec('DROP TABLE ls_accounts_account_roles');
        $responses[] = $this->controller->handle('index', $this->request('GET', '/admin/accounts'));
        $responses[] = $this->controller->handle('user', $this->request('HEAD', '/admin/accounts/user', query: ['id' => $this->id]));
        self::assertSame([200, 200, 200, 404, 200, 404, 403, 409, 422, 503, 503], array_map(static fn(Response $response): int => $response->status(), $responses));
        foreach ($responses as $response) {
            $headers = $response->headers();
            self::assertStringContainsString('text/html', $headers['Content-Type']);
            self::assertSame("default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'", $headers['Content-Security-Policy']);
            self::assertSame('same-origin', $headers['Referrer-Policy']);
            self::assertStringContainsString('no-store', $headers['Cache-Control']);
            self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        }
        self::assertSame('', $responses[4]->body()); self::assertSame('', $responses[5]->body()); self::assertSame('', $responses[10]->body());
        // The native global response factory remains closed to fetch by default.
        $native = (new \App\Core\WebAdmin\Http\WebAdminHttpResponseFactory(WebAdminConfig::defaults()))->html(200, '');
        self::assertStringNotContainsString('connect-src', $native->headers()['Content-Security-Policy']);
        self::assertSame('no-referrer', $native->headers()['Referrer-Policy']);
    }
    public function testSameOriginHtmlFormsStillRejectAnExplicitNullOrigin(): void
    {
        $policy = new AccountsAdminRequestPolicy();
        $form = ['csrf' => $this->access->csrf, 'code' => 'draft', 'revision' => '0', 'label' => 'Draft', 'permissions' => ['portal']];
        $headers = ['referer' => 'https://portal.example.invalid/admin/accounts/roles', 'sec-fetch-site' => 'same-origin'];
        $nullOrigin = $this->request('POST', '/admin/accounts/roles/save', $form, headers: ['origin' => 'null'] + $headers);
        // The native route provider applies this origin gate before creating its runtime.
        self::assertTrue($policy->accepts('saveRole', $nullOrigin));
        self::assertFalse($policy->sameOrigin($nullOrigin, 'https://portal.example.invalid', 'portal.example.invalid'));
        $sameOrigin = $this->request('POST', '/admin/accounts/roles/save', $form, headers: ['origin' => 'https://portal.example.invalid'] + $headers);
        self::assertTrue($policy->accepts('saveRole', $sameOrigin));
        self::assertTrue($policy->sameOrigin($sameOrigin, 'https://portal.example.invalid', 'portal.example.invalid'));
        self::assertSame(0, $this->access->mutations);
        self::assertNull($this->roles->role('draft'));
    }
    public function testRoleCodePatternCompilesWithTheBrowserUnicodeSetsFlagAndAcceptsNativeCodes(): void
    {
        $response = $this->controller->handle('roles', $this->request('GET', '/admin/accounts/roles'));
        $document = new \DOMDocument(); $document->loadHTML($response->body(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $inputs = (new \DOMXPath($document))->query('//input[@name="code"]'); self::assertCount(1, $inputs);
        $pattern = $inputs[0]->getAttribute('pattern'); self::assertSame('[a-z][a-z0-9._\\-]{0,63}', $pattern);
        if (!class_exists(\Symfony\Component\Process\Process::class)) self::markTestSkipped('Node process support is not available.');
        $version = new \Symfony\Component\Process\Process(['node', '--version']);
        try { $version->run(); } catch (\Throwable) { self::markTestSkipped('Node is not available to validate the browser v flag.'); }
        if (!$version->isSuccessful()) self::markTestSkipped('Node is not available to validate the browser v flag.');
        $script = 'const pattern=JSON.parse(process.argv[1]);const re=new RegExp("^(?:"+pattern+")$","v");const values=["socio","qa-documents","member.basic","customer_2026","a".repeat(64),"a".repeat(65),"Socio","role/name","role name","1role",""];process.stdout.write(JSON.stringify(values.map(value=>re.test(value))));';
        $process = new \Symfony\Component\Process\Process(['node', '-e', $script, json_encode($pattern, JSON_THROW_ON_ERROR)]); $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame([true, true, true, true, true, false, false, false, false, false, false], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
