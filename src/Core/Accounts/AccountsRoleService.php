<?php
declare(strict_types=1);
namespace App\Core\Accounts;
use App\Core\Accounts\Domain\{AccountRole,AccountRoleState,AccountsPage,InvalidRole,RoleConflict};
use App\Core\Accounts\Domain\AdminAlias;
use App\Core\Accounts\Persistence\AccountsRoleRepository;
use App\Core\Accounts\Support\{Clock,SystemClock};

final class AccountsRoleService
{
    private array $known;private Clock $clock;
    public function __construct(private readonly AccountsRoleRepository $repository,array $knownPermissions,?Clock $clock=null)
    {
        $this->known=$this->codes($knownPermissions);$this->clock=$clock??new SystemClock();
    }
    private function codes(array $codes):array
    {
        if(count($codes)>256){throw new InvalidRole();}
        foreach($codes as$code){if(!is_string($code)||preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/',$code)!==1||str_starts_with($code,'webadmin.')){throw new InvalidRole();}}
        $codes=array_values(array_unique($codes));sort($codes);return $codes;
    }
    private function permissions(array $permissions):array
    {
        $permissions=$this->codes($permissions);if(array_diff($permissions,$this->known)!==[]){throw new InvalidRole();}return $permissions;
    }
    private function label(string $label):void
    {
        if(preg_match('/\A.{1,120}\z/us',$label)!==1||preg_match('/[^\s\p{Z}]/u',$label)!==1||preg_match('/[\x00-\x1F\x7F]/',$label)===1){throw new InvalidRole();}
    }
    private function code(string $code):void{$this->codes([$code]);}
    private function version(int $version):void{if($version<1){throw new InvalidRole();}}
    public function knownPermissions():array{return $this->known;}
    public function listAccounts(string $search='',string $status='',int $page=1,int $perPage=30,string $category=''):AccountsPage
    {
        if(strlen($search)>240||preg_match('//u',$search)!==1||!in_array($status,['','pending','active','suspended'],true)||$page<1||$page>1000000||$perPage<1||$perPage>100){throw new InvalidRole();}
        return $this->repository->listAccounts(trim($search),$status,$page,$perPage,$category);
    }
    public function account(string $id):?array{return $this->repository->account($id);}
    public function setAdminAlias(string $id, string $alias, int $expectedAuthVersion, ?callable $guard = null): void
    {
        $this->version($expectedAuthVersion);
        $this->repository->setAdminAlias($id, AdminAlias::normalize($alias), $expectedAuthVersion, $guard);
    }
    public function accountRoles(string $id):AccountRoleState{return $this->repository->accountRoles($id);}
    public function roles():array{return $this->repository->roles();}
    public function role(string $code):?AccountRole{$this->code($code);return $this->repository->role($code);}
    public function createRole(string $code,string $label,array $permissions,?callable $guard=null):AccountRole
    {
        $this->code($code);$this->label($label);return $this->repository->createRole($code,$label,$this->permissions($permissions),$this->clock->now()->getTimestamp(),$guard);
    }
    public function updateRole(string $code,int $expectedRevision,string $label,array $permissions,?callable $guard=null):AccountRole
    {
        $this->code($code);$this->label($label);$this->version($expectedRevision);return $this->repository->updateRole($code,$expectedRevision,$label,$this->permissions($permissions),$this->clock->now()->getTimestamp(),$guard);
    }
    public function deleteRole(string $code,int $expectedRevision,?callable $guard=null):void{$this->code($code);$this->version($expectedRevision);$this->repository->deleteRole($code,$expectedRevision,$guard);}
    public function assignRoles(string $id,array $roles,int $expectedAuthVersion,?callable $guard=null):AccountRoleState
    {
        $this->version($expectedAuthVersion);return $this->repository->setAccess($id,$this->codes($roles),null,$expectedAuthVersion,$this->clock->now()->getTimestamp(),$guard);
    }
    public function setDirectPermissions(string $id,array $permissions,int $expectedAuthVersion,?callable $guard=null):AccountRoleState
    {
        $this->version($expectedAuthVersion);return $this->repository->setAccess($id,null,$this->permissions($permissions),$expectedAuthVersion,$this->clock->now()->getTimestamp(),$guard);
    }
    public function suspendAccount(string $id,int $expectedAuthVersion,?callable $guard=null):AccountRoleState{$this->version($expectedAuthVersion);return $this->repository->changeState($id,$expectedAuthVersion,true,$this->clock->now()->getTimestamp(),$guard);}
    public function resumeAccount(string $id,int $expectedAuthVersion,?callable $guard=null):AccountRoleState{$this->version($expectedAuthVersion);return $this->repository->changeState($id,$expectedAuthVersion,false,$this->clock->now()->getTimestamp(),$guard);}
    public function deleteAccount(string $id, int $version, string $email, callable $guard): void
    {
        $this->version($version);
        $canonical = AccountsService::canonicalEmail($email);
        if ($canonical === null) {
            throw new RoleConflict();
        }
        $this->repository->deleteAccount($id, $version, $canonical, $guard);
    }
}
