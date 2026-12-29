<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\AccountsRoleService;
use App\Core\Accounts\Http\Admin\{AccountsAdminAccess,AccountsAdminActor,AccountsAdminDenied,WebAdminAccountsAccess};
use App\Core\Accounts\Persistence\AccountsRoleRepository;
use App\Core\Http\{Request,Response};
use App\Core\Modules\Accounts\{AccountsAdminNavigationProvider,AccountsMigrationProvider};
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminDelegatedAdminMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\WebAdmin\Authentication\{WebAdminAuthenticationRepository,WebAdminAuthenticationService};
use App\Core\WebAdmin\Authorization\{WebAdminAuthorizationService,WebAdminMutationActorGate};
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Security\{PasswordHasher,SecurityKey};
use App\Core\WebAdmin\Support\{ClockInterface,RandomUuidV4Generator};
use PDO;
use PHPUnit\Framework\TestCase;
final class AccountsAdminNativeGateTest extends TestCase
{
    private PDO $pdo; private WebAdminAccountsAccess $access; private AccountsRoleService $roles; private string $sid; private string $csrf;
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $this->pdo->exec('PRAGMA foreign_keys=ON');
        foreach (WebAdminMigrationProvider::migrations() as $migration) {
            if ($migration->id() !== '0001_webadmin_identity_and_access') continue;
            foreach ($migration->statementsFor('sqlite', MigrationScope::forTablePrefix('webadmin', 'ls_webadmin_')) as $sql) $this->pdo->exec($sql);
        }
        foreach (AccountsMigrationProvider::migrations() as $migration) foreach ($migration->statementsFor('sqlite', MigrationScope::forTablePrefix('accounts', 'ls_accounts_')) as $sql) $this->pdo->exec($sql);
        $key = SecurityKey::fromRawBytes(str_repeat('K', 32)); $this->sid = rtrim(strtr(base64_encode(str_repeat('A', 32)), '+/', '-_'), '='); $this->csrf = $key->deriveToken('csrf.session', $this->sid);
        $this->pdo->exec("INSERT INTO ls_webadmin_users (public_id,email_canonical,display_name,status,auth_version,activated_at) VALUES ('10000000-0000-4000-8000-000000000001','operator@example.invalid','Operator','active',1,'2030-01-01 00:00:00.000000')");
        $user = (int)$this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO ls_webadmin_credentials (user_id,password_hash,password_set_at) VALUES (?,?,'2030-01-01 00:00:00.000000')")->execute([$user, PasswordHasher::productive()->verificationDummyHash()]);
        $this->pdo->prepare("INSERT INTO ls_webadmin_sessions (public_id,user_id,session_type,token_hash,csrf_token_hash,auth_version,created_at,last_seen_at,idle_expires_at,absolute_expires_at) VALUES ('20000000-0000-4000-8000-000000000002',?,'authenticated',?,?,1,'2030-01-01 00:00:00.000000','2030-01-01 00:05:00.000000','2030-01-01 00:20:00.000000','2030-01-01 01:00:00.000000')")->execute([$user, hash('sha256', $this->sid), hash('sha256', $this->csrf)]);
        foreach (['webadmin.access', AccountsAdminAccess::MANAGE, AccountsAdminAccess::SUSPEND] as $capability) $this->pdo->prepare('INSERT INTO ls_webadmin_user_capabilities (user_id,capability_id) SELECT ?,id FROM ls_webadmin_capabilities WHERE code=?')->execute([$user, $capability]);
        $clock = new class implements ClockInterface { public function now(): \DateTimeImmutable { return new \DateTimeImmutable('2030-01-01 00:10:00 UTC'); } };
        $config = WebAdminConfig::defaults(); $tables = WebAdminTableNames::fromPdo($this->pdo, $config->tablePrefix());
        $authentication = new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($this->pdo, $tables), $config, $key, $clock, new RandomUuidV4Generator());
        $authorization = new WebAdminAuthorizationService($this->pdo, $tables, $clock);
        $this->access = new WebAdminAccountsAccess($config, $authentication, $authorization, new WebAdminMutationActorGate($this->pdo, $tables, $config, $key, $clock), new WebAdminNavigationCatalog([(new AccountsAdminNavigationProvider())->webAdminNavigationItem()]));
        $this->roles = new AccountsRoleService(new AccountsRoleRepository($this->pdo), ['portal']);
    }
    private function request(string $method, array $cookies): Request { return Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/admin/accounts', 'HTTPS' => 'on', 'HTTP_HOST' => 'portal.example.invalid'], cookies: $cookies); }
    public function testNativeOperatorCanMutateAccountsInsideTheSameTransactionAndPortalSidCannot(): void
    {
        $actor = $this->access->resolve($this->request('GET', ['LS_WEBADMIN_SID' => $this->sid])); self::assertInstanceOf(AccountsAdminActor::class, $actor); self::assertSame($this->csrf, $actor->csrfToken());
        $role = $this->roles->createRole('socio', 'Socio', ['portal'], fn() => $this->access->authorizeMutation($actor, [AccountsAdminAccess::MANAGE])); self::assertSame('socio', $role->code());
        $denied = $this->access->resolve($this->request('GET', ['LS_ACCOUNTS_SID' => $this->sid, 'PHPSESSID' => 'legacy'])); self::assertInstanceOf(Response::class, $denied); self::assertSame(303, $denied->status());
        $forged = $this->access->resolve($this->request('GET', ['LS_WEBADMIN_SID' => str_repeat('z', 43)])); self::assertSame(303, $forged->status());
    }
    public function testDelegatedWebAdminInvitationDoesNotGrantAccountsManagement(): void
    {
        $scope = MigrationScope::forTablePrefix('webadmin', 'ls_webadmin_');
        foreach (WebAdminDelegatedAdminMigrationProvider::migrations() as $migration) {
            foreach ($migration->statementsFor('sqlite', $scope) as $sql) {
                $this->pdo->exec($sql);
            }
        }
        $this->pdo->exec('DELETE FROM ls_webadmin_user_capabilities');
        self::assertSame(1, $this->pdo->exec(
            'INSERT INTO ls_webadmin_user_roles (user_id, role_id, source) '
            . "SELECT u.id, r.id, 'manual' FROM ls_webadmin_users u CROSS JOIN ls_webadmin_roles r "
            . "WHERE r.code = 'delegated_admin'"
        ));
        $denied = $this->access->resolve($this->request('GET', ['LS_WEBADMIN_SID' => $this->sid]));
        self::assertInstanceOf(Response::class, $denied);
        self::assertSame(403, $denied->status());
        $actor = new AccountsAdminActor($this->sid, $this->csrf);
        self::assertTrue($this->access->can($actor, 'webadmin.users.invite'));
        self::assertFalse($this->access->can($actor, AccountsAdminAccess::MANAGE));
        self::assertFalse($this->access->can($actor, AccountsAdminAccess::SUSPEND));
    }
    public function testRevokedCapabilityIsRecheckedInsideMutationAndRollsBack(): void
    {
        $actor = $this->access->resolve($this->request('GET', ['LS_WEBADMIN_SID' => $this->sid])); self::assertInstanceOf(AccountsAdminActor::class, $actor);
        $this->pdo->exec("DELETE FROM ls_webadmin_user_capabilities WHERE capability_id=(SELECT id FROM ls_webadmin_capabilities WHERE code='webadmin.users.capabilities.manage')");
        try { $this->roles->createRole('socio', 'Socio', ['portal'], fn() => $this->access->authorizeMutation($actor, [AccountsAdminAccess::MANAGE])); self::fail('Revoked operator changed Accounts.'); } catch (AccountsAdminDenied) {}
        self::assertNull($this->roles->role('socio')); self::assertFalse($this->pdo->inTransaction());
        $denied = $this->access->resolve($this->request('GET', ['LS_WEBADMIN_SID' => $this->sid])); self::assertSame(403, $denied->status());
    }
    public function testHeadGateAndForbiddenGateAreReadOnlyWithoutCsrfCreationOrSessionTouch(): void
    {
        $before = $this->pdo->query('SELECT last_seen_at,idle_expires_at FROM ls_webadmin_sessions')->fetch(PDO::FETCH_ASSOC);
        $actor = $this->access->resolve($this->request('HEAD', ['LS_WEBADMIN_SID' => $this->sid])); self::assertInstanceOf(AccountsAdminActor::class, $actor); self::assertSame('', $actor->csrfToken());
        self::assertSame($before, $this->pdo->query('SELECT last_seen_at,idle_expires_at FROM ls_webadmin_sessions')->fetch(PDO::FETCH_ASSOC));
    }
}
