<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class InvalidActionToken extends \RuntimeException
{
    public function __construct() { parent::__construct('Invalid or expired account action.'); }
}
