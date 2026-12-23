<?php
declare(strict_types=1);
namespace App\Core\Forms;
interface EditableFormDefinitionProviderInterface extends FormDefinitionProviderInterface
{
    public function saveCopy(string $key,string $locale,string $path,string $value,string $expectedHash): FormDefinition;
}
