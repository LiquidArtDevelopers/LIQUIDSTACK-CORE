<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;

interface AuthenticationProvider
{
    public function providerId(): string;
    /** null means rejected proof; outages/ambiguous identities must throw. */
    public function authenticate(#[\SensitiveParameter] AuthenticationProof $proof): ?VerifiedIdentity;
}
