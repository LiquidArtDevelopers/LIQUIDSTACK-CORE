<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\Domain\{AccountsPolicy,AccountsSession,ResetMessage};
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
final class AccountsSecretEnvelopeTest extends TestCase
{
    public function testKeyAndBrowserTokensAreOpaqueToJsonCastsAndExportsAndCannotSerialize():void
    {
        $key=random_bytes(32);$token='token-secret-fixture-value';$csrf='csrf-secret-fixture-value';
        $policy=new AccountsPolicy($key);
        $session=new AccountsSession($token,$csrf,new DateTimeImmutable('2030-01-01'),null);
        $message=new ResetMessage('fixture@example.invalid','Matrix',$token,new DateTimeImmutable('2030-01-01'),'en');
        foreach([$policy,$session,$message]as$value){
            foreach([json_encode($value,JSON_INVALID_UTF8_SUBSTITUTE),var_export($value,true),var_export((array)$value,true),print_r($value,true)]as$export){
                self::assertStringNotContainsString($key,$export);self::assertStringNotContainsString($token,$export);self::assertStringNotContainsString($csrf,$export);
            }
            try{serialize($value);self::fail('Secret envelope serialized.');}catch(\LogicException){}
            foreach((array)$value as$property){
                if($property instanceof \App\Core\Accounts\Security\OpaqueSecret){
                    self::assertSame([],(array)$property);
                    try{serialize($property);self::fail('Opaque secret serialized.');}catch(\LogicException){}
                }
            }
        }
        self::assertSame(hash_hmac('sha256',"sid\0fixture",$key),$policy->digest('sid','fixture'));
        self::assertSame($token,$session->token());self::assertSame($csrf,$session->csrfToken());self::assertSame($token,$message->token());
        self::assertNotSame($policy->digest('sid','fixture'),$policy->digest('action','fixture'));
        self::assertFalse(property_exists($policy,'securityKey'));
    }
}
