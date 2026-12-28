<?php
declare(strict_types=1);

use App\Core\Database\SharedPdoConnectionFactory;
use App\Core\Modules\Migrations\MigrationRegistry;
use App\Core\Modules\WebAdmin\WebAdminInitialSchemaContract;
use App\Core\WebAdmin\Calendar\CalendarMigrationVerifier;
use App\Core\WebAdmin\Calendar\CalendarDayMigrationVerifier;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Forms\FormsMigrationVerifier;

/** Explicit opt-in fixtures only. Never read project credentials or infer cleanup targets by prefix. */
final class MySqlTestDatabase
{
    private const HOST_ENV = 'LIQUIDSTACK_TEST_MYSQL_HOST';
    private const PORT_ENV = 'LIQUIDSTACK_TEST_MYSQL_PORT';
    private const DATABASE_ENV = 'LIQUIDSTACK_TEST_MYSQL_DATABASE';
    private const USERNAME_ENV = 'LIQUIDSTACK_TEST_MYSQL_USERNAME';
    private const PASSWORD_ENV = 'LIQUIDSTACK_TEST_MYSQL_PASSWORD';
    private const DATABASE_PATTERN =
        '/\Aliquidstack_core_test_[a-z0-9_]{1,32}\z/';

    private function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $database,
        private readonly string $username,
        #[\SensitiveParameter] private readonly string $password
    ) {
    }

    public static function fromProcess(): self
    {
        $values = [];
        foreach ([
            self::HOST_ENV,
            self::PORT_ENV,
            self::DATABASE_ENV,
            self::USERNAME_ENV,
            self::PASSWORD_ENV,
        ] as $name) {
            $value = getenv($name);
            if (
                !is_string($value)
                || ($name !== self::PASSWORD_ENV && $value === '')
            ) {
                throw new RuntimeException(sprintf(
                    'Required test-only environment variable %s is missing.',
                    $name
                ));
            }
            $values[$name] = $value;
        }

        $host = $values[self::HOST_ENV];
        if (
            strlen($host) > 253
            || preg_match('/\A[a-zA-Z0-9.-]+\z/', $host) !== 1
            || str_contains($host, '..')
            || trim($host, '.-') !== $host
        ) {
            throw new RuntimeException(
                'The test-only MySQL host is invalid.'
            );
        }

        $portValue = $values[self::PORT_ENV];
        if (preg_match('/\A[0-9]{1,5}\z/', $portValue) !== 1) {
            throw new RuntimeException(
                'The test-only MySQL port is invalid.'
            );
        }
        $port = (int) $portValue;
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException(
                'The test-only MySQL port is invalid.'
            );
        }

        $database = $values[self::DATABASE_ENV];
        if (
            preg_match(self::DATABASE_PATTERN, $database) !== 1
            || strlen($database) > 64
        ) {
            throw new RuntimeException(
                'The database must use the strict '
                . 'liquidstack_core_test_* test prefix.'
            );
        }

        $username = $values[self::USERNAME_ENV];
        if (strlen($username) > 128 || str_contains($username, "\0")) {
            throw new RuntimeException(
                'The test-only MySQL username is invalid.'
            );
        }

        return new self(
            $host,
            $port,
            $database,
            $username,
            $values[self::PASSWORD_ENV]
        );
    }

    public function host(): string
    {
        return $this->host;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function database(): string
    {
        return $this->database;
    }

    public function username(): string
    {
        return $this->username;
    }

    public function password(): string
    {
        return $this->password;
    }

    /** @return array<string, string|int> */
    public function __debugInfo(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'database' => $this->database,
            'username' => '[redacted]',
            'password' => '[redacted]',
        ];
    }

    /** @return list<string> */
    public static function webAdminTables(string $prefix): array
    {
        $tables = [MigrationRegistry::TABLE];
        foreach (WebAdminInitialSchemaContract::tableSuffixes() as $suffix) {
            $tables[] = $prefix . $suffix;
        }
        foreach ([
            'media_assets',
            'media_variants',
            'media_quarantines',
            'user_profiles',
            ...array_keys(CalendarMigrationVerifier::TABLES),
            ...array_keys(CalendarDayMigrationVerifier::TABLES),
            ...array_keys(FormsMigrationVerifier::TABLES),
        ] as $suffix) {
            $tables[] = $prefix . $suffix;
        }
        sort($tables, SORT_STRING);

        return $tables;
    }
}

trait MySqlTestDatabaseGuard
{
    private function connect(
        #[\SensitiveParameter] MySqlTestDatabase $configuration
    ): PDO {
        try {
            $contractNames = WebAdminConfig::SHARED_DATABASE_ENV;
            $connection = (new SharedPdoConnectionFactory([
                $contractNames[0] => $configuration->host()
                    . ':' . $configuration->port(),
                $contractNames[1] => $configuration->username(),
                $contractNames[2] => $configuration->password(),
                $contractNames[3] => $configuration->database(),
            ]))->connect();
            self::assertSame(
                'mysql',
                $connection->getAttribute(PDO::ATTR_DRIVER_NAME)
            );

            return $connection;
        } catch (Throwable) {
            self::fail(
                'Could not connect to the isolated MySQL/MariaDB test DB.'
            );
        }
    }

    private function assertSelectedDatabase(
        PDO $connection,
        string $expectedDatabase
    ): void {
        self::assertSame(
            $expectedDatabase,
            $connection->query('SELECT DATABASE()')->fetchColumn(),
            'The connection must remain scoped to the guarded test DB.'
        );
    }

    private function acquireGuardLock(
        PDO $connection,
        string $database
    ): string {
        $lockName = 'liquidstack:test:mysql:'
            . substr(hash('sha256', $database), 0, 40);
        $statement = $connection->prepare(
            'SELECT GET_LOCK(:lock_name, 0)'
        );
        self::assertNotFalse($statement);
        self::assertTrue($statement->execute(['lock_name' => $lockName]));
        self::assertSame(
            '1',
            (string) $statement->fetchColumn(),
            'Another integration run already owns this test DB.'
        );

        return $lockName;
    }

    private function releaseGuardLock(
        PDO $connection,
        string $lockName
    ): void {
        $statement = $connection->prepare(
            'SELECT RELEASE_LOCK(:lock_name)'
        );
        if (
            $statement === false
            || !$statement->execute(['lock_name' => $lockName])
            || (string) $statement->fetchColumn() !== '1'
        ) {
            throw new RuntimeException(
                'The MySQL integration guard lock could not be released.'
            );
        }
    }

    private function assertDatabaseIsEmpty(
        PDO $connection,
        string $database
    ): void {
        $queries = [
            'tables' => [
                'SELECT COUNT(*) FROM information_schema.tables '
                    . 'WHERE table_schema = :schema',
                'schema',
            ],
            'routines' => [
                'SELECT COUNT(*) FROM information_schema.routines '
                    . 'WHERE routine_schema = :schema',
                'schema',
            ],
            'triggers' => [
                'SELECT COUNT(*) FROM information_schema.triggers '
                    . 'WHERE trigger_schema = :schema',
                'schema',
            ],
            'events' => [
                'SELECT COUNT(*) FROM information_schema.events '
                    . 'WHERE event_schema = :schema',
                'schema',
            ],
        ];
        foreach ($queries as $kind => [$sql, $parameter]) {
            $statement = $connection->prepare($sql);
            self::assertNotFalse($statement);
            self::assertTrue($statement->execute([$parameter => $database]));
            self::assertSame(
                0,
                (int) $statement->fetchColumn(),
                sprintf(
                    'The isolated test DB must contain zero %s before use.',
                    $kind
                )
            );
        }
    }

    /** @return list<string> */
    private function tableNames(PDO $connection, string $database): array
    {
        $statement = $connection->prepare(
            'SELECT table_name FROM information_schema.tables '
            . 'WHERE table_schema = :schema ORDER BY table_name'
        );
        if ($statement === false || !$statement->execute([
            'schema' => $database,
        ])) {
            throw new RuntimeException(
                'The isolated test DB could not be inspected.'
            );
        }

        $tables = array_values(array_map(
            'strval',
            $statement->fetchAll(PDO::FETCH_COLUMN)
        ));
        sort($tables, SORT_STRING);

        return $tables;
    }

    private function dropOnlyExpectedTables(
        PDO $connection,
        string $database,
        array $expected
    ): void {
        $this->assertSelectedDatabase($connection, $database);
        $present = $this->tableNames($connection, $database);
        $targets = array_values(array_intersect($expected, $present));

        if ($targets !== []) {
            if ($connection->exec(
                'SET SESSION FOREIGN_KEY_CHECKS = 0'
            ) === false) {
                throw new RuntimeException(
                    'Could not prepare isolated-table cleanup.'
                );
            }
            try {
                foreach ($targets as $table) {
                    $sql = 'DROP TABLE IF EXISTS '
                        . $this->quoteIdentifier($database)
                        . '.' . $this->quoteIdentifier($table);
                    if ($connection->exec($sql) === false) {
                        throw new RuntimeException(
                            'An isolated integration table was not removed.'
                        );
                    }
                }
            } finally {
                if ($connection->exec(
                    'SET SESSION FOREIGN_KEY_CHECKS = 1'
                ) === false) {
                    throw new RuntimeException(
                        'Could not restore foreign-key checks after cleanup.'
                    );
                }
            }
        }

        if ($this->tableNames($connection, $database) !== []) {
            throw new RuntimeException(
                'The isolated integration tables were not fully removed.'
            );
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        if (preg_match('/\A[a-z0-9_]+\z/', $identifier) !== 1) {
            throw new RuntimeException(
                'Unsafe MySQL integration identifier rejected.'
            );
        }

        return '`' . $identifier . '`';
    }
}
