<?php

declare(strict_types=1);

namespace App\Core\Database;

use PDO;

/** Compare the complete set of enforced CHECK expressions for each selected table. */
final class MySqlCheckConstraints
{
    /** @param array<string,list<string>> $byTable Unquoted table names and expected SQL expressions. */
    public static function match(PDO $pdo, array $byTable): bool
    {
        if ($byTable === []) {
            return false;
        }
        $version = MySqlServerCapabilities::serverVersion($pdo);
        if ($version === null || !MySqlServerCapabilities::supportsReliableCheckMetadata($version)) {
            return false;
        }
        $maria = MySqlServerCapabilities::isMariaDb($version);
        $enabled = $maria ? "IF(@@SESSION.check_constraint_checks=1,'YES','NO')" : 't.ENFORCED';
        $slots = implode(',', array_fill(0, count($byTable), '?'));
        $query = $pdo->prepare(
            "SELECT t.TABLE_NAME, c.CHECK_CLAUSE, $enabled AS ENFORCED "
            . 'FROM information_schema.TABLE_CONSTRAINTS t LEFT JOIN information_schema.CHECK_CONSTRAINTS c '
            . 'ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME '
            . ($maria ? 'AND c.TABLE_NAME=t.TABLE_NAME ' : '')
            . "WHERE t.CONSTRAINT_SCHEMA=DATABASE() AND t.TABLE_NAME IN ($slots) AND t.CONSTRAINT_TYPE='CHECK'"
        );
        $query->execute(array_keys($byTable));
        $actual = array_fill_keys(array_keys($byTable), []);
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $table = $row['TABLE_NAME'];
            if (!isset($actual[$table]) || $row['ENFORCED'] !== 'YES' || !is_string($row['CHECK_CLAUSE'])) {
                return false;
            }
            $actual[$table][] = SqlCheckExpressionCanonicalizer::canonicalizeMySql($row['CHECK_CLAUSE']);
        }
        foreach ($byTable as $table => $expressions) {
            $expected = array_map(SqlCheckExpressionCanonicalizer::canonicalizeMySql(...), $expressions);
            sort($actual[$table], SORT_STRING);
            sort($expected, SORT_STRING);
            if ($actual[$table] !== $expected) {
                return false;
            }
        }
        return true;
    }
}
