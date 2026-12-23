<?php

declare(strict_types=1);

namespace App\Core\Modules\Migrations;

use InvalidArgumentException;

/**
 * Identifier rendering for opted-in CREATEs. The template, columns, predicates
 * and referential actions remain the ones signed by the migration ledger.
 * This is not a general SQL rewriter and never changes a table name.
 */
final class MySqlConstraintNames
{
    private const LIMIT = 64;

    /**
     * @param array<string,string> $aliases Long named CHECK suffix => short suffix.
     * @param array<string,list<string>> $anonymous Table suffix => names in declaration order.
     */
    public function __construct(
        private readonly array $aliases = [],
        private readonly array $anonymous = []
    ) {
        $used = [];
        foreach ($this->aliases as $name => $alias) {
            self::assertIdentifier($name);
            self::assertIdentifier($alias);
            $used[] = $alias;
        }
        foreach ($this->anonymous as $suffix => $symbols) {
            self::assertIdentifier($suffix);
            if (!is_array($symbols) || !array_is_list($symbols) || $symbols === [] || count($symbols) >= 10) {
                throw new InvalidArgumentException('Invalid anonymous MySQL constraint list.');
            }
            foreach ($symbols as $symbol) {
                self::assertIdentifier($symbol);
                $used[] = $symbol;
            }
        }
        if (count($used) !== count(array_unique($used))) {
            throw new InvalidArgumentException('Duplicate MySQL constraint name.');
        }
    }

    private static function assertIdentifier(mixed $value): void
    {
        if (!is_string($value) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid MySQL constraint identifier.');
        }
    }

    public function render(string $sql, MigrationScope $scope): string
    {
        if (!preg_match('/\ACREATE TABLE IF NOT EXISTS \{\{table:([a-z][a-z0-9_]*)\}\}/D', $sql, $match)) {
            return $sql;
        }
        foreach ($this->aliases as $long => $short) {
            if (strlen($scope->tablePrefix() . $long) > self::LIMIT) {
                $sql = str_replace(
                    'CONSTRAINT {{table:' . $long . '}} CHECK ',
                    'CONSTRAINT ' . $scope->quotedTable($short, 'mysql') . ' CHECK ',
                    $sql
                );
            }
        }

        $suffix = $match[1];
        $names = $this->anonymous[$suffix] ?? [];
        if ($names === []) {
            return $sql;
        }

        // These declarations have fewer than ten CHECKs and FKs per table.
        // MariaDB 10.4 rejects generated InnoDB names at exactly 64 bytes.
        $automatic = str_contains($sql, 'FOREIGN KEY(') ? '_ibfk_1' : '_chk_1';
        if (strlen($scope->tableName($suffix) . $automatic) < self::LIMIT) {
            return $sql;
        }

        // MariaDB does not accept an inline "NOT NULL CONSTRAINT n CHECK".
        // Insert the comma to declare that same check at table level. Consume
        // only the two literal forms in the opted-in, immutable templates.
        $position = 0;
        $rendered = preg_replace_callback(
            "/'(?:''|[^'])*'(*SKIP)(*F)|(NOT NULL |, ?)(CHECK\\(|FOREIGN KEY\\()/",
            static function (array $part) use ($scope, $names, &$position): string {
                $name = $names[$position++] ?? '';
                $kind = $part[2] === 'CHECK(' ? 'c_' : 'f_';
                if (!str_starts_with($name, $kind)) {
                    throw new InvalidArgumentException('Unexpected constraint in MySQL migration template.');
                }
                return ($part[1] === 'NOT NULL ' ? 'NOT NULL, ' : ', ')
                    . 'CONSTRAINT ' . $scope->quotedTable($name, 'mysql') . ' ' . $part[2];
            },
            $sql
        );
        if ($rendered === null || $position !== count($names)) {
            throw new InvalidArgumentException('MySQL migration constraint count mismatch.');
        }

        return $rendered;
    }
}
