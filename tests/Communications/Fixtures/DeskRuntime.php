<?php

declare(strict_types=1);

namespace Tests\Communications\Fixtures;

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
use App\Core\Communications\{Communications,CommunicationsController,MailActivity,CampaignDraft};
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Mail\WebAdminMailConfiguration as Mail;

final class DeskRuntime implements AccountsAdminAccess
{
    public readonly AccountsAdminRuntime $runtime;
    public readonly ModuleRuntimeContext $context;
    public readonly Communications $service;
    public readonly PDO $pdo;
    public string $operator = 'operator';
    public bool $enabled = true;
    public const MEMBER = '11111111-1111-4111-8111-111111111111';
    public const OTHER = '22222222-2222-4222-8222-222222222222';
    public const TOKEN = 'test-token';

    public function __construct(string $root)
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        foreach (AccountsMigrationProvider::migrations() as $migration) {
            foreach ($migration->statementsFor('sqlite', MigrationScope::forTablePrefix('accounts','ls_accounts_')) as $sql) $this->pdo->exec($sql);
        }
        $accounts = new AccountsRepository($this->pdo);
        $catalog = new AccountsAccessCatalog(['communications.read'=>['label'=>'Comunicaciones']]);
        $roles = new AccountsRoleService(new AccountsRoleRepository($this->pdo),$catalog->codes());
        $categories = new AccountsCategories(new AccountsProfileRepository($this->pdo),['Grupo A','Grupo B']);
        $keys = array_keys($categories->directory([])['labels']);
        foreach ([self::MEMBER,self::OTHER] as $i=>$id) {
            $accounts->provision($id,'member'.$i.'@example.test','Cuenta '.($i+1),'not-a-password-hash',$catalog->codes(),time());
            $categories->replace($id,[$keys[$i]],'',0,static fn()=>null,$i===0?'eu':'es');
        }
        $this->pdo->exec("CREATE TABLE wa_users (id INTEGER, public_id TEXT, status TEXT, email_canonical TEXT);
            CREATE TABLE wa_action_tokens (id INTEGER, user_id INTEGER, created_at TEXT, delivered_at TEXT, purpose TEXT);
            CREATE TABLE wa_outbox (id INTEGER, user_id INTEGER, created_at TEXT, action_token_id INTEGER, kind TEXT, status TEXT);
            INSERT INTO wa_outbox VALUES (1,1,'2026-01-02 01:35:10',1,'invite','sent');
            CREATE TABLE wa_user_roles(user_id INTEGER, role_id INTEGER);
            CREATE TABLE wa_roles(id INTEGER, code TEXT, is_protected INTEGER);
            INSERT INTO wa_users VALUES(1,'operator','active','operator@example.test');
            INSERT INTO wa_user_roles VALUES(1,1);
            INSERT INTO wa_roles VALUES(1,'site_admin',1);");
        $activity = new MailActivity($this->pdo,WebAdminTableNames::fromPdo($this->pdo,'wa_'));
        $this->runtime = new AccountsAdminRuntime(WebAdminConfig::defaults(),new AccountsConfig(),$roles,$this,$catalog,
            categories:$categories,activity:$activity);
        $project = $root.'/project';
        if (!is_dir($project.'/App/config')) mkdir($project.'/App/config',0700,true);
        if (!is_dir($root.'/private')) mkdir($root.'/private',0700,true);
        file_put_contents($project.'/App/config/communications.php', "<?php return ['permission'=>'communications.read','manage_sender'=>true,'default_language'=>'eu'];");
        file_put_contents($project.'/App/config/webadmin-brand.php', "<?php return ['panel_languages'=>['es','eu']];");
        $this->context = new ModuleRuntimeContext($project,[
            'LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'=>$root.'/private/media',
            'LIQUIDSTACK_WEBADMIN_SECURITY_KEY'=>rtrim(strtr(base64_encode(hash('sha256',$root,true)),'+/','-_'),'='),
            'RAIZ'=>'http://127.0.0.1:1329', 'DEV_MODE'=>'true',
            Mail::TRANSPORT_ENV=>Mail::TRANSPORT_LOCAL_CAPTURE_SMTP,
            Mail::SMTP_HOST_ENV=>'127.0.0.1', Mail::SMTP_PORT_ENV=>'1027',
            Mail::FROM_ADDRESS_ENV=>'panel@example.test', Mail::FROM_NAME_ENV=>'Panel'
        ]);
        $this->service = new Communications($this->context);
    }

    public function resolve(Request $request): AccountsAdminActor|Response
    {
        return new AccountsAdminActor(str_repeat('a',43),self::TOKEN,$this->operator);
    }

    public function can(AccountsAdminActor $actor,string $capability): bool { return $this->enabled; }

    public function authorizeMutation(AccountsAdminActor $actor,array $capabilities): void
    {
        if (!$this->enabled || !$this->pdo->inTransaction()) throw new AccountsAdminDenied();
    }

    public function shell(AccountsAdminActor $actor,string $activePath): WebAdminShellContext
    {
        return new WebAdminShellContext('/admin',$actor->csrfToken(),$activePath);
    }

    public function handle(Request $request): Response
    {
        if (!(new AccountsAdminRequestPolicy())->accepts('communications',$request)) return new Response(400,'Invalid input');
        $middleware = WebAdminUi::forProject($this->context->projectRoot(),'/admin',$this->context->environment());
        return $middleware($request,(new CommunicationsController($this->runtime,$this->context))->handle(...));
    }
}
