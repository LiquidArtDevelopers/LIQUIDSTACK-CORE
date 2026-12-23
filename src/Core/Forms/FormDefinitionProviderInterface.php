<?php
declare(strict_types=1);
namespace App\Core\Forms;
interface FormDefinitionProviderInterface
{
    public function get(string $key): ?FormDefinition;
    /** @return list<FormDefinition> */
    public function all(): array;
    public function owns(string $key): bool;
    /** code or admin; an unknown key has no owner. */
    public function owner(string $key): string;
}
