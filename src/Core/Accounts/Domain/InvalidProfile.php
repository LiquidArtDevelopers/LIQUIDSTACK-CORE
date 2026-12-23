<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class InvalidProfile extends \RuntimeException{public function __construct(){parent::__construct('Invalid account profile data.');}}
