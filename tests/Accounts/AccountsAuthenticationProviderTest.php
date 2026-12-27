<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\AccountsService;
use App\Core\Accounts\Domain\{AccountsPolicy,Admission,AdmissionProvider,AuthenticationProof,AuthenticationProvider,AuthenticationUnavailable,InvalidCredentials,MailDelivery,PasswordProof,ResetMessage,VerifiedIdentity};
use App\Core\Accounts\Persistence\AccountsRepository;
use App\Core\Accounts\Security\{CredentialCheck,CredentialVerifier,LocalCredentialVerifier};
use App\Core\Accounts\Support\Clock;
use App\Core\Modules\Accounts\AccountsMigrationProvider;
use App\Core\Modules\Migrations\MigrationScope;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

final class FixtureAuthenticationProof implements AuthenticationProof {}
final class FixtureAuthenticationProvider implements AuthenticationProvider
{
    public ?VerifiedIdentity $identity=null;
    public ?\Closure $before=null;
    public string $id='external-fixture';
    public function providerId():string{return $this->id;}
    public function authenticate(#[\SensitiveParameter]AuthenticationProof $proof):?VerifiedIdentity
    {
        if($this->before!==null){($this->before)();}
        return $this->identity;
    }
}
final class AccountsAuthenticationProviderTest extends TestCase
{
    private PDO $pdo;private AccountsRepository $repo;private Clock $clock;private AdmissionProvider $admission;private MailDelivery $mail;
    private AccountsPolicy $policy;private FixtureAuthenticationProvider $provider;private AccountsService $service;private LocalCredentialVerifier $credentials;
    private const ID='11111111-1111-4111-8111-111111111111';
    private const NOW=1800000000;
    protected function setUp():void
    {
        $this->pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$this->pdo->exec('PRAGMA foreign_keys=ON');
        foreach(AccountsMigrationProvider::migrations()as$m){foreach($m->statementsFor('sqlite',MigrationScope::forTablePrefix('accounts','ls_accounts_'))as$sql){$this->pdo->exec($sql);}}
        $this->repo=new AccountsRepository($this->pdo);$this->clock=new class implements Clock{public function now():DateTimeImmutable{return new DateTimeImmutable('@1800000000');}};
        $this->admission=new class implements AdmissionProvider{public function admit(string $canonicalEmail):?Admission{throw new \LogicException('Authentication must not admit accounts.');}};
        $this->mail=new class implements MailDelivery{public function deliver(ResetMessage $message):void{throw new \LogicException('Authentication must not send mail.');}};
        $this->policy=new AccountsPolicy(str_repeat('k',32));$this->provider=new FixtureAuthenticationProvider();$this->credentials=new LocalCredentialVerifier();
        $this->service=new AccountsService($this->repo,$this->credentials,$this->admission,$this->mail,$this->policy,$this->clock,$this->provider);
    }
    private function linked(?string $hash=null):void
    {
        $grant=new Admission('external-fixture','stable-subject','Matrix',[]);
        $this->repo->provision(self::ID,'identity@example.invalid','Matrix',$hash,[],self::NOW,$grant);
        $this->provider->identity=new VerifiedIdentity('external-fixture','stable-subject',1,'identity@example.invalid');
    }
    private function authenticate():\App\Core\Accounts\Domain\AccountsSession
    {
        $pre=$this->service->beginSession('peer');
        return $this->service->authenticate($pre->token(),$pre->csrfToken(),new FixtureAuthenticationProof(),'peer');
    }
    private function authenticatedCount():int{return (int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_sessions WHERE account_id IS NOT NULL')->fetchColumn();}
    public function testExternalProofCannotSkipInformedActivation(): void
    {
        $this->linked();
        $policy = new AccountsPolicy(str_repeat('k', 32), acceptanceVersion: '2027.1');
        $this->service = new AccountsService($this->repo, $this->credentials, $this->admission, $this->mail, $policy, $this->clock, $this->provider);
        try {
            $this->authenticate();
            self::fail('The provider must not bypass acceptance.');
        } catch (InvalidCredentials) {}
        self::assertSame('pending', $this->repo->account(self::ID)['status']);
        self::assertSame(0, $this->authenticatedCount());
    }
    public function testLinkedExternalProofActivatesPendingAccountWithoutLocalHashOrPortalGrant():void
    {
        $this->linked();self::assertSame('pending',$this->repo->account(self::ID)['status']);
        $session=$this->authenticate();
        self::assertSame(self::ID,$session->principal()->id());self::assertFalse($session->principal()->hasPermission('portal'));
        self::assertSame('active',$this->repo->account(self::ID)['status']);self::assertNull($this->repo->credentialByEmail('identity@example.invalid')['password_hash']);
        self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_permissions')->fetchColumn());
        self::assertNotNull($this->service->sessionReadonly($session->token()));
        $this->provider->identity=new VerifiedIdentity('external-fixture','stable-subject');
        self::assertSame(self::ID,$this->authenticate()->principal()->id());
    }
    public function testUnmappedExternalSubjectCannotMergeByEmailOrSelectLocalUuid():void
    {
        $this->linked();
        foreach(['unmapped-subject',self::ID]as$subject){
            $this->provider->identity=new VerifiedIdentity('external-fixture',$subject,1,'identity@example.invalid');
            try{$this->authenticate();self::fail('Unmapped identity accepted.');}catch(InvalidCredentials){}
        }
        self::assertSame(0,$this->authenticatedCount());self::assertSame('pending',$this->repo->account(self::ID)['status']);self::assertSame(1,(int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_accounts')->fetchColumn());
    }
    public function testObservedEmailMismatchRejectsEvenAnExplicitlyMappedSubject():void
    {
        $this->linked();$this->provider->identity=new VerifiedIdentity('external-fixture','stable-subject',1,'other@example.invalid');
        $this->expectException(InvalidCredentials::class);$this->authenticate();
    }
    public function testProviderCannotImpersonateAnotherNamespaceOrUpgradeLocalCredential():void
    {
        $this->linked();$old=$this->repo->credentialByEmail('identity@example.invalid')['password_hash'];
        foreach([new VerifiedIdentity('another-provider','stable-subject'),new VerifiedIdentity('external-fixture','stable-subject',1,null,'fake-hash','replacement-hash')]as$identity){
            $this->provider->identity=$identity;
            try{$this->authenticate();self::fail('Provider boundary bypassed.');}catch(InvalidCredentials){}
        }
        self::assertSame($old,$this->repo->credentialByEmail('identity@example.invalid')['password_hash']);self::assertSame(0,$this->authenticatedCount());
    }
    public function testSuspensionDuringExternalVerificationPreventsSessionIssuance():void
    {
        $this->linked();$this->provider->before=function():void{$this->service->suspendAccount(self::ID);};
        try{$this->authenticate();self::fail('Suspended identity accepted.');}catch(InvalidCredentials){}
        self::assertSame('suspended',$this->repo->account(self::ID)['status']);self::assertSame(0,$this->authenticatedCount());
    }
    public function testObservedVersionRejectsResetRaceDuringExternalVerification():void
    {
        $this->linked($this->credentials->hash('OldPassword!42'));$this->repo->issueReset(self::ID,str_repeat('a',64),self::NOW,self::NOW+120);
        $this->provider->before=function():void{$this->repo->completeReset(str_repeat('a',64),$this->credentials->hash('NewPassword!42'),self::NOW);};
        try{$this->authenticate();self::fail('Stale observed version accepted.');}catch(InvalidCredentials){}
        self::assertSame(2,(int)$this->repo->account(self::ID)['auth_version']);self::assertSame(0,$this->authenticatedCount());
    }
    public function testRepositoryCasRejectsResetAfterAccountResolutionWithoutConsumingPreauth():void
    {
        $this->linked($this->credentials->hash('OldPassword!42'));$pre=$this->service->beginSession('peer');
        $preHash=$this->policy->digest('sid',$pre->token());$session=$this->repo->session($preHash);
        $session['token_hash']=str_repeat('b',64);$session['account_id']=self::ID;$session['auth_version']=1;
        $this->repo->issueReset(self::ID,str_repeat('a',64),self::NOW,self::NOW+120);
        $this->repo->completeReset(str_repeat('a',64),$this->credentials->hash('NewPassword!42'),self::NOW);
        try{$this->repo->establishAuthenticatedSession(self::ID,1,$preHash,$session,self::NOW,null,null,['provider'=>'external-fixture','subject'=>'stable-subject']);self::fail('Stale CAS accepted.');}catch(InvalidCredentials){}
        self::assertSame(0,$this->authenticatedCount());self::assertNotNull($this->service->preAuthenticationSession($pre->token()));
    }
    public function testLocalPasswordProofRetainsHashAndVersionCasDuringResetRace():void
    {
        $this->linked($this->credentials->hash('OldPassword!42'));$this->repo->issueReset(self::ID,str_repeat('a',64),self::NOW,self::NOW+120);
        $inner=$this->credentials;$repo=$this->repo;
        $verifier=new class($inner,$repo) implements CredentialVerifier{
            public function __construct(private LocalCredentialVerifier $inner,private AccountsRepository $repo){}
            public function verify(#[\SensitiveParameter]string $password,#[\SensitiveParameter]string $hash,bool $legacyBcrypt=false):CredentialCheck{
                $check=$this->inner->verify($password,$hash,$legacyBcrypt);
                if($check->valid){$this->repo->completeReset(str_repeat('a',64),$this->inner->hash('NewPassword!42'),1800000000);}
                return $check;
            }
            public function hash(#[\SensitiveParameter]string $password):string{return $this->inner->hash($password);}
            public function rehashVerified(#[\SensitiveParameter]string $password):string{return $this->inner->rehashVerified($password);}
            public function validateNewPassword(#[\SensitiveParameter]string $password):void{$this->inner->validateNewPassword($password);}
        };
        $local=new AccountsService($this->repo,$verifier,$this->admission,$this->mail,$this->policy,$this->clock);$pre=$local->beginSession('peer');
        try{$local->login($pre->token(),$pre->csrfToken(),'identity@example.invalid','OldPassword!42','peer');self::fail('Stale local proof accepted.');}catch(InvalidCredentials){}
        self::assertSame(0,$this->authenticatedCount());self::assertSame(2,(int)$this->repo->account(self::ID)['auth_version']);
    }
    public function testDefaultLocalProviderRejectsNonPasswordProofAndNullLocalHash():void
    {
        $this->linked();$local=new AccountsService($this->repo,$this->credentials,$this->admission,$this->mail,$this->policy,$this->clock);$pre=$local->beginSession('peer');
        try{$local->authenticate($pre->token(),$pre->csrfToken(),new FixtureAuthenticationProof(),'peer');self::fail('Unsupported proof accepted.');}catch(InvalidCredentials){}
        try{$local->login($pre->token(),$pre->csrfToken(),'identity@example.invalid','arbitrary-password','peer');self::fail('Null local hash accepted.');}catch(InvalidCredentials){}
        self::assertSame(0,$this->authenticatedCount());self::assertSame('pending',$this->repo->account(self::ID)['status']);
    }
    public function testProviderOutageIsNotAnInvalidCredentialOrAnAdmission():void
    {
        $this->linked();$this->provider->before=static function():void{throw new AuthenticationUnavailable();};
        $this->expectException(AuthenticationUnavailable::class);$this->authenticate();
    }
    public function testPasswordAndVerifiedIdentityEnvelopesCannotExportSecrets():void
    {
        $secrets=['fixture-secret-email@example.invalid','fixture-secret-password','fixture-secret-subject','fixture-original-hash','fixture-upgraded-hash'];
        $proof=new PasswordProof($secrets[0],$secrets[1]);$identity=new VerifiedIdentity('external-fixture',$secrets[2],1,$secrets[0],$secrets[3],$secrets[4]);
        foreach([$proof,$identity]as$value){
            foreach([json_encode($value),var_export($value,true),var_export((array)$value,true),print_r($value,true)]as$export){
                foreach($secrets as$secret){self::assertStringNotContainsString($secret,$export);}
            }
            try{serialize($value);self::fail('Authentication secret serialized.');}catch(\LogicException){}
        }
        self::assertSame($secrets[0],$proof->email());self::assertSame($secrets[1],$proof->password());self::assertSame($secrets[2],$identity->stableSubject());
    }
}
