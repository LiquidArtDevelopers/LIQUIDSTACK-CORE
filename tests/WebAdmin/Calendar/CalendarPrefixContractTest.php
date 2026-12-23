<?php

declare(strict_types=1);

use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\Migrations\MySqlConstraintNames;
use App\Core\Modules\WebAdmin\WebAdminCalendarMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminFormsMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use PHPUnit\Framework\TestCase;

final class CalendarPrefixContractTest extends TestCase
{
    private const CHECKSUMS = [
        '0005_webadmin_media_quarantine' => 'd252e20d70d50e1919d2cd858017c6d63b66c35d669466b30aaec5c7826ef07d',
        '0006_webadmin_calendar' => 'e5e84a8fd1eb16160a096ed34cdf2f3f31b28d32536785460ca9c0ed9a4f4966',
        '0007_webadmin_forms' => 'f60be9e99c2e83878603df7710bb63e6758e423dee71a19b56a9d16aad0368c7',
    ];

    private static function migrations(): array
    {
        $result = [];
        foreach ([WebAdminMigrationProvider::class, WebAdminCalendarMigrationProvider::class,
            WebAdminFormsMigrationProvider::class] as $provider) {
            foreach ($provider::migrations() as $migration) {
                if (isset(self::CHECKSUMS[$migration->id()])) {
                    $result[$migration->id()] = $migration;
                }
            }
        }
        return $result;
    }

    private static function scope(int $length): MigrationScope
    {
        return MigrationScope::forTablePrefix('webadmin', str_repeat('w', $length - 1) . '_');
    }

    public function testTheHistoricContractsAndNonAffectedSqlRemainByteIdentical(): void
    {
        $migrations = self::migrations();
        self::assertSame(array_keys(self::CHECKSUMS), array_keys($migrations));
        foreach ($migrations as $id => $migration) {
            self::assertSame(self::CHECKSUMS[$id], $migration->checksum());
            foreach (['sqlite' => WebAdminConfig::MAX_TABLE_PREFIX_LENGTH, 'mysql' => 40] as $driver => $length) {
                $short = self::scope(3);
                $long = self::scope($length);
                $original = $migration->statementsFor($driver, $short);
                $quote = $driver === 'mysql' ? '`' : '"';
                self::assertSame(
                    str_replace($quote . $short->tablePrefix(), $quote . $long->tablePrefix(), $original),
                    $migration->statementsFor($driver, $long),
                    $id . ' ' . $driver
                );
            }
        }
    }

    public function testCalendarUsesNamesOnlyAtTheGeneratedIdentifierBoundary(): void
    {
        $migration = self::migrations()['0006_webadmin_calendar'];
        $canonical = WebAdminCalendarMigrationProvider::statements('mysql');
        foreach (range(40, WebAdminConfig::MAX_TABLE_PREFIX_LENGTH) as $length) {
            $scope = self::scope($length);
            $sql = $migration->statementsFor('mysql', $scope);
            $seen = [];
            foreach ($sql as $index => $statement) {
                $original = preg_replace_callback('/\{\{table:([a-z_]+)\}\}/',
                    static fn (array $ref): string => $scope->quotedTable($ref[1], 'mysql'), $canonical[$index]);
                if (!preg_match('/^CREATE TABLE IF NOT EXISTS `([a-z_]+)` \(/', $original, $table)) {
                    self::assertSame($original, $statement);
                    continue;
                }

                $suffixLength = str_contains($original, 'FOREIGN KEY(') ? 7 : 6;
                if (strlen($table[1]) + $suffixLength < 64) {
                    self::assertSame($original, $statement);
                    continue;
                }

                preg_match_all('/CONSTRAINT `([a-z_]+)` /', $statement, $symbols);
                self::assertCount(substr_count($original, 'CHECK(') + substr_count($original, 'FOREIGN KEY('), $symbols[1]);
                foreach ($symbols[1] as $symbol) {
                    self::assertStringStartsWith($scope->tablePrefix(), $symbol);
                    self::assertLessThanOrEqual(64, strlen($symbol));
                    self::assertArrayNotHasKey($symbol, $seen);
                    $seen[$symbol] = true;
                }
                $withoutSymbols = preg_replace('/CONSTRAINT `[a-z_]+` /', '', $statement);
                $restored = preg_replace('/NOT NULL, CHECK\((?=status|all_day|lock_version|action)/', 'NOT NULL CHECK(', $withoutSymbols);
                self::assertSame($original, $restored);
            }
        }
    }

    public function testConstraintNamesCannotSupplySqlOrReplaceUnrelatedIdentifiers(): void
    {
        $scope = self::scope(47);
        $resolver = new MySqlConstraintNames(aliases: ['c_mq_asset_version' => 'c_mq_version']);
        $table = 'CREATE TABLE IF NOT EXISTS {{table:c_mq_asset_version}} (id INTEGER)';
        self::assertSame($table, $resolver->render($table, $scope));
        $this->expectException(InvalidArgumentException::class);
        new MySqlConstraintNames(anonymous: ['calendar_events' => ['f_cal FOREIGN KEY(id)']]);
    }

    public function testAChangedDeclarationCannotSilentlyUseAnotherSymbol(): void
    {
        $resolver = new MySqlConstraintNames(anonymous: ['calendar_events' => ['f_cal_event']]);
        $this->expectException(InvalidArgumentException::class);
        $resolver->render('CREATE TABLE IF NOT EXISTS {{table:calendar_events}} (id INTEGER NOT NULL CHECK(id>0))',
            self::scope(47));
    }
}
