<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class InvalidLegacyImport extends \RuntimeException
{
    public function __construct(){parent::__construct('Invalid or conflicting legacy account import.');}
}
