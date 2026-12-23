<?php

declare(strict_types=1);

namespace Tests\Accounts;

use App\Core\Accounts\AccountsSchemaInspector;
use App\Core\Accounts\Domain\RolesUnavailable;
use App\Core\Accounts\Persistence\AccountsRepository;
use App\Core\Accounts\RoleSchemaInspector;
use App\Core\Modules\Accounts\AccountsMigrationProvider;
use App\Core\Modules\Migrations\MigrationScope;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class AccountsSchemaBatchTest extends TestCase
{
    public function testRuntimeReusesOneSchemaVerdictAndAlwaysRereadsGrants(): void
    {
        $pdo = new class('sqlite::memory:') extends PDO {
            public int $inspections = 0;

            public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
            {
                if (str_starts_with($query, 'PRAGMA table_info(')) {
                    ++$this->inspections;
                }
                return parent::query($query, $fetchMode, ...$args);
            }
        };
        $pdo->exec('PRAGMA foreign_keys=ON');
        $scope = MigrationScope::forTablePrefix('accounts', 'app_');
        foreach (AccountsMigrationProvider::migrations() as $migration) {
            foreach ($migration->statementsFor('sqlite', $scope) as $sql) {
                $pdo->exec($sql);
            }
        }

        $repository = AccountsRepository::withRoles($pdo, 'app_');
        $id = '11111111-1111-4111-8111-111111111111';
        $repository->provision($id, 'user@example.invalid', 'User', null, ['portal'], 1800000000);
        self::assertSame(['portal'], $repository->permissions($id));
        self::assertSame([], $repository->roleCodes($id));
        $pdo->exec("DELETE FROM app_permissions");
        $pdo->exec("INSERT INTO app_roles VALUES ('reader','Reader',1,1,1)");
        $pdo->exec("INSERT INTO app_role_permissions VALUES ('reader','documents')");
        $pdo->exec("INSERT INTO app_account_roles VALUES ('$id','reader')");
        self::assertSame(['documents'], $repository->permissions($id));
        self::assertSame(['reader'], $repository->roleCodes($id));
        self::assertSame(11, $pdo->inspections);

        $pdo->exec('DROP INDEX app_i_ar_role');
        $this->expectException(RolesUnavailable::class);
        AccountsRepository::withRoles($pdo, 'app_');
    }

    public function testMetadataCostIsConstantAcrossBaseAndExtendedNamespaces(): void
    {
        $db = new AccountsMetadataFixture();
        self::assertTrue((new AccountsSchemaInspector())->isReady($db, 'app_'));
        self::assertSame(6, $db->queries);
        $db->queries = 0;
        self::assertTrue((new RoleSchemaInspector())->isReady($db, 'app_'));
        self::assertSame(6, $db->queries);
        self::assertFalse((new RoleSchemaInspector())->isReady($db, 'other_'));

        $db->maria = true;
        $db->queries = 0;
        self::assertTrue((new RoleSchemaInspector())->isReady($db, 'app_'));
        self::assertSame(7, $db->queries);
        $db->checksEnabled = false;
        self::assertFalse((new RoleSchemaInspector())->isReady($db, 'app_'));
    }

    public function testMySqlRolePermissionExclusionStillRequiresTheFullNegativePredicate(): void
    {
        $db = new AccountsMetadataFixture();
        $inspector = new RoleSchemaInspector();
        $update = $db->prepare(
            "UPDATE information_schema.CHECK_CONSTRAINTS SET CHECK_CLAUSE=? WHERE TABLE_NAME='app_role_permissions'"
        );
        $valid = "((permission = lower(permission)) AND (NOT((permission LIKE _utf8mb4\\'webadmin.%\\'))))";
        $update->execute([$valid]);
        self::assertTrue($inspector->isReady($db, 'app_'));
        $update->execute([str_replace('_utf8mb4', '_ascii', $valid)]);
        self::assertTrue($inspector->isReady($db, 'app_'));
        foreach ([
            str_replace('NOT', '', $valid),
            str_replace('webadmin.%', 'other.%', $valid),
            str_replace('AND', 'OR', $valid),
        ] as $invalid) {
            $update->execute([$invalid]);
            self::assertFalse($inspector->isReady($db, 'app_'));
        }
    }

    public function testMetadataDriftAndSessionChangesFailClosedEvenWithTheSameConnection(): void
    {
        $db = new AccountsMetadataFixture();
        $inspector = new RoleSchemaInspector();
        foreach ([
            "UPDATE information_schema.TABLES SET ENGINE='MyISAM' WHERE TABLE_NAME='app_accounts'",
            "UPDATE information_schema.COLUMNS SET IS_NULLABLE='YES' WHERE TABLE_NAME='app_roles'",
            "UPDATE information_schema.COLUMNS SET CHARACTER_SET_NAME='ascii' WHERE COLUMN_NAME='display_name'",
            "UPDATE information_schema.STATISTICS SET SUB_PART=10 WHERE COLUMN_NAME='email_canonical'",
            "UPDATE information_schema.KEY_COLUMN_USAGE SET REFERENCED_TABLE_SCHEMA='elsewhere' WHERE TABLE_NAME='app_profiles'",
            "UPDATE information_schema.TABLE_CONSTRAINTS SET ENFORCED='NO' WHERE TABLE_NAME='app_role_permissions'",
            "DELETE FROM information_schema.CHECK_CONSTRAINTS WHERE TABLE_NAME='app_accounts'",
            "INSERT INTO information_schema.TRIGGERS VALUES ('fixture','app_roles')",
        ] as $mutation) {
            $db->beginTransaction();
            self::assertGreaterThan(0, $db->exec($mutation));
            self::assertFalse($inspector->isReady($db, 'app_'), $mutation);
            $db->rollBack();
            self::assertTrue($inspector->isReady($db, 'app_'));
        }
        $db->checksEnabled = false;
        self::assertFalse($inspector->isReady($db, 'app_'));
    }
}

/** Run the actual metadata SELECTs against a small isolated information_schema projection. */
final class AccountsMetadataFixture extends PDO
{
    public int $queries = 0;
    public bool $maria = false;
    public bool $checksEnabled = true;

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->sqliteCreateFunction('DATABASE', static fn(): string => 'fixture', 0);
        $this->exec("ATTACH DATABASE ':memory:' AS information_schema");
        $this->exec(<<<'SQL'
CREATE TABLE information_schema.TABLES (TABLE_SCHEMA, TABLE_NAME, TABLE_TYPE, ENGINE);
CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME, ORDINAL_POSITION);
CREATE TABLE information_schema.STATISTICS (TABLE_SCHEMA, TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, SUB_PART);
CREATE TABLE information_schema.KEY_COLUMN_USAGE (TABLE_SCHEMA, TABLE_NAME, CONSTRAINT_SCHEMA, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME);
CREATE TABLE information_schema.REFERENTIAL_CONSTRAINTS (CONSTRAINT_SCHEMA, TABLE_NAME, CONSTRAINT_NAME, DELETE_RULE);
CREATE TABLE information_schema.TABLE_CONSTRAINTS (TABLE_SCHEMA, TABLE_NAME, CONSTRAINT_SCHEMA, CONSTRAINT_NAME, CONSTRAINT_TYPE, ENFORCED);
CREATE TABLE information_schema.CHECK_CONSTRAINTS (CONSTRAINT_SCHEMA, TABLE_NAME, CONSTRAINT_NAME, CHECK_CLAUSE);
CREATE TABLE information_schema.TRIGGERS (TRIGGER_SCHEMA, EVENT_OBJECT_TABLE);
SQL);
        $scope = MigrationScope::forTablePrefix('accounts', 'app_');
        foreach (AccountsMigrationProvider::migrations() as $migration) {
            foreach ($migration->statementsFor('mysql', $scope) as $sql) {
                $this->loadDdl(str_replace(chr(96), '', $sql));
            }
        }
        $this->exec("INSERT INTO information_schema.TRIGGERS VALUES ('fixture','other_roles')");
    }

    private function insert(string $table, mixed ...$values): void
    {
        $slots = implode(',', array_fill(0, count($values), '?'));
        parent::prepare("INSERT INTO information_schema.$table VALUES ('fixture',$slots)")->execute($values);
    }

    private function loadDdl(string $ddl): void
    {
        preg_match('/CREATE TABLE IF NOT EXISTS (\w+)/', $ddl, $match);
        $table = $match[1];
        $this->insert('TABLES', $table, 'BASE TABLE', 'InnoDB');
        foreach (explode("\n", $ddl) as $i => $line) {
            $line = trim($line, " \r,");
            if (preg_match('/^(\w+) ((\w+)(?:\(\d+\)| UNSIGNED)?).*? (NOT NULL|NULL)$/', $line, $m)) {
                $ascii = str_contains($line, 'ascii_bin');
                $this->insert('COLUMNS', $table, $m[1], strtolower($m[3]), strtolower($m[2]), $m[4] === 'NULL' ? 'YES' : 'NO',
                    $ascii ? 'ascii' : 'utf8mb4', $ascii ? 'ascii_bin' : 'utf8mb4_bin', sprintf('%02d', $i));
            } elseif (preg_match('/^(PRIMARY KEY|KEY \w+|CONSTRAINT \w+ UNIQUE) \((.+)\)$/', $line, $m)) {
                foreach (explode(',', $m[2]) as $position => $column) {
                    $this->insert('STATISTICS', $table, $m[1] === 'PRIMARY KEY' ? 'PRIMARY' : $m[1], $position + 1,
                        trim($column), (int) str_starts_with($m[1], 'KEY '), null);
                }
            } elseif (preg_match('/^CONSTRAINT (\w+) FOREIGN KEY \((\w+)\) REFERENCES (\w+) \((\w+)\) ON DELETE (\w+)$/', $line, $m)) {
                $this->insert('KEY_COLUMN_USAGE', $table, 'fixture', $m[1], $m[2], 'fixture', $m[3], $m[4]);
                $this->insert('REFERENTIAL_CONSTRAINTS', $table, $m[1], $m[5]);
            } elseif (preg_match('/^CONSTRAINT (\w+) CHECK \((.+)\)$/', $line, $m)) {
                $this->insert('TABLE_CONSTRAINTS', $table, 'fixture', $m[1], 'CHECK', 'YES');
                $this->insert('CHECK_CONSTRAINTS', $table, $m[1], $m[2]);
            }
        }
    }

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        ++$this->queries;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        ++$this->queries;
        $version = $this->maria ? '10.11.8-MariaDB' : '8.0.36';
        $query = strtr($query, [
            'VERSION()' => "'$version'",
            '@@SESSION.foreign_key_checks' => '1',
            '@@SESSION.unique_checks' => ($this->maria || $this->checksEnabled) ? '1' : '0',
            '@@SESSION.check_constraint_checks' => $this->checksEnabled ? '1' : '0',
        ]);
        return parent::query($query, $fetchMode, ...$args);
    }
}
