<?php
declare(strict_types=1);
namespace App\Core\Modules\Accounts;
use App\Core\Accounts\AccountsSchemaInspector;
use App\Core\Modules\Migrations\{MigrationPostconditionVerifierInterface,MigrationScope};
use PDO;
final class AccountsMigrationPostconditionVerifier implements MigrationPostconditionVerifierInterface
{
    public function contractVersion():string{return 'accounts-initial-shape-v1';}
    public function verify(PDO $pdo,MigrationScope $scope):bool
    {
        return $scope->moduleId()==='accounts'&&(new AccountsSchemaInspector())->isReady($pdo,$scope->tablePrefix());
    }
}
