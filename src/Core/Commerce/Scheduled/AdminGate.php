<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Commerce\CommerceCapabilities as Cap;
use App\Core\WebAdmin\Authentication\{WebAdminAuthenticationService,WebAdminAuthenticationRepository};
use App\Core\WebAdmin\Authorization\{WebAdminAuthorizationService,WebAdminMutationActorGate};
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\{RandomUuidV4Generator,SystemClock};
use App\Core\WebAdmin\UserManagement\UserManagementRepository;
use App\Core\WebAdmin\Authorization\ProtectedAdminRole;
use DomainException;
use PDO;

final class AdminGate
{
    public readonly int $id;
    private readonly string $csrf;
    public readonly bool $settings;
    public readonly bool $canPublish;
    private readonly WebAdminMutationActorGate $gate;
    private readonly ?UserManagementRepository $restricted;
    private readonly string $sid;
    private array $required=[Cap::PRODUCTS_EDIT,Cap::INQUIRIES_MANAGE];

    public function __construct(private readonly PDO $db,string $root,#[\SensitiveParameter] array $env,string $action) {
        $conf=(new WebAdminConfigLoader())->load($root,$env);
        $sid=$_COOKIE[$conf->cookieName()]??null;
        if (!is_string($sid)||$sid==='') throw new DomainException('admin');
        $this->sid=$sid;
        $tables=WebAdminTableNames::fromPdo($db,$conf->tablePrefix());
        $key=SecurityKey::fromBase64Url($env['LIQUIDSTACK_WEBADMIN_SECURITY_KEY']??'');
        $auth=new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($db,$tables),$conf,$key,new SystemClock(),new RandomUuidV4Generator());
        $permissions=new WebAdminAuthorizationService($db,$tables);
        $actor=$auth->resolveAuthenticatedSession($this->sid);
        if (!$actor || !$permissions->mayAccessWebAdmin($this->sid) || !($token=$auth->authenticatedCsrfToken($this->sid))) throw new DomainException('admin');
        $this->id=$actor->userId();
        $config=require $root.'/App/config/scheduled.php';
        $this->restricted=match ($config['admin_access']??'system_superadmin') {
            'system_superadmin'=>new UserManagementRepository($db,$tables),
            'capabilities'=>null,
            default=>throw new DomainException('admin'),
        };
        $this->checkRole();
        $this->csrf=$token->csrfToken();
        $this->settings=$permissions->hasCapability($this->sid,Cap::SETTINGS_MANAGE);
        $this->canPublish=$permissions->hasCapability($this->sid,Cap::PRODUCTS_PUBLISH);
        if (in_array($action,['save','delete-draft','options.save','options.delete','merge','withdraw'],true)) $this->required[]=Cap::PRODUCTS_PUBLISH;
        if (str_starts_with($action,'connect-')||in_array($action,['refund','cancel-enrolment','practice-access','stripe-test-access'],true)) $this->required[]=Cap::SETTINGS_MANAGE;
        foreach ($this->required as $cap) if (!$permissions->hasCapability($this->sid,$cap)) throw new DomainException('admin');
        $this->gate=new WebAdminMutationActorGate($db,$tables,$conf,$key);
    }
    public function requestToken(string $path,#[\SensitiveParameter] string $visitor): string {
        return hash_hmac('sha256',"staff\0".$path."\0".$this->csrf,$visitor);
    }

    private function checkRole(): void
    {
        if ($this->restricted !== null && !ProtectedAdminRole::isSystemSuperadmin($this->restricted, $this->id)) {
            throw new DomainException('admin');
        }
    }

    public function verify(): void {
        // Core takes row locks. A shell request needs its own short transaction,
        // while a mutation must keep the original locks until the caller commits.
        $owns = !$this->db->inTransaction();
        if ($owns) $this->db->beginTransaction();
        try {
            if ($this->gate->authorizeAll($this->sid,$this->csrf,$this->required)?->userId()!==$this->id) {
                throw new DomainException('admin');
            }
            $this->checkRole();
            if ($owns) $this->db->commit();
        } catch (\Throwable $e) {
            if ($owns && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function __debugInfo(): array {return ['id'=>$this->id,'settings'=>$this->settings,'canPublish'=>$this->canPublish];}
}
