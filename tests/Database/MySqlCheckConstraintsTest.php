<?php

declare(strict_types=1);

use App\Core\Database\MySqlCheckConstraints;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MySqlCheckConstraintsTest extends TestCase
{
    #[DataProvider('serverVersions')]
    public function testChoosesMetadataFromTheQueryServerBehindRouter(
        string $version,
        bool $maria
    ): void {
        $pdo = $this->routedConnection($version);
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->with(['items'])->willReturn(true);
        $statement->method('fetchAll')->willReturn([[
            'TABLE_NAME' => 'items',
            'CHECK_CLAUSE' => 'quantity > 0',
            'ENFORCED' => 'YES',
        ]]);
        $pdo->expects(self::once())->method('prepare')->with(self::callback(
            static function (string $sql) use ($maria): bool {
                self::assertSame($maria, str_contains($sql, '@@SESSION.check_constraint_checks'));
                self::assertSame($maria, str_contains($sql, 'c.TABLE_NAME=t.TABLE_NAME'));
                self::assertSame(!$maria, str_contains($sql, 't.ENFORCED'));

                return true;
            }
        ))->willReturn($statement);

        self::assertTrue(MySqlCheckConstraints::match($pdo, ['items' => ['quantity > 0']]));
    }

    public static function serverVersions(): iterable
    {
        yield 'MariaDB' => ['11.4.13-MariaDB-deb11-log', true];
        yield 'MySQL' => ['8.0.36', false];
    }

    public function testRouterCannotUpgradeUnsupportedCheckMetadata(): void
    {
        $pdo = $this->routedConnection('10.4.17-MariaDB');
        $pdo->expects(self::never())->method('prepare');

        self::assertFalse(MySqlCheckConstraints::match($pdo, ['items' => ['quantity > 0']]));
    }

    private function routedConnection(string $version): PDO
    {
        $result = $this->createStub(PDOStatement::class);
        $result->method('fetchColumn')->willReturn($version);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->willReturn('8.4.10-router');
        $pdo->expects(self::once())->method('query')->with('SELECT VERSION()')->willReturn($result);

        return $pdo;
    }
}
