<?php
declare(strict_types=1);
namespace App\Core\Modules\Accounts;
use App\Core\Accounts\Persistence\AccountsTableNames;
use App\Core\Modules\Migrations\{MigrationPreconditionVerifierInterface,MigrationScope};
use PDO;
use Throwable;
final class AccountsInitialNamespacePrecondition implements MigrationPreconditionVerifierInterface
{
    public function contractVersion():string{return 'accounts-empty-namespace-v1';}
    public function verify(PDO $pdo,MigrationScope $scope):bool
    {
        try{
            if($scope->moduleId()!=='accounts'){return false;}
            $tables=new AccountsTableNames($pdo,$scope->tablePrefix());$prefix=$scope->tablePrefix();
            if($tables->driver()==='mysql'){
                $version=$pdo->query('SELECT VERSION()')->fetchColumn();
                if(!is_string($version)||!\App\Core\Database\MySqlServerCapabilities::supportsReliableCheckMetadata($version)){return false;}
                $sql='SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,?)=?';
                $stmt=$pdo->prepare($sql);$stmt->execute([strlen($prefix),$prefix]);
                if((int)$stmt->fetchColumn()!==0){return false;}
                $stmt=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND LEFT(CONSTRAINT_NAME,?)=?');
                $stmt->execute([strlen($prefix),$prefix]);
                return (int)$stmt->fetchColumn()===0;
            }
            foreach(['sqlite_master','sqlite_temp_master']as$catalog){
                $stmt=$pdo->prepare('SELECT COUNT(*) FROM '.$catalog.' WHERE substr(lower(name),1,?)=?');
                $stmt->execute([strlen($prefix),$prefix]);
                if((int)$stmt->fetchColumn()!==0){return false;}
            }
            return true;
        }catch(Throwable){return false;}
    }
}
