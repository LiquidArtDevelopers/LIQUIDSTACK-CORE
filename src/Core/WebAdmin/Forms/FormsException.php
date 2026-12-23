<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms;

final class FormsException extends \RuntimeException
{
    public function __construct(private readonly string $codeName, private readonly array $errors = []) { parent::__construct($codeName); }
    public function errorCode(): string { return $this->codeName; }
    public function fieldErrors(): array { return $this->errors; }
}
