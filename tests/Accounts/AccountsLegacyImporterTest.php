<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\{AccountsLegacyImporter,AccountsSchemaInspector};
use App\Core\Accounts\Domain\{InvalidLegacyImport,AccountsStorageException};
use App\Core\Accounts\Persistence\AccountsRepository;
use App\Core\Accounts\Security\LocalCredentialVerifier;
use App\Core\Modules\Accounts\AccountsMigrationProvider;
use App\Core\Modules\Migrations\MigrationScope;
use PDO;
use PHPUnit\Framework\TestCase;

/** Models another committed account becoming visible at the final provisioning read. */
final class LegacyImportInterleavingStatement extends \PDOStatement
{
    public static ?string $targetEmail=null;
    protected function __construct(private readonly PDO $connection) {}
    public function execute(?array $parameters=null):bool
    {
        if(self::$targetEmail!==null&&($parameters[0]??null)===self::$targetEmail
            &&str_starts_with($this->queryString,'SELECT * FROM "ls_accounts_accounts" WHERE email_canonical=')){
            $email=self::$targetEmail;self::$targetEmail=null;
            $this->connection->prepare('INSERT INTO ls_accounts_accounts (id,email_canonical,display_name,status,auth_version,created_at,updated_at) VALUES (?,?,?,?,1,?,?)')
                ->execute(['22222222-2222-4222-8222-222222222222',$email,'Interleaved identity','pending',1800000000,1800000000]);
            $this->connection->exec("INSERT INTO ls_accounts_credentials (account_id,password_hash,legacy_bcrypt,password_set_at) VALUES ('22222222-2222-4222-8222-222222222222',NULL,0,NULL)");
        }
        return parent::execute($parameters);
    }
}
final class AccountsLegacyImporterTest extends TestCase
{
    private PDO $pdo;private AccountsRepository $repo;private AccountsLegacyImporter $importer;
    protected function setUp():void
    {
        $this->pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$this->pdo->exec('PRAGMA foreign_keys=ON');
        foreach(AccountsMigrationProvider::migrations()as$m){foreach($m->statementsFor('sqlite',MigrationScope::forTablePrefix('accounts','ls_accounts_'))as$sql){$this->pdo->exec($sql);}}
        $this->repo=new AccountsRepository($this->pdo);$this->importer=new AccountsLegacyImporter($this->repo,['portal']);
    }
    private function export(array $rows=[]):array
    {
        return ['schema'=>1,'source'=>'legacy-directory','rows'=>$rows?:[$this->row()]];
    }
    private function row(string $id='application:1',string $email='member@example.invalid'):array
    {
        return ['external_id'=>$id,'email'=>$email,'display_name'=>'Matrix','password_hash'=>password_hash('old-password',PASSWORD_BCRYPT,['cost'=>4]),'role'=>'user'];
    }
    private function counts():array
    {
        $counts=[];foreach(['accounts','credentials','external_links','permissions','sessions','action_tokens']as$table){$counts[$table]=(int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_'.$table)->fetchColumn();}return $counts;
    }
    protected function tearDown():void { LegacyImportInterleavingStatement::$targetEmail=null; }
    public function testPlanHasNoIdentityDataAndApplyIsIdempotentWithoutRewritingCredentials():void
    {
        $export=$this->export();$plan=$this->importer->plan($export);$before=$this->counts();
        self::assertSame(1,$plan->createCount());self::assertStringNotContainsString('member@',json_encode($plan->toArray()));self::assertStringNotContainsString('$2y$',json_encode($plan->toArray()));
        self::assertSame($before,$this->counts());
        $result=$this->importer->apply($export,$plan->fingerprint());self::assertSame(1,$result->created());self::assertSame(0,$result->reused());
        $row=$this->repo->credentialByEmail('member@example.invalid');self::assertSame(1,(int)$row['legacy_bcrypt']);self::assertSame(['portal'],$this->repo->permissions($row['id']));
        $upgraded=(new LocalCredentialVerifier())->rehashVerified('old-password');
        $stmt=$this->pdo->prepare('UPDATE ls_accounts_credentials SET password_hash=?,legacy_bcrypt=0 WHERE account_id=?');$stmt->execute([$upgraded,$row['id']]);
        $again=$this->importer->apply($export,$plan->fingerprint());self::assertSame(0,$again->created());self::assertSame(1,$again->reused());
        self::assertSame($upgraded,$this->repo->credentialByEmail('member@example.invalid')['password_hash']);
        self::assertSame(0,$this->counts()['sessions']);self::assertSame(0,$this->counts()['action_tokens']);self::assertTrue((new AccountsSchemaInspector())->isReady($this->pdo));
    }
    public function testLegacyAdministratorsAreAlwaysExcludedWithoutElevatingAccounts():void
    {
        $export=$this->export([['role'=>'admin'],['role'=>'admin']]);$plan=$this->importer->plan($export);
        self::assertSame(0,$plan->createCount());self::assertSame(2,$plan->excludedAdminCount());
        $result=$this->importer->apply($export,$plan->fingerprint());self::assertSame(2,$result->excludedAdmins());self::assertSame(0,$this->counts()['accounts']);
    }
    public function testAccountImportNeverGrantsPortalWithoutExplicitPolicy():void
    {
        $importer=new AccountsLegacyImporter($this->repo,[]);$export=$this->export();$importer->apply($export,$importer->plan($export)->fingerprint());
        self::assertSame(0,$this->counts()['permissions']);
    }
    public function testFingerprintBindsExportAndExplicitPermissionPolicy():void
    {
        $export=$this->export();$plan=$this->importer->plan($export);$export['rows'][0]['display_name']='Changed';
        $this->expectException(InvalidLegacyImport::class);$this->importer->apply($export,$plan->fingerprint());
    }
    public function testSourceIdentityCannotBeReboundToAnotherEmailOrSourceRow():void
    {
        $export=$this->export();$this->importer->apply($export,$this->importer->plan($export)->fingerprint());
        $export['rows'][0]['email']='other@example.invalid';
        $this->expectException(InvalidLegacyImport::class);$this->importer->plan($export);
    }
    public function testEmailCollisionIsRejectedBeforeWritingAnyRows():void
    {
        $first=$this->export();$this->importer->apply($first,$this->importer->plan($first)->fingerprint());
        $second=$this->export([$this->row('application:2','new@example.invalid'),$this->row('application:3','member@example.invalid')]);$before=$this->counts();
        try{$this->importer->apply($second,str_repeat('0',64));self::fail('Unreviewed export accepted.');}catch(InvalidLegacyImport){}
        try{$this->importer->plan($second);self::fail('Email collision adopted.');}catch(InvalidLegacyImport){}
        self::assertSame($before,$this->counts());
    }
    public function testBatchFailureRollsBackAccountsCredentialsAndGrants():void
    {
        $export=$this->export([$this->row('application:1','first@example.invalid'),$this->row('application:2','second@example.invalid')]);$plan=$this->importer->plan($export);
        $this->pdo->exec("CREATE TRIGGER qa_abort BEFORE INSERT ON ls_accounts_accounts WHEN NEW.email_canonical='second@example.invalid' BEGIN SELECT RAISE(ABORT,'simulated'); END");
        try{$this->importer->apply($export,$plan->fingerprint());self::fail('Batch failure ignored.');}catch(AccountsStorageException){}
        foreach($this->counts()as$count){self::assertSame(0,$count);}
        $this->pdo->exec('DROP TRIGGER qa_abort');self::assertSame(2,$this->importer->apply($export,$plan->fingerprint())->created());
    }
    public function testUnknownHashAndExcessiveWorkFactorsAreRejectedBeforeWriting():void
    {
        foreach(['plaintext',md5('test'),'$2y$31$'.str_repeat('a',53),'$argon2id$v=19$m=999999,t=2,p=1$'.str_repeat('a',22).'$'.str_repeat('a',43)]as$hash){
            $export=$this->export();$export['rows'][0]['password_hash']=$hash;
            try{$this->importer->plan($export);self::fail('Unsupported hash accepted.');}catch(InvalidLegacyImport){}
        }
        self::assertSame(0,$this->counts()['accounts']);
    }
    public function testDuplicateEmailOrIdentityWithinExportFailsClosed():void
    {
        $a=$this->row();$b=$this->row('application:2',' MEMBER@example.invalid ');
        foreach([[$a,$b],[$a,array_replace($b,['email'=>'other@example.invalid','external_id'=>$a['external_id']])]]as$rows){
            try{$this->importer->plan($this->export($rows));self::fail('Duplicate accepted.');}catch(InvalidLegacyImport){}
        }
        self::assertSame(0,$this->counts()['accounts']);
    }
    public function testNullPasswordCreatesPendingCredentialAndCurrentArgonHashIsAccepted():void
    {
        $a=$this->row();$a['password_hash']=null;$b=$this->row('application:2','other@example.invalid');$b['password_hash']=(new LocalCredentialVerifier())->hash('ValidPassword!42');
        $export=$this->export([$a,$b]);$this->importer->apply($export,$this->importer->plan($export)->fingerprint());
        self::assertSame('pending',$this->repo->credentialByEmail('member@example.invalid')['status']);self::assertNull($this->repo->credentialByEmail('member@example.invalid')['password_hash']);
        self::assertSame('active',$this->repo->credentialByEmail('other@example.invalid')['status']);
    }
    public function testExportRowOrderAndObjectKeyOrderDoNotChangeFingerprint():void
    {
        $a=$this->row();$b=$this->row('application:2','other@example.invalid');
        $one=$this->export([$a,$b]);$two=['rows'=>[$b,$a],'source'=>$one['source'],'schema'=>1];
        self::assertSame($this->importer->plan($one)->fingerprint(),$this->importer->plan($two)->fingerprint());
    }
    public function testRepositoryDoesNotRollbackCallerTransactionOnRefusal():void
    {
        $this->pdo->beginTransaction();
        try{$this->repo->reserveAttempt(str_repeat('a',64),2,60,1800000000);self::fail('Nested transaction accepted.');}catch(AccountsStorageException){}
        self::assertTrue($this->pdo->inTransaction());$this->pdo->rollBack();self::assertSame(0,$this->counts()['accounts']);
    }
    public function testInterleavedAccountCannotBeAdoptedOrReportedCreatedAndPriorRowsRollBack():void
    {
        $export=$this->export([$this->row('application:1','first@example.invalid'),$this->row('application:2','second@example.invalid')]);
        $plan=$this->importer->plan($export);
        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[LegacyImportInterleavingStatement::class,[$this->pdo]]);
        LegacyImportInterleavingStatement::$targetEmail='second@example.invalid';
        try{$this->importer->apply($export,$plan->fingerprint());self::fail('Interleaved identity adopted or counted as created.');}
        catch(InvalidLegacyImport){}
        // The spy injects its observation in this fixture's transaction. The
        // regression proves rollback of this import, not another actor's DB.
        foreach($this->counts()as$count){self::assertSame(0,$count);}
        $applied=$this->importer->apply($export,$plan->fingerprint());
        self::assertSame(2,$applied->created());self::assertSame(0,$applied->reused());
        self::assertSame(2,$this->counts()['external_links']);
        $retry=$this->importer->apply($export,$plan->fingerprint());
        self::assertSame(0,$retry->created());self::assertSame(2,$retry->reused());
    }
    public function testMissingFingerprintUpdateRollsBackTheWholeNewIdentity():void
    {
        $export=$this->export();$plan=$this->importer->plan($export);
        $this->pdo->exec('CREATE TRIGGER qa_ignore_fingerprint BEFORE UPDATE OF source_fingerprint ON ls_accounts_external_links BEGIN SELECT RAISE(IGNORE); END');
        try{$this->importer->apply($export,$plan->fingerprint());self::fail('An unbound source fingerprint was reported as created.');}
        catch(InvalidLegacyImport){}
        foreach($this->counts()as$count){self::assertSame(0,$count);}
        $this->pdo->exec('DROP TRIGGER qa_ignore_fingerprint');
        self::assertSame(1,$this->importer->apply($export,$plan->fingerprint())->created());
        self::assertSame(1,$this->importer->apply($export,$plan->fingerprint())->reused());
    }
}
