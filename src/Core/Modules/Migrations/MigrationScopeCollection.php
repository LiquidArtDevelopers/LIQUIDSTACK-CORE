<?php

declare(strict_types=1);

namespace App\Core\Modules\Migrations;

use InvalidArgumentException;

final class MigrationScopeCollection
{
    /** @param array<string, MigrationScope> $scopes */
    private function __construct(private readonly array $scopes)
    {
    }

    /** @param array<string, string> $prefixesByModule */
    public static function fromTablePrefixes(array $prefixesByModule): self
    {
        $scopes = [];
        foreach ($prefixesByModule as $module => $prefix) {
            if (!is_string($module) || !is_string($prefix)) {
                throw new InvalidArgumentException(
                    'Los scopes de migración deben mapear módulo a prefijo.'
                );
            }
            $scope = MigrationScope::forTablePrefix($module, $prefix);
            $scopes[$scope->moduleId()] = $scope;
        }

        ksort($scopes, SORT_STRING);

        // A scope owns its entire prefix namespace, not just today's table
        // suffixes. Nested prefixes would make one module's future tables or
        // namespace inspection overlap another module's existing tables.
        $checked = [];
        foreach ($scopes as $scope) {
            foreach ($checked as $other) {
                if (
                    str_starts_with($scope->tablePrefix(), $other->tablePrefix())
                    || str_starts_with($other->tablePrefix(), $scope->tablePrefix())
                ) {
                    throw new InvalidArgumentException(sprintf(
                        'Los módulos %s y %s necesitan prefijos de tablas independientes; sus namespaces de migración se solapan.',
                        $other->moduleId(),
                        $scope->moduleId()
                    ));
                }
            }
            $checked[] = $scope;
        }

        return new self($scopes);
    }

    public function get(string $moduleId): ?MigrationScope
    {
        return $this->scopes[$moduleId] ?? null;
    }

    /** @return list<MigrationScope> */
    public function all(): array
    {
        return array_values($this->scopes);
    }
}
