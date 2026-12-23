<?php
declare(strict_types=1);
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminFormsMigrationProvider;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Forms\FormsService;
use App\Core\WebAdmin\Forms\PdoFormsRepository;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\ClockInterface;

final class FormsFixture
{
    public PDO $pdo;
    public PdoFormsRepository $repository;
    public FormsService $service;
    public string $sid;
    public string $csrf;
    public SecurityKey $securityKey;
    public ClockInterface $clock;
    public function __construct()
    {
        $this->pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$this->pdo->exec('PRAGMA foreign_keys=ON');
        $scope=MigrationScope::forTablePrefix('webadmin','wa_');
        foreach([WebAdminMigrationProvider::migrations(),WebAdminCalendarMigrationProvider::migrations(),WebAdminFormsMigrationProvider::migrations()]as$group)foreach($group as$migration)foreach($migration->statementsFor('sqlite',$scope)as$sql)$this->pdo->exec($sql);
        $this->securityKey=SecurityKey::fromRawBytes(str_repeat('K',32));$this->sid=rtrim(strtr(base64_encode(str_repeat('A',32)),'+/','-_'),'=');$this->csrf=$this->securityKey->deriveToken('csrf.session',$this->sid);
        $this->pdo->exec("INSERT INTO wa_users(public_id,email_canonical,status,auth_version,activated_at) VALUES('10000000-0000-4000-8000-000000000001','forms@example.test','active',1,'2030-01-01 00:00:00.000000')");
        $this->pdo->prepare("INSERT INTO wa_credentials(user_id,password_hash,password_set_at) VALUES(1,?,'2030-01-01 00:00:00.000000')")->execute([PasswordHasher::productive()->verificationDummyHash()]);
        $this->pdo->exec("INSERT INTO wa_user_roles(user_id,role_id,source) SELECT 1,id,'manual' FROM wa_roles WHERE code='site_admin'");
        $this->pdo->prepare("INSERT INTO wa_sessions(public_id,user_id,session_type,token_hash,csrf_token_hash,auth_version,created_at,last_seen_at,idle_expires_at,absolute_expires_at) VALUES('20000000-0000-4000-8000-000000000002',1,'authenticated',?,?,1,'2030-01-01 00:00:00.000000','2030-01-01 00:05:00.000000','2030-01-01 00:20:00.000000','2030-01-01 01:00:00.000000')")->execute([hash('sha256',$this->sid),hash('sha256',$this->csrf)]);
        $this->clock=new class implements ClockInterface {public function now():DateTimeImmutable{return new DateTimeImmutable('2030-01-01T00:10:00Z');}};
        $tables=WebAdminTableNames::fromPdo($this->pdo,'wa_');$this->repository=new PdoFormsRepository($this->pdo,$tables);
        $this->service=new FormsService($this->repository,new WebAdminMutationActorGate($this->pdo,$tables,WebAdminConfig::defaults(),$this->securityKey,$this->clock),['contact'],['es','eu'],$this->clock);
    }
}
