<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class InvalidCsrf extends \RuntimeException
{
    public function __construct() { parent::__construct('Invalid account form session.'); }
}
