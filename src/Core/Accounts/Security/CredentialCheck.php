<?php
declare(strict_types=1);
namespace App\Core\Accounts\Security;
final class CredentialCheck
{
    public function __construct(public readonly bool $valid, public readonly bool $rehash = false) {}
}
