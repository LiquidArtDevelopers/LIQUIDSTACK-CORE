<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\{AccountsService,AccountsRoleService,AccountsProfileStore,RoleSchemaInspector};
use App\Core\Accounts\Domain\{Admission,AdmissionProvider,AccountsPolicy,AccountRoleState,AccountsStorageException,InvalidRole,RoleConflict,RolesUnavailable,InvalidProfile,ProfileConflict,MailDelivery,ResetMessage};
use App\Core\Accounts\Persistence\{AccountsRepository,AccountsRoleRepository,AccountsProfileRepository,AccountsTableNames};
use App\Core\Accounts\Security\LocalCredentialVerifier;
use App\Core\Accounts\Support\Clock;
use App\Core\Modules\Accounts\{AccountsMigrationProvider,AccountsRolesMigrationProvider,AccountsRolesMigrationPostconditionVerifier};
use App\Core\Modules\Migrations\MigrationScope;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

final class AccountsRolesAndProfilesTest extends TestCase
{
    private PDO $pdo;private AccountsRepository $repo;private AccountsRoleService $roles;private AccountsProfileStore $profiles;private AccountsService $service;private Clock $clock;private LocalCredentialVerifier $credentials;
    private const ID='11111111-1111-4111-8111-111111111111';private const OTHER='22222222-2222-4222-8222-222222222222';private const NOW=1800000000;
    protected function setUp():void
    {
        $this->pdo=$this->database();$this->migrate($this->pdo);
        $this->clock=new class implements Clock{public function now():DateTimeImmutable{return new DateTimeImmutable('@1800000000');}};
        $this->repo=new AccountsRepository($this->pdo);$this->credentials=new LocalCredentialVerifier();
        $this->roles=new AccountsRoleService(new AccountsRoleRepository($this->pdo),['portal','documents','communications'],$this->clock);
        $this->profiles=new AccountsProfileStore(new AccountsProfileRepository($this->pdo),$this->clock);
        $admission=new class implements AdmissionProvider{public function admit(string $canonicalEmail):?Admission{return null;}};
        $mail=new class implements MailDelivery{public function deliver(ResetMessage $message):void{}};
        $this->service=new AccountsService($this->repo,$this->credentials,$admission,$mail,new AccountsPolicy(str_repeat('k',32)),$this->clock);
    }
    private function database():PDO{$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$pdo->exec('PRAGMA foreign_keys=ON');return $pdo;}
    private function migrate(PDO $pdo,bool $baseOnly=false):void
    {
        foreach(AccountsMigrationProvider::migrations()as$m){
            if($baseOnly&&$m->id()!==AccountsMigrationProvider::ID){continue;}
            foreach($m->statementsFor('sqlite',MigrationScope::forTablePrefix('accounts','ls_accounts_'))as$sql){$pdo->exec($sql);}
        }
    }
    private function user(string $id=self::ID,string $email='member@example.invalid',array $direct=[],bool $password=true,?Admission $admission=null):array
    {
        return $this->repo->provision($id,$email,'Matrix',$password?$this->credentials->hash('ValidPassword!42'):null,$direct,self::NOW,$admission);
    }
    private function login():\App\Core\Accounts\Domain\AccountsSession{$pre=$this->service->beginSession('peer');return $this->service->login($pre->token(),$pre->csrfToken(),'member@example.invalid','ValidPassword!42','peer');}
    private function token():string{$token=str_repeat('a',43);$this->repo->issueReset(self::ID,hash_hmac('sha256',"action\0".$token,str_repeat('k',32)),self::NOW,self::NOW+120);return $token;}
    public function testAdmissionOmissionGrantsNothingAndDoesNotHardcodeAnyRole():void
    {
        $grant=new Admission('directory','1','Matrix');self::assertSame([],$grant->permissions());self::assertSame([],$grant->roles());
        $this->user(password:false,admission:$grant);self::assertSame([],$this->repo->permissions(self::ID));self::assertSame([],$this->repo->roleCodes(self::ID));
    }
    public function testProvisionCopiesExplicitRolesAtomicallyAndPrincipalCombinesDirectAndRolePermissions():void
    {
        $this->roles->createRole('member','Member',['portal','documents']);
        $this->user(direct:['communications'],admission:new Admission('directory','1','Matrix',[],['member']));
        self::assertSame(['member'],$this->repo->roleCodes(self::ID));self::assertSame(['communications','documents','portal'],$this->repo->permissions(self::ID));
        $principal=$this->login()->principal();self::assertTrue($principal->hasRole('member'));self::assertTrue($principal->hasPermission('documents'));self::assertSame(1,$this->roles->role('member')->usageCount());
    }
    public function testUnknownAdmissionRoleRollsBackEveryNewAccountRow():void
    {
        try{$this->user(admission:new Admission('directory','1','Matrix',[],['unknown']));self::fail('Unknown admission role accepted.');}catch(RoleConflict){}
        foreach(['accounts','credentials','external_links','permissions','account_roles']as$table){self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_'.$table)->fetchColumn());}
    }
    public function testRoleUpdateUsesRevisionCasAndRevokesAffectedSessionsAndActions():void
    {
        $this->roles->createRole('member','Member',['portal']);$this->user(direct:['communications']);
        $state=$this->roles->assignRoles(self::ID,['member'],1);self::assertSame(2,$state->authVersion());
        $session=$this->login();$token=$this->token();$role=$this->roles->updateRole('member',1,'Updated member',['documents']);
        self::assertSame(2,$role->revision());self::assertSame(3,$this->roles->accountRoles(self::ID)->authVersion());self::assertNull($this->service->sessionReadonly($session->token()));self::assertFalse($this->service->resetTokenIsValid($token));
        self::assertSame(['communications','documents'],$this->roles->accountRoles(self::ID)->effectivePermissions());
        try{$this->roles->updateRole('member',1,'Stale',['portal']);self::fail('Stale role revision accepted.');}catch(RoleConflict){}
        self::assertSame(['documents'],$this->roles->role('member')->permissions());self::assertSame(3,$this->roles->accountRoles(self::ID)->authVersion());
    }
    public function testAssignmentsAndDirectPermissionsUseAccountCasAndUnchangedWritesAreIdempotent():void
    {
        $this->roles->createRole('member','Member',['documents']);$this->user(direct:['portal']);
        $state=$this->roles->assignRoles(self::ID,['member'],1);self::assertSame(['portal'],$state->directPermissions());self::assertSame(['documents','portal'],$state->effectivePermissions());
        self::assertSame(2,$this->roles->assignRoles(self::ID,['member'],2)->authVersion());
        try{$this->roles->assignRoles(self::ID,[],1);self::fail('Stale assignment accepted.');}catch(RoleConflict){}
        $session=$this->login();$token=$this->token();$state=$this->roles->setDirectPermissions(self::ID,[],2);
        self::assertSame(3,$state->authVersion());self::assertSame(['documents'],$state->effectivePermissions());self::assertSame([],$state->directPermissions());self::assertNull($this->service->sessionReadonly($session->token()));self::assertFalse($this->service->resetTokenIsValid($token));
    }
    public function testAssignedRoleCannotBeDeletedAndEmptyRoleCanBeDeletedWithCas():void
    {
        $this->roles->createRole('member','Member',['portal']);$this->user();$this->roles->assignRoles(self::ID,['member'],1);
        try{$this->roles->deleteRole('member',1);self::fail('Assigned role deleted.');}catch(RoleConflict){}
        self::assertSame(1,$this->roles->role('member')->usageCount());$this->roles->assignRoles(self::ID,[],2);$this->roles->deleteRole('member',1);self::assertNull($this->roles->role('member'));
    }
    public function testRoleCatalogueRejectsUnknownAndWebAdminCapabilities():void
    {
        foreach([['unknown'],['webadmin.access']]as$permissions){try{$this->roles->createRole('member','Member',$permissions);self::fail('Undeclared permission accepted.');}catch(InvalidRole){}}
        try{new AccountsRoleService(new AccountsRoleRepository($this->pdo),['webadmin.users.invite']);self::fail('Admin catalogue accepted.');}catch(InvalidRole){}
        foreach(['   ',"\u{00A0}"]as$label){try{$this->roles->createRole('blank',$label,[]);self::fail('Blank role label accepted.');}catch(InvalidRole){}}
        self::assertSame([],$this->roles->roles());self::assertSame(['communications','documents','portal'],$this->roles->knownPermissions());
    }
    public function testOperatorGuardRunsInsideTheSameNativeTransactionAndDenialDoesNotWrite():void
    {
        $called=0;$guard=function()use(&$called):void{$called++;self::assertTrue($this->pdo->inTransaction());self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_roles')->fetchColumn());};
        $this->roles->createRole('member','Member',['portal'],$guard);self::assertSame(1,$called);
        try{$this->roles->createRole('other','Other',[],static fn():bool=>false);self::fail('Denied guard accepted.');}catch(\LogicException){}
        self::assertCount(1,$this->roles->roles());self::assertFalse($this->pdo->inTransaction());
        $this->pdo->beginTransaction();try{$this->roles->createRole('nested','Nested',[]);self::fail('Caller transaction adopted.');}catch(AccountsStorageException){}
        self::assertTrue($this->pdo->inTransaction());$this->pdo->rollBack();
    }
    public function testRoleDmlFailureRollsBackRevisionPermissionsAndRevocation():void
    {
        $this->roles->createRole('member','Member',['portal']);$this->user();$this->roles->assignRoles(self::ID,['member'],1);$session=$this->login();$token=$this->token();
        $this->pdo->exec("CREATE TRIGGER qa_role_abort BEFORE INSERT ON ls_accounts_role_permissions WHEN NEW.permission='documents' BEGIN SELECT RAISE(ABORT,'simulated'); END");
        try{$this->roles->updateRole('member',1,'Changed',['documents']);self::fail('DML failure ignored.');}catch(AccountsStorageException){}
        self::assertSame(1,$this->roles->role('member')->revision());self::assertSame(['portal'],$this->roles->role('member')->permissions());self::assertSame(2,$this->roles->accountRoles(self::ID)->authVersion());self::assertNotNull($this->service->sessionReadonly($session->token()));self::assertTrue($this->service->resetTokenIsValid($token));
    }
    public function testSuspendAndResumeRequireCasAndNeverActivateUnprovedNullPassword():void
    {
        $this->user();$session=$this->login();$token=$this->token();$state=$this->roles->suspendAccount(self::ID,1);
        self::assertSame(2,$state->authVersion());self::assertSame('suspended',$this->roles->account(self::ID)['status']);self::assertNull($this->service->sessionReadonly($session->token()));self::assertFalse($this->service->resetTokenIsValid($token));
        try{$this->roles->resumeAccount(self::ID,1);self::fail('Stale resume accepted.');}catch(RoleConflict){}
        self::assertSame(3,$this->roles->resumeAccount(self::ID,2)->authVersion());self::assertSame('active',$this->roles->account(self::ID)['status']);
        $this->user(self::OTHER,'pending@example.invalid',[],false);$this->roles->suspendAccount(self::OTHER,1);$this->roles->resumeAccount(self::OTHER,2);self::assertSame('pending',$this->roles->account(self::OTHER)['status']);
    }
    public function testDeletionRemovesTheSuspendedIdentityAndItsHistoryButKeepsSharedGrants(): void
    {
        $this->roles->createRole('member', 'Member', ['portal']);
        $this->user(direct: ['documents'], password: false, admission: new Admission('directory', '1', 'Matrix', [], ['member']));
        $this->user(self::OTHER, 'other@example.invalid', ['communications'], false, new Admission('directory', '2', 'Other', [], ['member']));
        $this->profiles->put(self::ID, 'project.member', ['reference' => 'A'], 0);
        $this->profiles->put(self::OTHER, 'project.member', ['reference' => 'B'], 0);
        $this->roles->setAdminAlias(self::ID, 'Old alias', 1);
        $this->roles->setAdminAlias(self::OTHER, 'Kept alias', 1);
        $hash = str_repeat('b', 64);
        self::assertTrue($this->repo->issueReset(self::ID, $hash, self::NOW, self::NOW + 120));
        $this->repo->completeReset($hash, $this->credentials->hash('ValidPassword!42'), self::NOW, 'v1', 'v1');
        $session = $this->login();
        $token = $this->token();
        $guest = $this->service->beginSession('guest');
        $version = $this->roles->suspendAccount(self::ID, 2)->authVersion();
        self::assertSame('v1', $this->roles->account(self::ID)['accepted_version']);
        $other = $this->roles->account(self::OTHER);
        $tables = ['credentials', 'external_links', 'permissions', 'account_roles', 'profiles', 'activation', 'sessions', 'action_tokens'];
        $count = function (string $table): int {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM ls_accounts_$table WHERE account_id=?");
            $stmt->execute([self::ID]);
            return (int) $stmt->fetchColumn();
        };
        foreach ($tables as $table) self::assertGreaterThan(0, $count($table), $table);

        $this->roles->deleteAccount(self::ID, $version, ' MEMBER@EXAMPLE.INVALID ', static fn() => true);

        self::assertNull($this->roles->account(self::ID));
        foreach ($tables as $table) self::assertSame(0, $count($table), $table);
        self::assertNull($this->service->sessionReadonly($session->token()));
        self::assertFalse($this->service->resetTokenIsValid($token));
        self::assertNotNull($this->service->preAuthenticationSession($guest->token()));
        self::assertSame($other, $this->roles->account(self::OTHER));
        self::assertSame(['reference' => 'B'], $this->profiles->get(self::OTHER, 'project.member')->data());
        self::assertSame(self::OTHER, $this->repo->accountByExternalIdentity('directory', '2')['id']);
        self::assertSame(['communications', 'portal'], $this->repo->permissions(self::OTHER));
        self::assertSame(1, $this->roles->role('member')->usageCount());
    }

    public function testSuspendedInvitationCanBeDeletedAndReissuedWithoutInheritingAccess(): void
    {
        $allow = static fn() => true;
        $email = 'invite@example.invalid';
        $id = $this->service->invite($email, 'es', ['portal', 'documents'], $allow, 'Old alias');
        $version = $this->roles->suspendAccount($id, 1)->authVersion();
        $this->roles->deleteAccount($id, $version, $email, $allow);
        self::assertSame(0, $this->roles->listAccounts('Old alias')->total());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ls_accounts_action_tokens')->fetchColumn());

        $newId = $this->service->invite($email, 'eu', ['portal'], $allow);
        self::assertNotSame($id, $newId);
        self::assertSame('pending', $this->roles->account($newId)['status']);
        self::assertSame('', $this->roles->account($newId)['admin_alias']);
        self::assertSame(['portal'], $this->repo->permissions($newId));
        $this->expectException(RoleConflict::class);
        $this->roles->deleteAccount($id, $version, $email, $allow);
    }

    public function testDeletionRequiresSuspensionCurrentVersionAndMatchingEmail(): void
    {
        $email = 'member@example.invalid';
        $this->user();
        $this->user(self::OTHER, 'other@example.invalid', password: false);
        $reject = function (string $id, int $version, string $address): void {
            $before = $this->roles->account($id);
            try {
                $this->roles->deleteAccount($id, $version, $address, static fn() => true);
                self::fail('Deletion should have failed.');
            } catch (RoleConflict) {
                self::assertSame($before, $this->roles->account($id));
            }
        };
        $reject(self::ID, 1, $email);
        $reject(self::OTHER, 1, 'other@example.invalid');
        $version = $this->roles->suspendAccount(self::ID, 1)->authVersion();
        $reject(self::ID, 1, $email);
        $reject(self::ID, $version, 'other@example.invalid');
        $reject(self::ID, $version, '');
        $this->roles->resumeAccount(self::ID, $version);
        $reject(self::ID, $version, $email);
    }

    public function testDeletionRechecksOperatorInTransactionAndRollsBackOnDenial(): void
    {
        $this->user(direct: ['portal'], password: false);
        $version = $this->roles->suspendAccount(self::ID, 1)->authVersion();
        $email = 'member@example.invalid';
        $called = 0;
        try {
            $this->roles->deleteAccount(self::ID, $version, $email, function () use (&$called): bool {
                ++$called;
                self::assertTrue($this->pdo->inTransaction());
                $this->pdo->exec("UPDATE ls_accounts_accounts SET display_name='Not committed'");
                return false;
            });
            self::fail('Denied operator deleted an account.');
        } catch (\LogicException) {
            self::assertSame(1, $called);
        }
        self::assertFalse($this->pdo->inTransaction());
        self::assertSame('suspended', $this->roles->account(self::ID)['status']);
        self::assertSame('Matrix', $this->roles->account(self::ID)['display_name']);
    }

    public function testDeletionRejectsAnUnexpectedTriggerEvenWhenItDoesNotRaiseAnError(): void
    {
        $this->user(direct: ['portal'], password: false);
        $version = $this->roles->suspendAccount(self::ID, 1)->authVersion();
        $this->pdo->exec("CREATE TRIGGER qa_trigger AFTER DELETE ON ls_accounts_accounts BEGIN SELECT 1; END");
        try {
            $this->roles->deleteAccount(self::ID, $version, 'member@example.invalid', static fn() => true);
            self::fail('Unexpected trigger ignored.');
        } catch (AccountsStorageException) {
            self::assertFalse($this->pdo->inTransaction());
            self::assertSame('suspended', $this->repo->account(self::ID)['status']);
            self::assertSame('portal', $this->pdo->query('SELECT permission FROM ls_accounts_permissions')->fetchColumn());
        }
    }

    public function testDeletionFailsClosedWhenForeignKeysAreDisabled(): void
    {
        $this->user(password: false);
        $version = $this->roles->suspendAccount(self::ID, 1)->authVersion();
        $this->pdo->exec('PRAGMA foreign_keys=OFF');
        try {
            $this->roles->deleteAccount(self::ID, $version, 'member@example.invalid', static fn() => true);
            self::fail('Deletion without cascading constraints accepted.');
        } catch (AccountsStorageException) {
            self::assertSame('suspended', $this->repo->account(self::ID)['status']);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['accounts(id)'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['credentials(account_id)'])]
    public function testDeletionNeverCascadesIntoConsumerTables(string $target): void
    {
        $this->user(password: false);
        $version = $this->roles->suspendAccount(self::ID, 1)->authVersion();
        $this->pdo->exec("CREATE TABLE project_orders (buyer TEXT REFERENCES ls_accounts_$target ON DELETE CASCADE)");
        $this->pdo->prepare('INSERT INTO project_orders VALUES (?)')->execute([self::ID]);
        try {
            $this->roles->deleteAccount(self::ID, $version, 'member@example.invalid', static fn() => true);
            self::fail('Deletion affected a consumer table.');
        } catch (AccountsStorageException) {
            self::assertSame('suspended', $this->roles->account(self::ID)['status']);
            self::assertSame(self::ID, $this->pdo->query('SELECT buyer FROM project_orders')->fetchColumn());
        }
    }

    public function testDeletionHonoursACustomPrefixWithoutTheOptionalActivationTable(): void
    {
        $this->user(password: false);
        $this->roles->suspendAccount(self::ID, 1);
        $prefix = 'partner_accounts_';
        $scope = MigrationScope::forTablePrefix('accounts', $prefix);
        foreach (AccountsMigrationProvider::migrations() as $migration) {
            if ($migration->id() === \App\Core\Modules\Accounts\AccountsActivationMigrationProvider::ID) break;
            foreach ($migration->statementsFor('sqlite', $scope) as $sql) $this->pdo->exec($sql);
        }
        $repository = new AccountsRepository($this->pdo, $prefix);
        $roles = new AccountsRoleService(new AccountsRoleRepository($this->pdo, $prefix), ['portal'], $this->clock);
        $repository->provision(self::ID, 'member@example.invalid', 'Partner', null, ['portal'], self::NOW);
        $version = $roles->suspendAccount(self::ID, 1)->authVersion();
        $roles->deleteAccount(self::ID, $version, 'member@example.invalid', static fn() => true);
        self::assertNull($roles->account(self::ID));
        self::assertSame('suspended', $this->roles->account(self::ID)['status']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM partner_accounts_permissions')->fetchColumn());
    }

    public function testAdministrativeListingIsPagedSearchableAndNeverContainsCredentialHashes():void
    {
        $this->user();$this->user(self::OTHER,'other@example.invalid',[],false);
        $page=$this->roles->listAccounts('', '',1,1);self::assertSame(2,$page->total());self::assertCount(1,$page->items());self::assertSame(1,$page->page());self::assertSame(1,$page->perPage());
        self::assertArrayNotHasKey('password_hash',$page->items()[0]);self::assertSame(1,$this->roles->listAccounts('member@','active')->total());self::assertSame(1,$this->roles->listAccounts('','pending')->total());self::assertSame(0,$this->roles->listAccounts('%')->total());
    }
    public function testStandaloneDistributionUsesOnlyAccountProfilesAndPreservesTheChosenLanguage(): void
    {
        $this->user(password: false);
        $categories = new \App\Core\Accounts\AccountsCategories(new AccountsProfileRepository($this->pdo), ['Grupo A']);
        $directory = static fn() => $categories->directory([self::ID]);
        $guard = function (): void { self::assertTrue($this->pdo->inTransaction()); };
        self::assertNull($directory()['catalog_revision']);
        $categories->replace(self::ID, [], 'Teatro', 0, $guard, 'eu');
        $entry = $directory()['accounts'][self::ID];
        self::assertSame('eu', $entry['locale']);
        $key = array_search('Teatro', $directory()['labels'], true);
        self::assertIsString($key);
        self::assertSame([$key], $entry['selected']);
        $membership = $categories->memberships(self::ID)[$key];
        $categories->replace(self::ID, [], '', $entry['revision'], $guard);
        self::assertSame(['Grupo A'], array_values($directory()['labels']));
        self::assertSame([], $categories->memberships(self::ID));
        $inactive = $directory()['accounts'][self::ID];
        self::assertSame('eu', $inactive['locale']);
        $categories->replace(self::ID, [], 'Teatro', $inactive['revision'], $guard, 'es');
        self::assertSame('es', $directory()['accounts'][self::ID]['locale']);
        self::assertNotSame($membership, $categories->memberships(self::ID)[$key]);
        self::assertSame([], $this->repo->permissions(self::ID));
    }

    public function testProfileNamespacesCasAndExactStringDataDoNotAffectAuthentication():void
    {
        $this->user();$session=$this->login();self::assertNull($this->profiles->get(self::ID,'project.member'));
        $data=['member_number'=>'000012A','phone'=>'+00 0123','custom'=>['locale'=>'eu']];$profile=$this->profiles->put(self::ID,'project.member',$data,0);
        self::assertSame($data,$profile->data());self::assertSame(1,$profile->revision());self::assertSame('project.member',$profile->namespace());self::assertSame(self::ID,$profile->accountId());self::assertSame(self::NOW,$profile->updatedAt()->getTimestamp());
        self::assertSame(1,$this->profiles->put(self::ID,'project.member',$data,1)->revision());
        try{$this->profiles->put(self::ID,'project.member',['changed'=>true],0);self::fail('Profile creation CAS bypassed.');}catch(ProfileConflict){}
        self::assertSame(2,$this->profiles->put(self::ID,'project.member',['changed'=>true],1)->revision());self::assertNull($this->profiles->get(self::ID,'another.namespace'));self::assertNotNull($this->service->sessionReadonly($session->token()));self::assertSame(1,$this->roles->accountRoles(self::ID)->authVersion());
    }
    public function testProfileRejectsOversizeInvalidUtf8AndMissingAccountWithoutWriting():void
    {
        $this->user();$exact=['text'=>str_repeat('x',65525)];self::assertSame(65536,strlen(json_encode($exact)));$this->profiles->put(self::ID,'project.large',$exact,0);
        foreach([['text'=>str_repeat('x',65526)],['text'=>"\xB1"]]as$data){try{$this->profiles->put(self::ID,'project.invalid',$data,0);self::fail('Invalid profile accepted.');}catch(InvalidProfile){}}
        try{$this->profiles->put(self::OTHER,'project.member',[],0);self::fail('Orphan profile accepted.');}catch(ProfileConflict){}
        self::assertNull($this->profiles->get(self::ID,'project.invalid'));self::assertSame(1,(int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_profiles')->fetchColumn());
    }
    public function testProfileEnvelopeDoesNotExportPrivateData():void
    {
        $this->user();$secret='private-fixture-profile-value';$profile=$this->profiles->put(self::ID,'project.member',['private'=>$secret],0);
        foreach([json_encode($profile),var_export($profile,true),var_export((array)$profile,true),print_r($profile,true)]as$export){self::assertStringNotContainsString($secret,$export);}
        try{serialize($profile);self::fail('Profile serialized.');}catch(\LogicException){}
    }
    public function testBaseOnlyCompatibilityAndPartialExtensionFailureAreExplicit():void
    {
        $pdo=$this->database();$this->migrate($pdo,true);$repo=new AccountsRepository($pdo);$repo->provision(self::ID,'base@example.invalid','Matrix',null,['portal'],self::NOW);
        self::assertSame(['portal'],$repo->permissions(self::ID));self::assertSame([],$repo->roleCodes(self::ID));self::assertFalse((new RoleSchemaInspector())->hasAny($pdo));
        try{new AccountsRoleRepository($pdo);self::fail('0001 accepted as RBAC ready.');}catch(RolesUnavailable){}
        try{new AccountsProfileRepository($pdo);self::fail('0001 accepted as profiles ready.');}catch(RolesUnavailable){}
        try{$repo->provision(self::OTHER,'other@example.invalid','Other',null,[],self::NOW,new Admission('directory','2','Other',[],['member']));self::fail('Role admission accepted without 0002.');}catch(RolesUnavailable){}
        self::assertSame(1,(int)$pdo->query('SELECT COUNT(*) FROM ls_accounts_accounts')->fetchColumn());
        $pdo->exec('CREATE TABLE ls_accounts_roles(code TEXT NOT NULL PRIMARY KEY)');
        try{$repo->permissions(self::ID);self::fail('Partial extension fell back to direct grants.');}catch(RolesUnavailable){}
    }
    public function testSchemaPostconditionAndRetrySafeDdlHaveIndependentExtensionGate():void
    {
        $inspector=new RoleSchemaInspector();self::assertTrue($inspector->isReady($this->pdo));$scope=MigrationScope::forTablePrefix('accounts','ls_accounts_');
        self::assertTrue((new AccountsRolesMigrationPostconditionVerifier())->verify($this->pdo,$scope));
        foreach(AccountsRolesMigrationProvider::migrations()as$m){foreach($m->statementsFor('sqlite',$scope)as$sql){$this->pdo->exec($sql);}}
        self::assertTrue($inspector->isReady($this->pdo));$this->pdo->exec('DROP INDEX ls_accounts_i_ar_role');self::assertFalse($inspector->isReady($this->pdo));
        $prefix=str_repeat('a',AccountsTableNames::MAX_PREFIX_LENGTH-1).'_';$scope=MigrationScope::forTablePrefix('accounts',$prefix);
        foreach(AccountsRolesMigrationProvider::migrations()as$m){foreach($m->statementsFor('mysql',$scope)as$sql){preg_match_all('/'.chr(96).'([^'.chr(96).']+)'.chr(96).'/',$sql,$matches);foreach($matches[1]as$name){self::assertLessThanOrEqual(64,strlen($name));}}}
    }
}
