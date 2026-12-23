<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class RateLimitExceeded extends \RuntimeException
{
    public function __construct() { parent::__construct('Account request limit exceeded.'); }
}
