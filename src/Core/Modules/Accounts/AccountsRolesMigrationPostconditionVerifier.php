<?php
declare(strict_types=1);
namespace App\Core\Modules\Accounts;
use App\Core\Accounts\RoleSchemaInspector;
use App\Core\Modules\Migrations\{MigrationPostconditionVerifierInterface,MigrationScope};
use PDO;
final class AccountsRolesMigrationPostconditionVerifier implements MigrationPostconditionVerifierInterface
{
    public function contractVersion():string{return 'accounts-roles-profiles-shape-v1';}
    public function verify(PDO $pdo,MigrationScope $scope):bool{return $scope->moduleId()==='accounts'&&(new RoleSchemaInspector())->isReady($pdo,$scope->tablePrefix());}
}
