<?php
declare(strict_types=1);
namespace App\Core\Accounts\Persistence;
use App\Core\Accounts\RoleSchemaInspector;
use App\Core\Accounts\AccountsCategories;
use App\Core\Accounts\Domain\{AccountProfile,AccountsStorageException,ProfileConflict,RolesUnavailable,InvalidProfile};
use App\Core\Accounts\Support\AccountsTransaction;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use DateTimeImmutable;
use PDO;
use PDOException;

final class AccountsProfileRepository
{
    private AccountsTableNames $tables;private AccountsTransaction $transactions;
    public function __construct(private readonly PDO $pdo,string $prefix='ls_accounts_',?AccountsRoleRepository $checked=null,private readonly ?WebAdminTableNames $admin=null)
    {
        if (!$checked?->checkedSchemaFor($pdo, $prefix)) {
            new AccountsRepository($pdo,$prefix);
            if(!(new RoleSchemaInspector())->isReady($pdo,$prefix)){throw new RolesUnavailable();}
        }
        $this->tables=new AccountsTableNames($pdo,$prefix);$this->transactions=new AccountsTransaction($pdo,$prefix);
    }
    /** @return \Generator<int, AccountProfile> Only the private distribution namespace. */
    public function categoryProfiles(): \Generator
    {
        try {
            $query = $this->q('SELECT account_id,namespace,data_json,revision,updated_at FROM '
                . $this->tables->table('profiles') . ' WHERE namespace=? ORDER BY account_id', [AccountsCategories::PROFILE]);
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) yield $this->dto($row);
        } catch (PDOException) { throw new AccountsStorageException(); }
    }
    private function q(string $sql,array $values=[]):\PDOStatement{$stmt=$this->pdo->prepare($sql);$stmt->execute($values);return $stmt;}
    private function lock():string{return $this->tables->driver()==='mysql'?' FOR UPDATE':'';}
    private function dto(array $row):AccountProfile
    {
        try{$value=json_decode($row['data_json'],true,64,JSON_THROW_ON_ERROR);if(!is_array($value)){throw new InvalidProfile();}}
        catch(\JsonException){throw new InvalidProfile();}
        return new AccountProfile($row['account_id'],$row['namespace'],$row['data_json'],(int)$row['revision'],new DateTimeImmutable('@'.$row['updated_at']));
    }
    public function get(string $id,string $namespace):?AccountProfile
    {
        try{$row=$this->q('SELECT account_id,namespace,data_json,revision,updated_at FROM '.$this->tables->table('profiles').' WHERE account_id=? AND namespace=?',[$id,$namespace])->fetch(PDO::FETCH_ASSOC);return $row?$this->dto($row):null;}
        catch(PDOException){throw new AccountsStorageException();}
    }
    public function put(string $id,string $namespace,#[\SensitiveParameter]string $json,int $revision,int $now,?callable $guard=null):AccountProfile
    {
        return $this->transactions->run(fn() => $this->write($id, $namespace, $json, $revision, $now), $guard);
    }

    private const DIRECTORY = 'accounts.distribution.v1';

    /** A project setting, in the same transaction as the affected profiles.
     * Standalone Accounts has no WebAdmin settings and keeps its profile-only API.
     */
    public function catalog(bool $lock = false): ?array
    {
        if ($this->admin === null) {
            if ($lock) throw new AccountsStorageException();
            return null;
        }
        $table = $this->admin->table('state');
        try {
            if ($lock) {
                $conflict = $this->tables->driver() === 'mysql'
                    ? ' ON DUPLICATE KEY UPDATE state_key=state_key' : ' ON CONFLICT(state_key) DO NOTHING';
                $this->q("INSERT INTO $table (state_key,value_text) VALUES (?,?)".$conflict,
                    [self::DIRECTORY, '{"revision":0,"labels":{}}']);
            }
            $raw = $this->q("SELECT value_text FROM $table WHERE state_key=?" . ($lock ? $this->lock() : ''),
                [self::DIRECTORY])->fetchColumn();
        } catch (PDOException) {
            throw new AccountsStorageException();
        }
        if ($raw === false) return ['revision' => 0, 'labels' => []];
        $catalog = json_decode($raw, true, 5);
        if (!is_int($catalog['revision'] ?? null) || $catalog['revision'] < 0
            || !is_array($catalog['labels'] ?? null)) throw new InvalidProfile();
        return $catalog;
    }

    /** Serialize catalog changes and profile writes using the same account-management guard. */
    public function distribute(callable $prepare, callable $guard): void
    {
        $this->transactions->run(function () use ($prepare) {
            $catalog = $this->catalog(true);
            [$changes, $labels] = $prepare($catalog);
            ksort($changes);
            foreach ($changes as $id => [$revision, $data]) {
                $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if (strlen($json) > 65536) throw new InvalidProfile();
                $this->write($id, AccountsCategories::PROFILE, $json, $revision, time());
            }
            if ($labels !== $catalog['labels']) {
                $table = $this->admin->table('state');
                $value = json_encode(['revision' => $catalog['revision'] + 1, 'labels' => $labels], JSON_THROW_ON_ERROR);
                if ($this->q("UPDATE $table SET value_text=?,updated_at=CURRENT_TIMESTAMP WHERE state_key=?",
                    [$value, self::DIRECTORY])->rowCount() !== 1) throw new ProfileConflict();
            }
        }, $guard);
    }

    private function write(string $id, string $namespace, string $json, int $revision, int $now): AccountProfile
    {
            if($this->q('SELECT id FROM '.$this->tables->table('accounts').' WHERE id=?'.$this->lock(),[$id])->fetchColumn()===false){throw new ProfileConflict();}
            $row=$this->q('SELECT * FROM '.$this->tables->table('profiles').' WHERE account_id=? AND namespace=?'.$this->lock(),[$id,$namespace])->fetch(PDO::FETCH_ASSOC);
            if(!$row){
                if($revision!==0){throw new ProfileConflict();}
                $this->q('INSERT INTO '.$this->tables->table('profiles').' (account_id,namespace,data_json,revision,updated_at) VALUES (?,?,?,1,?)',[$id,$namespace,$json,$now]);
            }else{
                if((int)$row['revision']!==$revision){throw new ProfileConflict();}
                if($row['data_json']===$json){return $this->dto($row);}
                if($this->q('UPDATE '.$this->tables->table('profiles').' SET data_json=?,revision=revision+1,updated_at=? WHERE account_id=? AND namespace=? AND revision=?',[$json,$now,$id,$namespace,$revision])->rowCount()!==1){throw new ProfileConflict();}
            }
            return $this->get($id,$namespace)??throw new ProfileConflict();
    }
}
