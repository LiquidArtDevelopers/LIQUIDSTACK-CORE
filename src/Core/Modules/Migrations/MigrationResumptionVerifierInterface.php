<?php
declare(strict_types=1);
namespace App\Core\Modules\Migrations;

use PDO;

/** Read-only proof of explicitly supported intermediate schema states. */
interface MigrationResumptionVerifierInterface extends MigrationConditionVerifierInterface
{
    /** Read-only platform/data-loss guards, including a fresh predecessor state. */
    public function preflightIssueCodes(PDO $pdo, MigrationScope $scope): array;
    public function canResume(PDO $pdo, MigrationScope $scope): bool;
}
