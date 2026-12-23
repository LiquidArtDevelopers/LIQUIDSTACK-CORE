<?php
declare(strict_types=1);
namespace App\Core\Forms;

final class FormDefinitionException extends \InvalidArgumentException
{
    public function __construct(private readonly string $issue = 'forms.definition_invalid') { parent::__construct($issue); }
    public function issueCode(): string { return $this->issue; }
}
