<?php
declare(strict_types=1);
namespace App\Core\Modules\Accounts;
use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationProviderInterface;
final class AccountsMigrationProvider implements MigrationProviderInterface
{
    public const ID='0001_accounts_identity_and_access';
    public static function moduleId(): string { return 'accounts'; }
    public static function migrations(): iterable
    {
        yield MigrationDefinition::sql(
            id:self::ID,
            description:'Creates independent public accounts, admission grants and access security.',
            statementsByDriver:['mysql'=>self::mysql(),'sqlite'=>self::sqlite()],
            destructive:false,transactionalDrivers:['sqlite'],retrySafe:true,
            postconditionVerifier:new AccountsMigrationPostconditionVerifier(),
            preconditionVerifier:new AccountsInitialNamespacePrecondition()
        );
        yield from AccountsRolesMigrationProvider::migrations();
        yield from AccountsActivationMigrationProvider::migrations();
    }
    private static function mysql(): array
    {
        return [
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:accounts}} (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    email_canonical VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    display_name VARCHAR(240) NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    auth_version BIGINT UNSIGNED NOT NULL,
    created_at BIGINT UNSIGNED NOT NULL,
    updated_at BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT {{table:u_account_email}} UNIQUE (email_canonical),
    CONSTRAINT {{table:c_account_status}} CHECK (status IN ('pending','active','suspended')),
    CONSTRAINT {{table:c_account_version}} CHECK (auth_version > 0),
    CONSTRAINT {{table:c_account_uuid}} CHECK (LENGTH(id) = 36),
    CONSTRAINT {{table:c_account_email}} CHECK (email_canonical = LOWER(email_canonical))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:credentials}} (
    account_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    password_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
    legacy_bcrypt TINYINT UNSIGNED NOT NULL,
    password_set_at BIGINT UNSIGNED NULL,
    PRIMARY KEY (account_id),
    CONSTRAINT {{table:f_cred_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_cred_legacy}} CHECK (legacy_bcrypt IN (0,1)),
    CONSTRAINT {{table:c_cred_pair}} CHECK ((password_hash IS NULL AND password_set_at IS NULL AND legacy_bcrypt=0) OR (password_hash IS NOT NULL AND password_set_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:external_links}} (
    account_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provider VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    external_id VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    admitted_at BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (provider,external_id),
    CONSTRAINT {{table:f_link_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:u_link_provider}} UNIQUE (account_id,provider),
    CONSTRAINT {{table:c_link_fingerprint}} CHECK (source_fingerprint IS NULL OR LENGTH(source_fingerprint)=64)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:permissions}} (
    account_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    permission VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (account_id,permission),
    CONSTRAINT {{table:f_perm_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:action_tokens}} (
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    account_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    auth_version BIGINT UNSIGNED NOT NULL,
    created_at BIGINT UNSIGNED NOT NULL,
    expires_at BIGINT UNSIGNED NOT NULL,
    consumed_at BIGINT UNSIGNED NULL,
    PRIMARY KEY (token_hash),
    KEY {{table:i_token_account}} (account_id,consumed_at),
    CONSTRAINT {{table:f_token_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_token_expiry}} CHECK (expires_at > created_at),
    CONSTRAINT {{table:c_token_hash}} CHECK (LENGTH(token_hash)=64),
    CONSTRAINT {{table:c_token_version}} CHECK (auth_version > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:sessions}} (
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    account_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    csrf_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    auth_version BIGINT UNSIGNED NULL,
    created_at BIGINT UNSIGNED NOT NULL,
    last_seen_at BIGINT UNSIGNED NOT NULL,
    idle_expires_at BIGINT UNSIGNED NOT NULL,
    absolute_expires_at BIGINT UNSIGNED NOT NULL,
    revoked_at BIGINT UNSIGNED NULL,
    PRIMARY KEY (token_hash),
    KEY {{table:i_session_account}} (account_id,revoked_at),
    CONSTRAINT {{table:f_session_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_session_expiry}} CHECK (idle_expires_at > created_at AND absolute_expires_at >= idle_expires_at),
    CONSTRAINT {{table:c_session_hash}} CHECK (LENGTH(token_hash)=64 AND LENGTH(csrf_hash)=64),
    CONSTRAINT {{table:c_session_shape}} CHECK ((account_id IS NULL AND auth_version IS NULL) OR (account_id IS NOT NULL AND auth_version IS NOT NULL AND auth_version > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:rate_limits}} (
    bucket_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    window_start BIGINT UNSIGNED NOT NULL,
    attempts INT UNSIGNED NOT NULL,
    PRIMARY KEY (bucket_hash),
    CONSTRAINT {{table:c_rate_attempts}} CHECK (attempts >= 0),
    CONSTRAINT {{table:c_rate_hash}} CHECK (LENGTH(bucket_hash)=64)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
        ];
    }
    private static function sqlite(): array
    {
        return [
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:accounts}} (
    id TEXT NOT NULL,
    email_canonical TEXT NOT NULL,
    display_name TEXT NOT NULL,
    status TEXT NOT NULL,
    auth_version INTEGER NOT NULL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT {{table:u_account_email}} UNIQUE (email_canonical),
    CONSTRAINT {{table:c_account_status}} CHECK (status IN ('pending','active','suspended')),
    CONSTRAINT {{table:c_account_version}} CHECK (auth_version > 0),
    CONSTRAINT {{table:c_account_uuid}} CHECK (LENGTH(id) = 36),
    CONSTRAINT {{table:c_account_email}} CHECK (email_canonical = LOWER(email_canonical))
)
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:credentials}} (
    account_id TEXT NOT NULL,
    password_hash TEXT NULL,
    legacy_bcrypt INTEGER NOT NULL,
    password_set_at INTEGER NULL,
    PRIMARY KEY (account_id),
    CONSTRAINT {{table:f_cred_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_cred_legacy}} CHECK (legacy_bcrypt IN (0,1)),
    CONSTRAINT {{table:c_cred_pair}} CHECK ((password_hash IS NULL AND password_set_at IS NULL AND legacy_bcrypt=0) OR (password_hash IS NOT NULL AND password_set_at IS NOT NULL))
)
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:external_links}} (
    account_id TEXT NOT NULL,
    provider TEXT NOT NULL,
    external_id TEXT NOT NULL,
    source_fingerprint TEXT NULL,
    admitted_at INTEGER NOT NULL,
    PRIMARY KEY (provider,external_id),
    CONSTRAINT {{table:f_link_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:u_link_provider}} UNIQUE (account_id,provider),
    CONSTRAINT {{table:c_link_fingerprint}} CHECK (source_fingerprint IS NULL OR LENGTH(source_fingerprint)=64)
)
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:permissions}} (
    account_id TEXT NOT NULL,
    permission TEXT NOT NULL,
    PRIMARY KEY (account_id,permission),
    CONSTRAINT {{table:f_perm_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE
)
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:action_tokens}} (
    token_hash TEXT NOT NULL,
    account_id TEXT NOT NULL,
    auth_version INTEGER NOT NULL,
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    consumed_at INTEGER NULL,
    PRIMARY KEY (token_hash),
    CONSTRAINT {{table:f_token_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_token_expiry}} CHECK (expires_at > created_at),
    CONSTRAINT {{table:c_token_hash}} CHECK (LENGTH(token_hash)=64),
    CONSTRAINT {{table:c_token_version}} CHECK (auth_version > 0)
)
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:sessions}} (
    token_hash TEXT NOT NULL,
    account_id TEXT NULL,
    csrf_hash TEXT NOT NULL,
    auth_version INTEGER NULL,
    created_at INTEGER NOT NULL,
    last_seen_at INTEGER NOT NULL,
    idle_expires_at INTEGER NOT NULL,
    absolute_expires_at INTEGER NOT NULL,
    revoked_at INTEGER NULL,
    PRIMARY KEY (token_hash),
    CONSTRAINT {{table:f_session_account}} FOREIGN KEY (account_id) REFERENCES {{table:accounts}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_session_expiry}} CHECK (idle_expires_at > created_at AND absolute_expires_at >= idle_expires_at),
    CONSTRAINT {{table:c_session_hash}} CHECK (LENGTH(token_hash)=64 AND LENGTH(csrf_hash)=64),
    CONSTRAINT {{table:c_session_shape}} CHECK ((account_id IS NULL AND auth_version IS NULL) OR (account_id IS NOT NULL AND auth_version IS NOT NULL AND auth_version > 0))
)
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:rate_limits}} (
    bucket_hash TEXT NOT NULL,
    window_start INTEGER NOT NULL,
    attempts INTEGER NOT NULL,
    PRIMARY KEY (bucket_hash),
    CONSTRAINT {{table:c_rate_attempts}} CHECK (attempts >= 0),
    CONSTRAINT {{table:c_rate_hash}} CHECK (LENGTH(bucket_hash)=64)
)
SQL
            , 'CREATE INDEX IF NOT EXISTS {{table:i_token_account}} ON {{table:action_tokens}} (account_id,consumed_at)'
            , 'CREATE INDEX IF NOT EXISTS {{table:i_session_account}} ON {{table:sessions}} (account_id,revoked_at)'
        ];
    }
}
