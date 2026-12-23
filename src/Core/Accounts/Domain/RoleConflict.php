<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class RoleConflict extends \RuntimeException{public function __construct(){parent::__construct('The account or role changed, is unavailable, or is still in use.');}}
