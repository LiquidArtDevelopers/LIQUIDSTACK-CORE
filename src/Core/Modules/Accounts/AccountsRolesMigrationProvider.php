<?php
declare(strict_types=1);
namespace App\Core\Modules\Accounts;
use App\Core\Modules\Migrations\{MigrationDefinition,MigrationProviderInterface};
final class AccountsRolesMigrationProvider implements MigrationProviderInterface
{
    public const ID='0002_accounts_roles_and_profiles';
    public static function moduleId():string{return 'accounts';}
    public static function migrations():iterable
    {
        yield MigrationDefinition::sql(
            id:self::ID,description:'Adds independent account roles and namespaced optional profiles.',
            statementsByDriver:['mysql'=>self::mysql(),'sqlite'=>self::sqlite()],
            destructive:false,transactionalDrivers:['sqlite'],retrySafe:true,
            postconditionVerifier:new AccountsRolesMigrationPostconditionVerifier()
        );
    }
    private static function mysql():array
    {
        return [
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:roles}} (
    code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    label VARCHAR(120) NOT NULL,
    revision BIGINT UNSIGNED NOT NULL,
    created_at BIGINT UNSIGNED NOT NULL,
    updated_at BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (code),
    CONSTRAINT {{table:c_role_revision}} CHECK (revision > 0),
    CONSTRAINT {{table:c_role_code}} CHECK (LENGTH(code) BETWEEN 1 AND 64 AND code=LOWER(code))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:role_permissions}} (
    role_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    permission VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (role_code,permission),
    CONSTRAINT {{table:f_rp_role}} FOREIGN KEY (role_code) REFERENCES {{table:roles}} (code) ON DELETE CASCADE,
    CONSTRAINT {{table:c_rp_permission}} CHECK (permission=LOWER(permission) AND permission NOT LIKE 'webadmin.%')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:account_roles}} (
    account_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    role_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (account_id,role_code),
    CONSTRAINT {{table:f_ar_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:f_ar_role}} FOREIGN KEY (role_code) REFERENCES {{table:roles}} (code) ON DELETE RESTRICT,
    KEY {{table:i_ar_role}} (role_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:profiles}} (
    account_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    namespace VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    data_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    revision BIGINT UNSIGNED NOT NULL,
    updated_at BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (account_id,namespace),
    CONSTRAINT {{table:f_profile_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_profile_revision}} CHECK (revision > 0),
    CONSTRAINT {{table:c_profile_json}} CHECK (JSON_VALID(data_json)),
    CONSTRAINT {{table:c_profile_size}} CHECK (LENGTH(data_json)<=65536)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
        ];
    }
    private static function sqlite():array
    {
        return [
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:roles}} (
    code TEXT NOT NULL,
    label TEXT NOT NULL,
    revision INTEGER NOT NULL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (code),
    CONSTRAINT {{table:c_role_revision}} CHECK (revision > 0),
    CONSTRAINT {{table:c_role_code}} CHECK (LENGTH(code) BETWEEN 1 AND 64 AND code=LOWER(code))
)
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:role_permissions}} (
    role_code TEXT NOT NULL,
    permission TEXT NOT NULL,
    PRIMARY KEY (role_code,permission),
    CONSTRAINT {{table:f_rp_role}} FOREIGN KEY (role_code) REFERENCES {{table:roles}} (code) ON DELETE CASCADE,
    CONSTRAINT {{table:c_rp_permission}} CHECK (permission=LOWER(permission) AND permission NOT LIKE 'webadmin.%')
)
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:account_roles}} (
    account_id TEXT NOT NULL,
    role_code TEXT NOT NULL,
    PRIMARY KEY (account_id,role_code),
    CONSTRAINT {{table:f_ar_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:f_ar_role}} FOREIGN KEY (role_code) REFERENCES {{table:roles}} (code) ON DELETE RESTRICT
)
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:profiles}} (
    account_id TEXT NOT NULL,
    namespace TEXT NOT NULL,
    data_json TEXT NOT NULL,
    revision INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (account_id,namespace),
    CONSTRAINT {{table:f_profile_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_profile_revision}} CHECK (revision > 0),
    CONSTRAINT {{table:c_profile_json}} CHECK (JSON_VALID(data_json)),
    CONSTRAINT {{table:c_profile_size}} CHECK (LENGTH(CAST(data_json AS BLOB))<=65536)
)
SQL,
            <<<'SQL'
CREATE INDEX IF NOT EXISTS {{table:i_ar_role}} ON {{table:account_roles}} (role_code)
SQL
        ];
    }
}
