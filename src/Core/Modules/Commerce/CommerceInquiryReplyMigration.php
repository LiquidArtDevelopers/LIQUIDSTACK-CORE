<?php

declare(strict_types=1);

namespace App\Core\Modules\Commerce;

use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationPostconditionVerifierInterface;
use App\Core\Modules\Migrations\MigrationRuntimeTableShapeProbe;
use App\Core\Modules\Migrations\MigrationScope;
use PDO;

/** The original outbox permits exactly one acknowledgement per inquiry and audience. */
final class CommerceInquiryReplyMigration implements MigrationPostconditionVerifierInterface
{
    public const ID = '0004_commerce_inquiry_replies';

    public static function definition(): MigrationDefinition
    {
        return MigrationDefinition::sql(
            id: self::ID,
            description: 'Añade respuestas individuales a solicitudes de Commerce.',
            statementsByDriver: [
                'mysql' => [<<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:inquiry_reply_outbox}} (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    actor_public_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    recipient_email VARCHAR(320) NOT NULL,
    payload_json LONGTEXT NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME(6) NOT NULL,
    locked_at DATETIME(6) NULL,
    lock_token CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    sent_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    KEY idx_reply_dispatch (status, available_at),
    CONSTRAINT {{table:f_reply_inquiry}} FOREIGN KEY (inquiry_id)
        REFERENCES {{table:inquiries}} (id) ON DELETE CASCADE,
    CONSTRAINT {{table:c_reply_status}} CHECK (status IN ('pending', 'processing', 'sent', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL],
                'sqlite' => [<<<'SQL'
CREATE TABLE IF NOT EXISTS {{table:inquiry_reply_outbox}} (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    operation_id TEXT COLLATE BINARY NOT NULL UNIQUE CHECK(length(operation_id) = 36),
    inquiry_id INTEGER NOT NULL REFERENCES {{table:inquiries}} (id) ON DELETE CASCADE,
    actor_public_id TEXT COLLATE BINARY NOT NULL CHECK(length(actor_public_id) = 36),
    recipient_email TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'processing', 'sent', 'failed')),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK(attempts >= 0),
    available_at TEXT NOT NULL,
    locked_at TEXT,
    lock_token TEXT,
    sent_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL,
                    'CREATE INDEX IF NOT EXISTS {{table:ix_reply_dispatch}} ON {{table:inquiry_reply_outbox}} (status, available_at)',
                    'CREATE INDEX IF NOT EXISTS {{table:ix_reply_inquiry}} ON {{table:inquiry_reply_outbox}} (inquiry_id)',
                ],
            ],
            destructive: false,
            transactionalDrivers: ['sqlite'],
            retrySafe: true,
            postconditionVerifier: new self()
        );
    }

    public function contractVersion(): string
    {
        return 'commerce-inquiry-replies-v1';
    }

    public function verify(PDO $pdo, MigrationScope $scope): bool
    {
        return $scope->moduleId() === 'commerce'
            && (new MigrationRuntimeTableShapeProbe())->hasColumns($pdo, $scope, [
                'inquiry_reply_outbox' => [
                    'id', 'operation_id', 'inquiry_id', 'actor_public_id', 'recipient_email',
                    'payload_json', 'status', 'attempts', 'available_at', 'locked_at',
                    'lock_token', 'sent_at', 'created_at', 'updated_at',
                ],
            ]);
    }
}
