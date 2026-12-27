<?php

declare(strict_types=1);

namespace App\Core\Accounts;

use App\Core\Accounts\Persistence\AccountsTableNames;
use App\Core\Database\MySqlServerCapabilities;
use PDO;
use RuntimeException;

/**
 * @internal Read the selected namespace in batches. The result belongs to one
 * inspection only. Never retain it across connections, requests or migrations.
 */
final class MySqlSchemaMetadata
{
    /** @return array<string,array{columns:array,primary:array,unique:array,indexes:array,foreign:array,checks:array}> */
    public static function read(PDO $pdo, AccountsTableNames $names, bool $includeRoles): array
    {
        return self::readTables($pdo, $names, $includeRoles
            ? array_merge(AccountsTableNames::TABLES, AccountsTableNames::OPTIONAL_TABLES)
            : AccountsTableNames::TABLES);
    }

    public static function readActivation(PDO $pdo, AccountsTableNames $names): array
    {
        return self::readTables($pdo, $names, AccountsTableNames::ACTIVATION_TABLES);
    }

    private static function readTables(PDO $pdo, AccountsTableNames $names, array $tables): array
    {
        $session = $pdo->query(
            'SELECT VERSION() AS server_version, @@SESSION.foreign_key_checks AS fk_checks, @@SESSION.unique_checks AS uq_checks'
        )->fetch(PDO::FETCH_ASSOC);
        $version = (string) ($session['server_version'] ?? '');
        if (!MySqlServerCapabilities::supportsReliableCheckMetadata($version)
            || (int) $session['fk_checks'] !== 1 || (int) $session['uq_checks'] !== 1) {
            throw new RuntimeException('accounts.database_not_ready');
        }
        $maria = MySqlServerCapabilities::isMariaDb($version);
        if ($maria && (int) $pdo->query('SELECT @@SESSION.check_constraint_checks')->fetchColumn() !== 1) {
            throw new RuntimeException('accounts.database_not_ready');
        }

        $result = [];
        foreach ($tables as $suffix) {
            $result[$names->prefix() . $suffix] = [
                'columns' => [], 'primary' => [], 'unique' => [], 'indexes' => [], 'foreign' => [], 'checks' => [],
            ];
        }
        $wanted = array_keys($result);
        $in = '(' . implode(',', array_fill(0, count($wanted), '?')) . ')';
        $rows = static function (string $sql) use ($pdo, $wanted): array {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($wanted);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };

        // A missing table, view or wrong engine leaves no columns and fails the exact shape check.
        foreach ($rows(
            'SELECT c.TABLE_NAME, c.COLUMN_NAME, c.DATA_TYPE, c.COLUMN_TYPE, c.IS_NULLABLE, c.CHARACTER_SET_NAME, c.COLLATION_NAME '
            . 'FROM information_schema.COLUMNS c JOIN information_schema.TABLES t '
            . 'ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME '
            . "WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME IN $in AND t.TABLE_TYPE='BASE TABLE' AND t.ENGINE='InnoDB' "
            . 'ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION'
        ) as $row) {
            $result[$row['TABLE_NAME']]['columns'][] = $row;
        }

        $indexes = [];
        foreach ($rows(
            'SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, SUB_PART '
            . "FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN $in "
            . 'ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX'
        ) as $row) {
            $index = &$indexes[$row['TABLE_NAME']][$row['INDEX_NAME']];
            $index['unique'] = (int) $row['NON_UNIQUE'] === 0;
            // A prefix index must never satisfy a required full-column index.
            $index['parts'][] = $row['SUB_PART'] === null ? $row['COLUMN_NAME'] : null;
            unset($index);
        }
        foreach ($indexes as $table => $keys) {
            foreach ($keys as $name => $index) {
                $result[$table]['indexes'][] = $index['parts'];
                if ($index['unique']) {
                    $result[$table]['unique'][] = $index['parts'];
                    if ($name === 'PRIMARY') {
                        $result[$table]['primary'] = $index['parts'];
                    }
                }
            }
        }

        foreach ($rows(
            'SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, '
            . 'k.REFERENCED_TABLE_SCHEMA=DATABASE() AS local_target, r.DELETE_RULE '
            . 'FROM information_schema.KEY_COLUMN_USAGE k LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r '
            . 'ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME '
            . "WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME IN $in AND k.REFERENCED_TABLE_NAME IS NOT NULL"
        ) as $row) {
            if ((int) $row['local_target'] !== 1 || !is_string($row['DELETE_RULE'])) {
                throw new RuntimeException('accounts.database_not_ready');
            }
            $result[$row['TABLE_NAME']]['foreign'][] = $row;
        }

        foreach ($rows(
            'SELECT t.TABLE_NAME, t.CONSTRAINT_NAME, c.CHECK_CLAUSE, ' . ($maria ? "'YES'" : 't.ENFORCED') . ' AS check_enabled '
            . 'FROM information_schema.TABLE_CONSTRAINTS t LEFT JOIN information_schema.CHECK_CONSTRAINTS c '
            . 'ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME '
            . ($maria ? 'AND c.TABLE_NAME=t.TABLE_NAME ' : '')
            . "WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME IN $in AND t.CONSTRAINT_TYPE='CHECK'"
        ) as $row) {
            if ($row['check_enabled'] !== 'YES' || !is_string($row['CHECK_CLAUSE'])
                || isset($result[$row['TABLE_NAME']]['checks'][$row['CONSTRAINT_NAME']])) {
                throw new RuntimeException('accounts.database_not_ready');
            }
            $result[$row['TABLE_NAME']]['checks'][$row['CONSTRAINT_NAME']] = $row['CHECK_CLAUSE'];
        }

        if ($rows(
            'SELECT EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS '
            . "WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN $in LIMIT 1"
        ) !== []) {
            throw new RuntimeException('accounts.database_not_ready');
        }
        return $result;
    }
}
