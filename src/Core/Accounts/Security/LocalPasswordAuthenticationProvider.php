<?php
declare(strict_types=1);
namespace App\Core\Accounts\Security;
use App\Core\Accounts\AccountsService;
use App\Core\Accounts\Domain\{AuthenticationProof,AuthenticationProvider,PasswordProof,VerifiedIdentity};
use App\Core\Accounts\Persistence\AccountsRepository;

/** Local password strategy. The session issuer does not inspect password hashes. */
final class LocalPasswordAuthenticationProvider implements AuthenticationProvider
{
    public const ID='local-password';
    private const DUMMY_HASH='$argon2id$v=19$m=19456,t=2,p=1$MENFcENpNFlBbHpJUmJaZA$pEnKgrQtnpNck5nSoJkuX4N++oDMbS0N1B0ogBsVpkE';
    public function __construct(private readonly AccountsRepository $repository,private readonly CredentialVerifier $credentials){}
    public function providerId(): string { return self::ID; }
    public function authenticate(#[\SensitiveParameter] AuthenticationProof $proof): ?VerifiedIdentity
    {
        if(!$proof instanceof PasswordProof){return null;}
        $email=AccountsService::canonicalEmail($proof->email());
        $account=$email===null?null:$this->repository->credentialByEmail($email);
        $hash=is_string($account['password_hash']??null)?$account['password_hash']:self::DUMMY_HASH;
        $check=$this->credentials->verify($proof->password(),$hash,(int)($account['legacy_bcrypt']??0)===1);
        if(!$account||$account['status']!=='active'||$account['password_hash']===null||!$check->valid){return null;}
        return new VerifiedIdentity(
            self::ID,$account['id'],(int)$account['auth_version'],$account['email_canonical'],$hash,
            $check->rehash?$this->credentials->rehashVerified($proof->password()):null
        );
    }
}
