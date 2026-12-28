<?php
declare(strict_types=1);
namespace App\Core\Accounts\Persistence;
use App\Core\Accounts\RoleSchemaInspector;
use App\Core\Accounts\AccountsCategories;
use App\Core\Accounts\Domain\{AccountProfile,AccountsStorageException,ProfileConflict,RolesUnavailable,InvalidProfile};
use App\Core\Accounts\Support\AccountsTransaction;
use DateTimeImmutable;
use PDO;
use PDOException;

final class AccountsProfileRepository
{
    private AccountsTableNames $tables;private AccountsTransaction $transactions;
    public function __construct(private readonly PDO $pdo,string $prefix='ls_accounts_',?AccountsRoleRepository $checked=null)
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
        return $this->transactions->run(function()use($id,$namespace,$json,$revision,$now){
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
        },$guard);
    }
}
