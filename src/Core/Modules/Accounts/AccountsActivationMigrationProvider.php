<?php
declare(strict_types=1);
namespace App\Core\Modules\Accounts;

use App\Core\Modules\Migrations\{MigrationDefinition, MigrationProviderInterface};

/** Additive storage only. Existing accounts have no inferred acceptance or access dates. */
final class AccountsActivationMigrationProvider implements MigrationProviderInterface
{
    public const ID = '0003_accounts_activation';
    public static function moduleId(): string { return 'accounts'; }
    public static function migrations(): iterable
    {
        yield MigrationDefinition::sql(
            id: self::ID,
            description: 'Adds private aliases, first activation acceptance and successful login dates.',
            statementsByDriver: [
                'mysql' => [<<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:activation}} (
    account_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    admin_alias VARCHAR(120) NOT NULL DEFAULT '',
    accepted_at BIGINT UNSIGNED NULL,
    accepted_version VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    last_login_at BIGINT UNSIGNED NULL,
    PRIMARY KEY (account_id),
    CONSTRAINT {{table:f_activation}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_acceptance}} CHECK ((accepted_at IS NULL AND accepted_version IS NULL) OR (accepted_at IS NOT NULL AND accepted_version IS NOT NULL AND LENGTH(accepted_version) BETWEEN 1 AND 64))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL],
                'sqlite' => [<<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:activation}} (
    account_id TEXT NOT NULL,
    admin_alias TEXT NOT NULL DEFAULT '',
    accepted_at INTEGER NULL,
    accepted_version TEXT NULL,
    last_login_at INTEGER NULL,
    PRIMARY KEY (account_id),
    CONSTRAINT {{table:f_activation}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_acceptance}} CHECK ((accepted_at IS NULL AND accepted_version IS NULL) OR (accepted_at IS NOT NULL AND accepted_version IS NOT NULL AND LENGTH(accepted_version) BETWEEN 1 AND 64))
)
SQL],
            ],
            destructive: false, transactionalDrivers: ['sqlite'], retrySafe: true,
            postconditionVerifier: new AccountsActivationMigrationPostconditionVerifier()
        );
    }
}
