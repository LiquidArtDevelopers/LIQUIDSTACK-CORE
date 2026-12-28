<?php
declare(strict_types=1);
namespace App\Core\Accounts\Persistence;
use App\Core\Accounts\AccountsCategories;
use App\Core\Accounts\RoleSchemaInspector;
use App\Core\Accounts\Domain\{AccountRole,AccountRoleState,AccountsPage,AccountsStorageException,RoleConflict,RolesUnavailable};
use App\Core\Accounts\Support\AccountsTransaction;
use PDO;
use PDOException;

final class AccountsRoleRepository
{
    private AccountsTableNames $tables;
    private AccountsActivation $activation;
    private AccountsTransaction $transactions;
    public function __construct(private readonly PDO $pdo,string $prefix='ls_accounts_')
    {
        new AccountsRepository($pdo,$prefix);
        if(!(new RoleSchemaInspector())->isReady($pdo,$prefix)){throw new RolesUnavailable();}
        $this->tables=new AccountsTableNames($pdo,$prefix);$this->transactions=new AccountsTransaction($pdo,$prefix);
        $this->activation = new AccountsActivation($pdo, $this->tables);
    }
    /** The roles gate already verified profiles on this exact connection and prefix. */
    public function checkedSchemaFor(PDO $pdo, string $prefix): bool
    {
        return $this->pdo === $pdo && $this->tables->prefix() === $prefix;
    }
    public function requireActivationSchema(): void
    {
        $this->activation->requireSchema();
    }
    private function t(string $name):string{return $this->tables->table($name);}
    private function lock():string{return $this->tables->driver()==='mysql'?' FOR UPDATE':'';}
    private function q(string $sql,array $values=[]):\PDOStatement{$stmt=$this->pdo->prepare($sql);$stmt->execute($values);return $stmt;}
    private function read(callable $query):mixed{try{return $query();}catch(PDOException){throw new AccountsStorageException();}}
    private function codes(string $id):array{return $this->q('SELECT role_code FROM '.$this->t('account_roles').' WHERE account_id=? ORDER BY role_code',[$id])->fetchAll(PDO::FETCH_COLUMN);}
    private function direct(string $id):array{return $this->q('SELECT permission FROM '.$this->t('permissions').' WHERE account_id=? ORDER BY permission',[$id])->fetchAll(PDO::FETCH_COLUMN);}
    private function effective(string $id):array
    {
        return $this->q('SELECT permission FROM '.$this->t('permissions').' WHERE account_id=? UNION SELECT p.permission FROM '.$this->t('role_permissions').' p JOIN '.$this->t('account_roles').' a ON a.role_code=p.role_code WHERE a.account_id=? ORDER BY permission',[$id,$id])->fetchAll(PDO::FETCH_COLUMN);
    }
    private function state(string $id):AccountRoleState
    {
        $row=$this->q('SELECT auth_version FROM '.$this->t('accounts').' WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);if(!$row){throw new RoleConflict();}
        return new AccountRoleState($id,(int)$row['auth_version'],$this->codes($id),$this->direct($id),$this->effective($id));
    }
    public function accountRoles(string $id):AccountRoleState{return $this->read(fn()=>$this->state($id));}
    /** Project only management fields. Credentials and action tokens never enter the result. */
    private function accountProjection(bool $withActivation): array
    {
        $fields = 'a.id,a.email_canonical,a.display_name,a.status,a.auth_version,a.created_at,c.password_set_at';
        $tables = $this->t('accounts').' a LEFT JOIN '.$this->t('credentials').' c ON c.account_id=a.id';
        if ($withActivation) {
            $fields .= ',m.admin_alias,m.accepted_at,m.accepted_version,m.last_login_at';
            $tables .= ' LEFT JOIN '.$this->t('activation').' m ON m.account_id=a.id';
        }
        return [$fields, $tables];
    }

    public function setAdminAlias(string $id, string $alias, int $version, ?callable $guard = null): void
    {
        $this->transactions->run(function () use ($id, $alias, $version) {
            $current = $this->q('SELECT auth_version FROM '.$this->t('accounts').' WHERE id=?'.$this->lock(), [$id])->fetchColumn();
            if ($current === false || (int) $current !== $version) throw new RoleConflict();
            $this->activation->setAlias($id, $alias);
        }, $guard);
    }

    public function account(string $id):?array
    {
        return $this->read(function()use($id){
            [$fields, $tables] = $this->accountProjection($this->activation->available());
            $row=$this->q("SELECT $fields FROM $tables WHERE a.id=?",[$id])->fetch(PDO::FETCH_ASSOC);
            return $row?$this->accountRow($row):null;
        });
    }
    private function accountRow(array $row):array
    {
        return [
            'id' => $row['id'], 'email' => $row['email_canonical'], 'display_name' => $row['display_name'],
            'status' => $row['status'], 'auth_version' => (int) $row['auth_version'], 'roles' => $this->codes($row['id']),
            'admin_alias' => $row['admin_alias'] ?? '', 'created_at' => (int) $row['created_at'],
            'accepted_at' => isset($row['accepted_at']) ? (int) $row['accepted_at'] : null,
            'accepted_version' => $row['accepted_version'] ?? null,
            'password_set_at' => isset($row['password_set_at']) ? (int) $row['password_set_at'] : null,
            'last_login_at' => isset($row['last_login_at']) ? (int) $row['last_login_at'] : null,
        ];
    }
    public function listAccounts(string $search,string $status,int $page,int $perPage,string $category=''):AccountsPage
    {
        return $this->read(function()use($search,$status,$page,$perPage,$category){
            $where=[];$values=[];
            $withActivation = $this->activation->available();
            [$fields, $tables] = $this->accountProjection($withActivation);
            if ($search !== '') {
                $needle = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($search)).'%';
                $parts = ["LOWER(a.email_canonical) LIKE ? ESCAPE '!'", "LOWER(a.display_name) LIKE ? ESCAPE '!'"];
                if ($withActivation) $parts[] = "LOWER(m.admin_alias) LIKE ? ESCAPE '!'";
                $where[] = '('.implode(' OR ', $parts).')';
                $values = array_fill(0, count($parts), $needle);
            }
            if($status!==''){$where[]='a.status=?';$values[]=$status;}
            if ($category !== '') {
                if (!AccountsCategories::validKey($category)) throw new \InvalidArgumentException('Invalid category.');
                $where[] = 'EXISTS (SELECT 1 FROM ' . $this->t('profiles')
                    . ' p WHERE p.account_id=a.id AND p.namespace=? AND JSON_EXTRACT(p.data_json, ?) IS NOT NULL)';
                $values[] = AccountsCategories::PROFILE;
                $values[] = '$.memberships.' . $category . '.id';
            }
            $clause=$where===[]?'':' WHERE '.implode(' AND ',$where);
            $total=(int)$this->q("SELECT COUNT(*) FROM $tables".$clause,$values)->fetchColumn();
            $sql="SELECT $fields FROM $tables".$clause.' ORDER BY a.email_canonical,a.id LIMIT '.(int)$perPage.' OFFSET '.(int)(($page-1)*$perPage);
            $items=array_map(fn(array $row):array=>$this->accountRow($row),$this->q($sql,$values)->fetchAll(PDO::FETCH_ASSOC));
            return new AccountsPage($items,$total,$page,$perPage);
        });
    }
    private function roleRow(string $code,bool $lock=false):?array
    {
        $row=$this->q('SELECT * FROM '.$this->t('roles').' WHERE code=?'.($lock?$this->lock():''),[$code])->fetch(PDO::FETCH_ASSOC);return $row?:null;
    }
    private function roleDto(array $row):AccountRole
    {
        $permissions=$this->q('SELECT permission FROM '.$this->t('role_permissions').' WHERE role_code=? ORDER BY permission',[$row['code']])->fetchAll(PDO::FETCH_COLUMN);
        $usage=(int)$this->q('SELECT COUNT(*) FROM '.$this->t('account_roles').' WHERE role_code=?',[$row['code']])->fetchColumn();
        return new AccountRole($row['code'],$row['label'],$permissions,(int)$row['revision'],$usage);
    }
    public function roles():array{return $this->read(fn()=>array_map(fn(array $row):AccountRole=>$this->roleDto($row),$this->q('SELECT * FROM '.$this->t('roles').' ORDER BY code')->fetchAll(PDO::FETCH_ASSOC)));}
    public function role(string $code):?AccountRole{return $this->read(function()use($code){$row=$this->roleRow($code);return $row?$this->roleDto($row):null;});}
    private function replaceRolePermissions(string $code,array $permissions):void
    {
        $this->q('DELETE FROM '.$this->t('role_permissions').' WHERE role_code=?',[$code]);
        foreach($permissions as$permission){$this->q('INSERT INTO '.$this->t('role_permissions').' (role_code,permission) VALUES (?,?)',[$code,$permission]);}
    }
    public function createRole(string $code,string $label,array $permissions,int $now,?callable $guard=null):AccountRole
    {
        return $this->transactions->run(function()use($code,$label,$permissions,$now){
            if($this->roleRow($code,true)!==null){throw new RoleConflict();}
            $this->q('INSERT INTO '.$this->t('roles').' (code,label,revision,created_at,updated_at) VALUES (?,?,1,?,?)',[$code,$label,$now,$now]);
            $this->replaceRolePermissions($code,$permissions);return $this->roleDto($this->roleRow($code));
        },$guard);
    }
    private function revoke(string $id,int $now,bool $increment=true):void
    {
        $row=$this->q('SELECT id FROM '.$this->t('accounts').' WHERE id=?'.$this->lock(),[$id])->fetchColumn();if($row===false){throw new RoleConflict();}
        if($increment){$this->q('UPDATE '.$this->t('accounts').' SET auth_version=auth_version+1,updated_at=? WHERE id=?',[$now,$id]);}
        $this->q('UPDATE '.$this->t('action_tokens').' SET consumed_at=? WHERE account_id=? AND consumed_at IS NULL',[$now,$id]);
        $this->q('UPDATE '.$this->t('sessions').' SET revoked_at=? WHERE account_id=? AND revoked_at IS NULL',[$now,$id]);
    }
    public function updateRole(string $code,int $revision,string $label,array $permissions,int $now,?callable $guard=null):AccountRole
    {
        return $this->transactions->run(function()use($code,$revision,$label,$permissions,$now){
            $row=$this->roleRow($code,true);if(!$row||(int)$row['revision']!==$revision){throw new RoleConflict();}
            $old=$this->roleDto($row);if($old->label()===$label&&$old->permissions()===$permissions){return $old;}
            $affected=$this->q('SELECT account_id FROM '.$this->t('account_roles').' WHERE role_code=? ORDER BY account_id',[$code])->fetchAll(PDO::FETCH_COLUMN);
            if($this->q('UPDATE '.$this->t('roles').' SET label=?,revision=revision+1,updated_at=? WHERE code=? AND revision=?',[$label,$now,$code,$revision])->rowCount()!==1){throw new RoleConflict();}
            $this->replaceRolePermissions($code,$permissions);foreach($affected as$id){$this->revoke($id,$now);}
            return $this->roleDto($this->roleRow($code));
        },$guard);
    }
    public function deleteRole(string $code,int $revision,?callable $guard=null):void
    {
        $this->transactions->run(function()use($code,$revision){
            $row=$this->roleRow($code,true);if(!$row||(int)$row['revision']!==$revision||$this->roleDto($row)->usageCount()!==0){throw new RoleConflict();}
            if($this->q('DELETE FROM '.$this->t('roles').' WHERE code=? AND revision=?',[$code,$revision])->rowCount()!==1){throw new RoleConflict();}
        },$guard);
    }
    public function setAccess(string $id,?array $roles,?array $permissions,int $version,int $now,?callable $guard=null):AccountRoleState
    {
        return $this->transactions->run(function()use($id,$roles,$permissions,$version,$now){
            $oldRoles=$this->codes($id);$target=$roles??$oldRoles;$locks=array_unique(array_merge($oldRoles,$target));sort($locks);
            foreach($locks as$code){if($this->roleRow($code,true)===null){throw new RoleConflict();}}
            $account=$this->q('SELECT auth_version FROM '.$this->t('accounts').' WHERE id=?'.$this->lock(),[$id])->fetch(PDO::FETCH_ASSOC);
            if(!$account||(int)$account['auth_version']!==$version){throw new RoleConflict();}
            $direct=$this->direct($id);
            if($oldRoles===$target&&($permissions===null||$permissions===$direct)){return $this->state($id);}
            if($roles!==null){$this->q('DELETE FROM '.$this->t('account_roles').' WHERE account_id=?',[$id]);foreach($target as$code){$this->q('INSERT INTO '.$this->t('account_roles').' (account_id,role_code) VALUES (?,?)',[$id,$code]);}}
            if($permissions!==null){$this->q('DELETE FROM '.$this->t('permissions').' WHERE account_id=?',[$id]);foreach($permissions as$permission){$this->q('INSERT INTO '.$this->t('permissions').' (account_id,permission) VALUES (?,?)',[$id,$permission]);}}
            $this->revoke($id,$now);return $this->state($id);
        },$guard);
    }
    public function changeState(string $id,int $version,bool $suspend,int $now,?callable $guard=null):AccountRoleState
    {
        return $this->transactions->run(function()use($id,$version,$suspend,$now){
            $row=$this->q('SELECT status,auth_version FROM '.$this->t('accounts').' WHERE id=?'.$this->lock(),[$id])->fetch(PDO::FETCH_ASSOC);
            if(!$row||(int)$row['auth_version']!==$version){throw new RoleConflict();}
            if($suspend){$target='suspended';}else{
                if($row['status']!=='suspended'){return $this->state($id);}
                $hash=$this->q('SELECT password_hash FROM '.$this->t('credentials').' WHERE account_id=?',[$id])->fetchColumn();$target=is_string($hash)&&$hash!==''?'active':'pending';
            }
            if($row['status']!==$target){$this->q('UPDATE '.$this->t('accounts').' SET status=? WHERE id=?',[$target,$id]);$this->revoke($id,$now);}
            return $this->state($id);
        },$guard);
    }

    public function deleteAccount(string $id, int $version, string $email, callable $guard): void
    {
        $this->transactions->run(function () use ($id, $version, $email): void {
            $table = $this->t('accounts');
            $row = $this->q(
                "SELECT status, auth_version, email_canonical FROM $table WHERE id=?" . $this->lock(),
                [$id]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['status'] !== 'suspended' || (int) $row['auth_version'] !== $version
                || $row['email_canonical'] !== $email) {
                throw new RoleConflict();
            }
            $this->requireOwnedAccountCascade();
            $deleted = $this->q(
                "DELETE FROM $table WHERE id=? AND auth_version=? AND status='suspended' AND email_canonical=?",
                [$id, $version, $email]
            );
            if ($deleted->rowCount() !== 1) {
                throw new RoleConflict();
            }
        }, $guard);
    }

    /** Refuse to orphan account data or cascade into a consumer's tables. */
    private function requireOwnedAccountCascade(): void
    {
        $prefix = $this->tables->prefix();
        // Check the live connection, including FK enforcement and each child's ON DELETE rule.
        if (!(new RoleSchemaInspector())->isReady($this->pdo, $prefix)) {
            throw new AccountsStorageException();
        }
        $children = ['credentials', 'external_links', 'permissions', 'action_tokens', 'sessions', 'account_roles', 'profiles'];
        if ((new AccountsActivation($this->pdo, $this->tables))->available()) {
            $children[] = 'activation';
        }
        $expected = array_map(static fn(string $name): string => $prefix . $name, $children);
        $targets = [$prefix . 'accounts', ...$expected];
        $in = '(' . implode(',', array_fill(0, count($targets), '?')) . ')';
        // Include references to dependent rows too, e.g. a project FK targeting profiles.
        $sql = $this->tables->driver() === 'sqlite'
            ? "SELECT m.name FROM sqlite_master m JOIN pragma_foreign_key_list(m.name, 'main') f "
                . "WHERE m.type='table' AND lower(f.\"table\") IN $in"
            : 'SELECT CASE WHEN TABLE_SCHEMA=DATABASE() THEN TABLE_NAME END FROM information_schema.KEY_COLUMN_USAGE '
                . "WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IN $in";
        $incoming = $this->q($sql, $targets)->fetchAll(PDO::FETCH_COLUMN);
        sort($incoming);
        sort($expected);
        if ($incoming !== $expected) {
            throw new AccountsStorageException();
        }
    }
}
