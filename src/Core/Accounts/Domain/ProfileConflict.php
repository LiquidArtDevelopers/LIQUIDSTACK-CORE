<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class ProfileConflict extends \RuntimeException{public function __construct(){parent::__construct('The account profile revision changed.');}}
