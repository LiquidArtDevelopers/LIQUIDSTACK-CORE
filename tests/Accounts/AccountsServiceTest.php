<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\{AccountsService,AccountsSchemaInspector};
use App\Core\Accounts\AccountsRoleService;
use App\Core\Accounts\Domain\{AcceptanceRequired,AccountsStorageException,InvalidAdminAlias,RoleConflict};
use App\Core\Accounts\Persistence\AccountsRoleRepository;
use App\Core\Accounts\Domain\{Admission,AdmissionProvider,AdmissionAmbiguous,AdmissionUnavailable,AccountsPolicy,InvalidActionToken,InvalidCredentials,InvalidCsrf,MailDelivery,MailDeliveryFailed,ResetMessage,RateLimitExceeded};
use App\Core\Accounts\Persistence\{AccountsRepository,AccountsTableNames};
use App\Core\Accounts\Security\LocalCredentialVerifier;
use App\Core\Accounts\Support\Clock;
use App\Core\Modules\Accounts\{AccountsMigrationProvider,AccountsInitialNamespacePrecondition,AccountsMigrationPostconditionVerifier};
use App\Core\Modules\Migrations\MigrationScope;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

final class AccountsClock implements Clock
{
    public int $timestamp=1800000000;
    public function now():DateTimeImmutable{return new DateTimeImmutable('@'.$this->timestamp);}
}
final class AccountsAdmission implements AdmissionProvider
{
    public int $calls=0; public ?Admission $result=null; public ?\Throwable $failure=null;
    public function admit(string $canonicalEmail):?Admission
    {
        $this->calls++;if($this->failure){throw $this->failure;}return $this->result;
    }
}
final class AccountsMail implements MailDelivery
{
    public array $messages=[];public bool $fail=false;
    public function deliver(ResetMessage $message):void
    {
        if($this->fail){throw new \RuntimeException('Simulated transport failure.');}$this->messages[]=$message;
    }
}
final class AccountsServiceTest extends TestCase
{
    private PDO $pdo;private AccountsRepository $repo;private AccountsService $service;
    private AccountsClock $clock;private AccountsAdmission $admission;private AccountsMail $mail;private LocalCredentialVerifier $verifier;
    protected function setUp():void
    {
        $this->pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $scope=MigrationScope::forTablePrefix('accounts','ls_accounts_');
        foreach(AccountsMigrationProvider::migrations()as$m){foreach($m->statementsFor('sqlite',$scope)as$sql){$this->pdo->exec($sql);}}
        $this->repo=new AccountsRepository($this->pdo);$this->clock=new AccountsClock();$this->admission=new AccountsAdmission();$this->mail=new AccountsMail();$this->verifier=new LocalCredentialVerifier();
        $this->service=new AccountsService($this->repo,$this->verifier,$this->admission,$this->mail,new AccountsPolicy(str_repeat('k',32),120,300,120,120),$this->clock);
    }
    private function provision(string $email='member@example.invalid',array $permissions=['portal'],?string $hash=null,bool $legacy=false):array
    {
        return $this->repo->provision('11111111-1111-4111-8111-111111111111',$email,'Matrix',$hash??$this->verifier->hash('ValidPassword!42'),$permissions,$this->clock->timestamp,null,$legacy);
    }
    private function pre():\App\Core\Accounts\Domain\AccountsSession{return $this->service->beginSession('peer');}
    private function recover(string $email='member@example.invalid'):string
    {
        $pre=$this->pre();$this->service->requestPasswordReset($pre->token(),$pre->csrfToken(),$email,'peer','eu');return end($this->mail->messages)->token();
    }
    private function reset(string $token,string $password='ChangedPassword!42'):void
    {
        $pre=$this->pre();$this->service->completePasswordReset($pre->token(),$pre->csrfToken(),$token,$password,$password,'peer');
    }
    private function snapshot():string
    {
        $data=[];foreach(AccountsTableNames::TABLES as$table){$data[$table]=$this->pdo->query('SELECT * FROM ls_accounts_'.$table.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);}return json_encode($data,JSON_THROW_ON_ERROR);
    }
    public function testFirstAccessAdmitsOnceAndNeverAuthenticatesAgainstProvider():void
    {
        $this->admission->result=new Admission('directory','application:42','Matrix',['portal']);
        $token=$this->recover(' Member@example.invalid ');
        self::assertSame(1,$this->admission->calls);self::assertTrue($this->service->resetTokenIsValid($token));
        $account=$this->repo->credentialByEmail('member@example.invalid');
        self::assertSame('pending',$account['status']);self::assertNull($account['password_hash']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',$account['id']);
        self::assertSame(['portal'],$this->repo->permissions($account['id']));
        self::assertStringNotContainsString($token,$this->snapshot());
        $this->reset($token);self::assertFalse($this->service->resetTokenIsValid($token));
        $pre=$this->pre();$session=$this->service->login($pre->token(),$pre->csrfToken(),'member@example.invalid','ChangedPassword!42','peer');
        self::assertTrue($session->isAuthenticated());self::assertTrue($session->principal()->hasPermission('portal'));
        self::assertNull($this->service->preAuthenticationSession($pre->token()));
        $this->admission->failure=new AdmissionUnavailable();
        $this->recover();self::assertSame(1,$this->admission->calls);
    }
    public function testExistingCustomerCredentialDoesNotAcquirePortalOrCallAdmission():void
    {
        $this->provision(permissions:[]);$this->admission->result=new Admission('directory','42','Matrix');
        $this->recover();self::assertSame(0,$this->admission->calls);
        $pre=$this->pre();$session=$this->service->login($pre->token(),$pre->csrfToken(),'member@example.invalid','ValidPassword!42','peer');
        self::assertFalse($session->principal()->hasPermission('portal'));
    }
    public function testManualInvitationUsesTheExistingActivationFlowWithoutAdmittingStrangers(): void
    {
        $email = 'family@example.invalid';
        $pre = $this->pre();
        $this->service->requestPasswordReset($pre->token(), $pre->csrfToken(), $email, 'peer', 'eu');
        self::assertNull($this->repo->credentialByEmail($email));
        self::assertSame([], $this->mail->messages);
        $guard = fn() => $this->pdo->inTransaction();
        $id = $this->service->invite(' Family@Example.invalid ', 'eu', ['portal'], $guard);
        $first = $this->mail->messages[0];
        self::assertSame('eu', $first->locale());
        self::assertTrue($first->isInvitation());
        self::assertSame($email, $first->email());
        self::assertSame('pending', $this->repo->account($id)['status']);
        self::assertNull($this->repo->credentialByEmail($email)['password_hash']);
        self::assertTrue($this->service->resetTokenIsValid($first->token()));
        self::assertStringNotContainsString($first->token(), $this->snapshot());
        self::assertSame($id, $this->service->invite($email, 'es', ['portal', 'extra.read'], $guard));
        $second = $this->mail->messages[1];
        self::assertSame('es', $second->locale());
        self::assertFalse($this->service->resetTokenIsValid($first->token()));
        self::assertSame(['portal'], $this->repo->permissions($id));
        $this->reset($second->token());
        self::assertFalse($this->service->resetTokenIsValid($second->token()));
        self::assertSame('active', $this->repo->account($id)['status']);
        $pre = $this->pre();
        $session = $this->service->login($pre->token(), $pre->csrfToken(), $email, 'ChangedPassword!42', 'peer');
        self::assertTrue($session->principal()->hasPermission('portal'));
        try {
            $this->service->invite($email, 'eu', ['portal'], $guard);
            self::fail('An active account must not receive an invitation.');
        } catch (\App\Core\Accounts\Domain\AdmissionConflict) {}
        self::assertCount(2, $this->mail->messages);
        $recovery = $this->recover($email);
        self::assertFalse($this->mail->messages[2]->isInvitation());
        self::assertSame(1, $this->admission->calls);
        $roles = new \App\Core\Accounts\AccountsRoleService(new \App\Core\Accounts\Persistence\AccountsRoleRepository($this->pdo), ['portal']);
        $roles->suspendAccount($id, $roles->accountRoles($id)->authVersion(), $guard);
        self::assertFalse($this->service->resetTokenIsValid($recovery));
        self::assertNull($this->service->sessionReadonly($session->token()));
    }

    public function testUndeliveredInvitationsAreRevokedAndResendsAreLimited(): void
    {
        $email = 'pending@example.invalid';
        $guard = fn() => $this->pdo->inTransaction();
        $this->mail->fail = true;
        try {
            $this->service->invite($email, 'eu', ['portal'], $guard);
            self::fail('Transport error was not reported.');
        } catch (MailDeliveryFailed) {}
        self::assertSame('pending', $this->repo->credentialByEmail($email)['status']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ls_accounts_action_tokens WHERE consumed_at IS NULL')->fetchColumn());
        $this->mail->fail = false;
        for ($i = 0; $i < 4; $i++) $this->service->invite($email, 'es', ['portal'], $guard);
        try {
            $this->service->invite($email, 'es', ['portal'], $guard);
            self::fail('Rate limit was ignored.');
        } catch (RateLimitExceeded) {}
        self::assertCount(4, $this->mail->messages);
        self::assertTrue($this->service->resetTokenIsValid($this->mail->messages[3]->token()));
        $this->clock->timestamp += 120;
        self::assertFalse($this->service->resetTokenIsValid($this->mail->messages[3]->token()));
    }

    private function invitationMode(string $version = 'terms-2027.1'): AccountsRoleService
    {
        $policy = new AccountsPolicy(str_repeat('k', 32), 120, 300, 120, 120, $version, true);
        $this->service = new AccountsService($this->repo, $this->verifier, $this->admission, $this->mail, $policy, $this->clock);
        return new AccountsRoleService(new AccountsRoleRepository($this->pdo), ['portal'], $this->clock);
    }

    private function activate(string $token, bool $checked, ?string $version): void
    {
        $pre = $this->pre();
        $this->service->completePasswordReset($pre->token(), $pre->csrfToken(), $token,
            'InitialPassword!42', 'InitialPassword!42', 'peer', $checked, $version);
    }

    public function testInvitationModePreventsAdmissionAndRequiresInformedAcceptanceEvenOnRecovery(): void
    {
        $roles = $this->invitationMode();
        $guard = fn() => $this->pdo->inTransaction();
        $email = 'family@example.invalid';
        $this->admission->result = new Admission('directory', '42', 'Fixture', ['portal']);
        $pre = $this->pre();
        $this->service->requestPasswordReset($pre->token(), $pre->csrfToken(), $email, 'peer');
        self::assertSame(0, $this->admission->calls);
        self::assertSame([], $this->mail->messages);
        self::assertNull($this->repo->credentialByEmail($email));

        $id = $this->service->invite($email, 'eu', ['portal'], $guard, ' A 4 ');
        $invitation = $this->mail->messages[0];
        self::assertSame('', $invitation->displayName());
        self::assertSame('', $this->repo->account($id)['display_name']);
        self::assertSame('A 4', $roles->account($id)['admin_alias']);
        self::assertSame('terms-2027.1', $this->service->requiredAcceptanceVersion($invitation->token()));
        self::assertNull($this->service->requiredAcceptanceVersion('invalid'));
        $token = $this->recover($email);
        self::assertFalse($this->service->resetTokenIsValid($invitation->token()));
        self::assertNull($this->service->requiredAcceptanceVersion($invitation->token()));
        self::assertSame('terms-2027.1', $this->service->requiredAcceptanceVersion($token));
        foreach ([[false, 'terms-2027.1'], [true, null], [true, 'terms-2026.1']] as [$checked, $version]) {
            try {
                $this->activate($token, $checked, $version);
                self::fail('Unchecked, missing or obsolete acceptance must not activate a pending identity.');
            } catch (AcceptanceRequired) {}
            self::assertTrue($this->service->resetTokenIsValid($token));
            $row = $roles->account($id);
            self::assertSame('pending', $row['status']);
            foreach (['accepted_at', 'accepted_version', 'last_login_at', 'password_set_at'] as $field) self::assertNull($row[$field]);
        }
        $this->clock->timestamp += 1;
        $accepted = $this->clock->timestamp;
        $this->activate($token, true, 'terms-2027.1');
        self::assertFalse($this->service->resetTokenIsValid($token));
        $row = $roles->account($id);
        self::assertSame('active', $row['status']);
        self::assertSame($accepted, $row['accepted_at']);
        self::assertSame($accepted, $row['password_set_at']);
        self::assertSame('terms-2027.1', $row['accepted_version']);
        self::assertNull($row['last_login_at']);
        self::assertSame($row, $roles->listAccounts('a 4')->items()[0]);

        $pre = $this->pre();
        try {
            $this->service->login($pre->token(), $pre->csrfToken(), $email, 'IncorrectPassword!42', 'peer');
            self::fail('Bad credentials must fail.');
        } catch (InvalidCredentials) {}
        self::assertNull($roles->account($id)['last_login_at']);
        $login = ++$this->clock->timestamp;
        $session = $this->service->login($pre->token(), $pre->csrfToken(), $email, 'InitialPassword!42', 'peer');
        self::assertSame('', $session->principal()->displayName());
        ++$this->clock->timestamp;
        self::assertNotNull($this->service->session($session->token()));
        self::assertSame($login, $roles->account($id)['last_login_at']);
        $this->service->changePassword($session->token(), $session->csrfToken(), 'InitialPassword!42', 'NewPassword!42', 'NewPassword!42', 'peer');
        self::assertSame($this->clock->timestamp, $roles->account($id)['password_set_at']);
        self::assertSame($accepted, $roles->account($id)['accepted_at']);
        $this->invitationMode('terms-2027.2');
        $recovery = $this->recover($email);
        self::assertNull($this->service->requiredAcceptanceVersion($recovery));
        ++$this->clock->timestamp;
        $this->reset($recovery);
        $row = $roles->account($id);
        self::assertSame($this->clock->timestamp, $row['password_set_at']);
        self::assertSame($accepted, $row['accepted_at']);
        self::assertSame('terms-2027.1', $row['accepted_version']);
        self::assertSame($login, $row['last_login_at']);
    }

    public function testAliasIsPrivateSearchableAndCannotChangeTheAccessGrant(): void
    {
        $roles = $this->invitationMode();
        $guard = fn() => $this->pdo->inTransaction();
        $email = 'family@example.invalid';
        foreach (["a\nb", "\0b", '<b>test</b>', str_repeat('ñ', 121), "\xFF"] as $invalid) {
            try {
                $this->service->invite($email, 'es', ['portal'], $guard, $invalid);
                self::fail('Malformed alias accepted.');
            } catch (InvalidAdminAlias) {}
        }
        self::assertNull($this->repo->credentialByEmail($email));
        self::assertSame([], $this->mail->messages);
        $id = $this->service->invite($email, 'es', ['portal'], $guard, 'X-42');
        $this->service->invite($email, 'eu', ['portal'], $guard, 'not a replacement');
        self::assertSame('X-42', $roles->account($id)['admin_alias']);
        self::assertSame(0, $roles->listAccounts('%')->total());
        try {
            $roles->setAdminAlias($id, 'Denied', 1, fn() => false);
            self::fail('Rejected guard was ignored.');
        } catch (\LogicException) {}
        try {
            $roles->setAdminAlias($id, 'Stale', 2, $guard);
            self::fail('Stale auth version was ignored.');
        } catch (RoleConflict) {}
        self::assertSame('X-42', $roles->account($id)['admin_alias']);
        $roles->setAdminAlias($id, '  A%_!  ', 1, $guard);
        self::assertSame('A%_!', $roles->listAccounts('%_!', 'pending')->items()[0]['admin_alias']);
        self::assertSame(['portal'], $this->repo->permissions($id));
        $token = $this->mail->messages[1]->token();
        self::assertTrue($this->service->resetTokenIsValid($token));
        $roles->suspendAccount($id, 1, $guard);
        self::assertNull($this->service->requiredAcceptanceVersion($token));
        $roles->resumeAccount($id, 2, $guard);
        self::assertSame('pending', $roles->account($id)['status']);
        self::assertFalse($this->service->resetTokenIsValid($token));
        $roles->setAdminAlias($id, '', 3, $guard);
        self::assertSame('', $roles->account($id)['admin_alias']);
    }

    public function testFailureWritingPasswordAlsoRollsBackAcceptanceAndTokenConsumption(): void
    {
        $roles = $this->invitationMode();
        $id = $this->service->invite('family@example.invalid', 'es', ['portal'], fn() => true);
        $token = $this->mail->messages[0]->token();
        $this->pdo->exec("CREATE TRIGGER stop_password BEFORE UPDATE ON ls_accounts_credentials BEGIN SELECT RAISE(ABORT,'fixture'); END");
        try {
            $this->activate($token, true, 'terms-2027.1');
            self::fail('Credential write should fail.');
        } catch (AccountsStorageException) {}
        $this->pdo->exec('DROP TRIGGER stop_password');
        self::assertTrue($this->service->resetTokenIsValid($token));
        self::assertSame('pending', $roles->account($id)['status']);
        self::assertNull($roles->account($id)['accepted_at']);
        self::assertNull($roles->account($id)['password_set_at']);
        $this->activate($token, true, 'terms-2027.1');
        self::assertSame('active', $roles->account($id)['status']);
    }

    public function testActivationStorageIsOptInAndRequiredBeforeSendingAnInvitation(): void
    {
        $this->pdo->exec('DROP TABLE ls_accounts_activation');
        $this->invitationMode();
        try {
            $this->service->invite('family@example.invalid', 'es', ['portal'], fn() => true);
            self::fail('An invitation which cannot be activated must not be sent.');
        } catch (AccountsStorageException) {}
        self::assertSame([], $this->mail->messages);
        self::assertNull($this->repo->credentialByEmail('family@example.invalid'));
        $this->service = new AccountsService($this->repo, $this->verifier, $this->admission, $this->mail,
            new AccountsPolicy(str_repeat('k', 32)), $this->clock);
        $this->service->invite('family@example.invalid', 'es', ['portal'], fn() => true);
        $this->reset($this->mail->messages[0]->token());
        $pre = $this->pre();
        self::assertTrue($this->service->login($pre->token(), $pre->csrfToken(), 'family@example.invalid', 'ChangedPassword!42', 'peer')->isAuthenticated());
    }
    public function testPostRejectsExpiredTokenWithoutChangingPasswordOrConsumingIt():void
    {
        $this->provision();$token=$this->recover();$before=$this->repo->credentialByEmail('member@example.invalid')['password_hash'];
        $this->clock->timestamp+=120;self::assertFalse($this->service->resetTokenIsValid($token));
        try{$this->reset($token);self::fail('Expired POST accepted.');}catch(InvalidActionToken){}
        self::assertSame($before,$this->repo->credentialByEmail('member@example.invalid')['password_hash']);
        self::assertNull($this->pdo->query('SELECT consumed_at FROM ls_accounts_action_tokens')->fetchColumn()?:null);
    }
    public function testResetIsSingleUseAndRevokesEveryAuthenticatedSession():void
    {
        $this->provision();$pre=$this->pre();$a=$this->service->login($pre->token(),$pre->csrfToken(),'member@example.invalid','ValidPassword!42','peer');
        $pre=$this->pre();$b=$this->service->login($pre->token(),$pre->csrfToken(),'member@example.invalid','ValidPassword!42','peer');
        $token=$this->recover();$this->reset($token);
        self::assertNull($this->service->session($a->token()));self::assertNull($this->service->session($b->token()));
        $newHash=$this->repo->credentialByEmail('member@example.invalid')['password_hash'];
        try{$this->reset($token,'AnotherPassword!42');self::fail('Token reused.');}catch(InvalidActionToken){}
        self::assertSame($newHash,$this->repo->credentialByEmail('member@example.invalid')['password_hash']);
    }
    public function testLegacyBcryptIsExplicitAndRehashDoesNotApplyNewComposition():void
    {
        $old=password_hash('old-password',PASSWORD_BCRYPT,['cost'=>4]);$this->provision(hash:$old,legacy:true);
        $setAt = $this->clock->timestamp++;
        $pre=$this->pre();$session=$this->service->login($pre->token(),$pre->csrfToken(),'member@example.invalid','old-password','peer');
        self::assertTrue($session->isAuthenticated());$row=$this->repo->credentialByEmail('member@example.invalid');
        self::assertSame('argon2id',password_get_info($row['password_hash'])['algoName']);self::assertSame(0,(int)$row['legacy_bcrypt']);
        self::assertTrue(password_verify('old-password',$row['password_hash']));
        self::assertSame($setAt, (int) $this->pdo->query('SELECT password_set_at FROM ls_accounts_credentials')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ls_accounts_activation')->fetchColumn());
        self::assertFalse($this->verifier->verify('old-password',$old,false)->valid);
    }
    public function testLegacyBcryptRejects72ByteAndLongerAmbiguousPrefixes():void
    {
        foreach([72,73,100]as$length){$password=str_repeat('x',$length);$hash=password_hash($password,PASSWORD_BCRYPT,['cost'=>4]);self::assertFalse($this->verifier->verify($password,$hash,true)->valid);}
        $password=str_repeat('x',71);self::assertTrue($this->verifier->verify($password,password_hash($password,PASSWORD_BCRYPT,['cost'=>4]),true)->valid);
    }
    public function testReadOnlySessionAndActionInspectionDoNotWriteAndIdleNeverExtendsAbsolute():void
    {
        $this->provision();$pre=$this->pre();$session=$this->service->login($pre->token(),$pre->csrfToken(),'member@example.invalid','ValidPassword!42','peer');
        $before=$this->snapshot();$this->clock->timestamp+=100;
        self::assertNotNull($this->service->sessionReadonly($session->token()));self::assertFalse($this->service->resetTokenIsValid(str_repeat('x',43)));self::assertSame($before,$this->snapshot());
        self::assertNotNull($this->service->session($session->token()));$this->clock->timestamp+=100;
        self::assertNotNull($this->service->session($session->token()));$this->clock->timestamp+=100;
        self::assertNull($this->service->session($session->token()));
    }
    public function testInvalidCsrfCannotCallProviderOrCreateAccount():void
    {
        $pre=$this->pre();try{$this->service->requestPasswordReset($pre->token(),str_repeat('0',64),'member@example.invalid','peer');self::fail('CSRF accepted.');}catch(InvalidCsrf){}
        self::assertSame(0,$this->admission->calls);self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_accounts')->fetchColumn());
    }
    public function testRateLimitPersistsAfterFailedLogins():void
    {
        $pre=$this->pre();for($i=0;$i<10;$i++){try{$this->service->login($pre->token(),$pre->csrfToken(),'missing@example.invalid','bad','peer');}catch(InvalidCredentials){}}
        $this->expectException(RateLimitExceeded::class);$this->service->login($pre->token(),$pre->csrfToken(),'missing@example.invalid','bad','peer');
    }
    public function testAdmissionFailureCreatesNoIdentityOrMail():void
    {
        $this->admission->failure=new AdmissionAmbiguous();$pre=$this->pre();
        try{$this->service->requestPasswordReset($pre->token(),$pre->csrfToken(),'member@example.invalid','peer');self::fail('Ambiguous admission accepted.');}catch(AdmissionAmbiguous){}
        self::assertSame([], $this->mail->messages);self::assertNull($this->repo->credentialByEmail('member@example.invalid'));
    }
    public function testFailedMailRevokesItsTokenButRetainsDurableAdmissionForRetry():void
    {
        $this->admission->result=new Admission('directory','42','Matrix');$this->mail->fail=true;
        try{$this->recover();self::fail('Transport failure hidden.');}catch(MailDeliveryFailed){}
        self::assertSame(1,(int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_action_tokens WHERE consumed_at IS NOT NULL')->fetchColumn());
        $this->mail->fail=false;$this->recover();self::assertSame(1,$this->admission->calls);self::assertCount(1,$this->mail->messages);
    }
    public function testNewRecoveryInvalidatesEarlierTokenAndLogoutIsCsrfProtected():void
    {
        $this->provision();$first=$this->recover();$second=$this->recover();self::assertFalse($this->service->resetTokenIsValid($first));self::assertTrue($this->service->resetTokenIsValid($second));
        $pre=$this->pre();$session=$this->service->login($pre->token(),$pre->csrfToken(),'member@example.invalid','ValidPassword!42','peer');
        try{$this->service->logout($session->token(),'bad');self::fail('Logout CSRF bypass.');}catch(InvalidCsrf){}
        self::assertNotNull($this->service->sessionReadonly($session->token()));
        $this->service->logout($session->token(),$session->csrfToken());self::assertNull($this->service->sessionReadonly($session->token()));
    }
    public function testSchemaContractRejectsMissingForeignKeysAndCanBeRetriedWithoutDataMutation():void
    {
        $inspector=new AccountsSchemaInspector();self::assertTrue($inspector->isReady($this->pdo));
        $scope=MigrationScope::forTablePrefix('accounts','ls_accounts_');$before=$this->snapshot();
        foreach(AccountsMigrationProvider::migrations()as$m){foreach($m->statementsFor('sqlite',$scope)as$sql){$this->pdo->exec($sql);}}
        self::assertSame($before,$this->snapshot());self::assertTrue((new AccountsMigrationPostconditionVerifier())->verify($this->pdo,$scope));
        self::assertFalse((new AccountsInitialNamespacePrecondition())->verify($this->pdo,$scope));
        $this->pdo->exec('DROP TABLE ls_accounts_permissions');$this->pdo->exec('CREATE TABLE ls_accounts_permissions(account_id TEXT NOT NULL,permission TEXT NOT NULL,PRIMARY KEY(account_id,permission))');
        self::assertFalse($inspector->isReady($this->pdo));
    }
    public function testMaximumPrefixRendersEveryMysqlIdentifierWithinLimit():void
    {
        $prefix=str_repeat('a',AccountsTableNames::MAX_PREFIX_LENGTH-1).'_';$scope=MigrationScope::forTablePrefix('accounts',$prefix);
        foreach(AccountsMigrationProvider::migrations()as$m){
            foreach($m->statementsFor('mysql',$scope)as$sql){
                preg_match_all('/'.chr(96).'([^'.chr(96).']+)'.chr(96).'/',$sql,$matches);
                foreach($matches[1]as$identifier){self::assertLessThanOrEqual(64,strlen($identifier));}
                self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS',$sql);
            }
        }
        $this->expectException(\InvalidArgumentException::class);new AccountsTableNames($this->pdo,'../bad');
    }
    public function testSessionConstraintRejectsAccountWithoutAuthVersionAndInspectorRequiresRevocationIndex():void
    {
        $account=$this->provision();
        $stmt=$this->pdo->prepare('INSERT INTO ls_accounts_sessions(token_hash,account_id,csrf_hash,auth_version,created_at,last_seen_at,idle_expires_at,absolute_expires_at) VALUES (?,?,?,NULL,1,1,2,2)');
        try{$stmt->execute([str_repeat('a',64),$account['id'],str_repeat('b',64)]);self::fail('Session CHECK accepted NULL auth version.');}catch(\PDOException){}
        self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_sessions')->fetchColumn());
        $this->pdo->exec('DROP INDEX ls_accounts_i_session_account');self::assertFalse((new AccountsSchemaInspector())->isReady($this->pdo));
    }
    public function testTrustedSuspensionRevokesSessionsAndActionsAndIsIdempotent():void
    {
        $account=$this->provision();$pre=$this->pre();$session=$this->service->login($pre->token(),$pre->csrfToken(),'member@example.invalid','ValidPassword!42','peer');$token=$this->recover();
        $before=$this->repo->credentialByEmail('member@example.invalid')['password_hash'];$this->service->suspendAccount($account['id']);
        self::assertSame('suspended',$this->repo->account($account['id'])['status']);self::assertSame(2,(int)$this->repo->account($account['id'])['auth_version']);
        self::assertNull($this->service->sessionReadonly($session->token()));self::assertFalse($this->service->resetTokenIsValid($token));
        $this->service->suspendAccount($account['id']);self::assertSame(2,(int)$this->repo->account($account['id'])['auth_version']);self::assertSame($before,$this->repo->credentialByEmail('member@example.invalid')['password_hash']);
        try{$this->reset($token);self::fail('Suspended account reset accepted.');}catch(InvalidActionToken){}
        self::assertSame(0,$this->admission->calls);
    }
}
