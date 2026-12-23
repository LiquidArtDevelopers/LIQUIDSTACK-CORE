<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class RolesUnavailable extends \RuntimeException{public function __construct(){parent::__construct('Account roles and profiles require migration 0002.');}}
