<?php
declare(strict_types=1);
namespace App\Core\Accounts\Support;
use App\Core\Accounts\Domain\AccountsStorageException;
use App\Core\Accounts\Persistence\AccountsTableNames;
use PDO;
use PDOException;
use Throwable;
final class AccountsTransaction
{
    private AccountsTableNames $tables;
    public function __construct(private readonly PDO $pdo,string $prefix){$this->tables=new AccountsTableNames($pdo,$prefix);}
    /** Trusted adapters may revalidate their operator inside this exact transaction. */
    public function run(callable $operation,?callable $guard=null):mixed
    {
        if($this->pdo->inTransaction()){throw new AccountsStorageException();}
        for($attempt=0;$attempt<3;$attempt++){
            $started=false;
            try{
                $this->pdo->beginTransaction();$started=true;
                if($this->tables->driver()==='sqlite'){$this->pdo->exec('UPDATE '.$this->tables->table('accounts').' SET auth_version=auth_version WHERE 0');}
                if($guard!==null&&$guard()===false){throw new \LogicException('Account management authorization denied.');}
                $result=$operation();$this->pdo->commit();return $result;
            }catch(Throwable $e){
                if($started&&$this->pdo->inTransaction()){$this->pdo->rollBack();}
                $retry=$e instanceof PDOException&&in_array((int)($e->errorInfo[1]??0),[5,6,1205,1213],true);
                if($retry&&$attempt<2){continue;}
                if($e instanceof PDOException){throw new AccountsStorageException();}
                throw $e;
            }
        }
        throw new AccountsStorageException();
    }
}
