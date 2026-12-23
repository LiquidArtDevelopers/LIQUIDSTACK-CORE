<?php
declare(strict_types=1);
use App\Core\Forms\FormDefinition;
use App\Core\Forms\FormExamples;
use App\Core\Forms\FormDefinitionProviderInterface;
use App\Core\Forms\OwnedFormDefinitionProvider;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminFormsMigrationProvider;
use App\Core\WebAdmin\Forms\FormsException;
use App\Core\WebAdmin\Forms\FormsMigrationVerifier;
use App\Core\WebAdmin\Forms\FormsService;
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/FormsFixture.php';

final class FormsPersistenceTest extends TestCase
{
    private FormsFixture $f;
    protected function setUp():void{$this->f=new FormsFixture();}
    private function save(array $d,int $version=0):array{return $this->f->service->save($d['key'],$version,$d,$this->f->sid,$this->f->csrf);}
    public function testDraftPublicationCasHistoryAndIsolation():void
    {
        $d=FormExamples::contact();$r=$this->save($d);self::assertSame(1,$r['lock_version']);self::assertTrue($r['dirty']);self::assertTrue($this->f->repository->owns($d['key']));self::assertNull($this->f->repository->get($d['key']));
        $r=$this->f->service->publish($d['key'],1,$this->f->sid,$this->f->csrf);self::assertSame(2,$r['lock_version']);self::assertSame(1,$r['published_revision']);self::assertFalse($r['dirty']);
        $next=$r['draft'];$next['copy']['es']['title']='Nuevo título';$saved=$this->save($next,2);self::assertSame(3,$saved['lock_version']);self::assertSame($d['copy']['es']['title'],$this->f->repository->get($d['key'])->copy('es')['title']);
        try{$this->save($next,2);self::fail('Stale CAS');}catch(FormsException $e){self::assertSame('forms.conflict',$e->errorCode());}
        $r=$this->f->service->publish($d['key'],3,$this->f->sid,$this->f->csrf);self::assertSame(2,$r['published_revision']);self::assertCount(2,$this->f->repository->history($d['key']));self::assertSame('Nuevo título',$this->f->repository->get($d['key'])->copy('es')['title']);
        self::assertSame($d['copy']['es']['title'],$this->f->repository->revision($d['key'],1)['copy']['es']['title']);self::assertFalse($this->f->pdo->inTransaction());
        $audit=$this->f->pdo->query('SELECT metadata_json,ip_hash,user_agent_hash FROM wa_audit_log')->fetchAll();self::assertCount(4,$audit);foreach($audit as$row)self::assertSame(['metadata_json'=>null,'ip_hash'=>null,'user_agent_hash'=>null],$row);
    }
    public function testNativeCsrfCapabilitiesAndRevocationAreRecheckedAndAtomic():void
    {
        $before=$this->f->pdo->query('SELECT last_seen_at FROM wa_sessions')->fetchColumn();$d=FormExamples::contact();
        try{$this->f->service->save($d['key'],0,$d,$this->f->sid,'invalid');self::fail('CSRF');}catch(FormsException $e){self::assertSame('forms.unauthorized',$e->errorCode());}
        self::assertSame($before,$this->f->pdo->query('SELECT last_seen_at FROM wa_sessions')->fetchColumn());self::assertSame([],$this->f->repository->records());
        $r=$this->save($d);$this->f->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.forms.publish')");
        try{$this->f->service->publish($d['key'],1,$this->f->sid,$this->f->csrf);self::fail('Missing publish');}catch(FormsException $e){self::assertSame('forms.unauthorized',$e->errorCode());}self::assertNull($this->f->repository->get($d['key']));
        $this->f->pdo->exec("UPDATE wa_sessions SET revoked_at='2030-01-01 00:09:00.000000'");
        try{$this->save($d,1);self::fail('Revoked');}catch(FormsException $e){self::assertSame('forms.unauthorized',$e->errorCode());}self::assertSame(1,$this->f->repository->record($d['key'])['lock_version']);
    }
    public function testInlineCopyIsAtomicPreservesTokensAndNeverPublishesPendingRules():void
    {
        $d=FormExamples::conditional();$d['copy']['es']['intro']='Año {year}. Desde {birth_year_min:birth_date}.';
        $this->save($d);$this->f->service->publish($d['key'],1,$this->f->sid,$this->f->csrf);
        try{$this->f->service->inline($d['key'],'es','intro','Sin tokens',1,$this->f->sid,$this->f->csrf);self::fail('Tokens');}catch(FormsException $e){self::assertSame('forms.validation',$e->errorCode());}
        $r=$this->f->service->inline($d['key'],'es','intro','Referencia {year}. Nacidos desde {birth_year_min:birth_date}.',1,$this->f->sid,$this->f->csrf);self::assertSame(2,$r['published_revision']);self::assertFalse($r['dirty']);
        try{$this->f->service->inline($d['key'],'es','fields.name.type','email',2,$this->f->sid,$this->f->csrf);self::fail('Structure');}catch(FormsException $e){self::assertSame('forms.validation',$e->errorCode());}
        $draft=$r['draft'];$draft['fields'][0]['required']=false;$saved=$this->save($draft,$r['lock_version']);
        try{$this->f->service->inline($d['key'],'es','title','No publicar reglas ajenas',2,$this->f->sid,$this->f->csrf);self::fail('Pending draft');}catch(FormsException $e){self::assertSame('forms.pending_draft',$e->errorCode());}
        self::assertSame(2,$this->f->repository->get($d['key'])->revision());self::assertTrue($this->f->repository->get($d['key'])->toArray()['fields'][0]['required']);self::assertTrue($saved['dirty']);
    }
    public function testAdoptionHasAnExplicitOwnerAndNoSilentFallbackWhenUnpublished():void
    {
        $d=FormDefinition::fromArray(FormExamples::contact());$r=$this->f->service->adopt($d,$this->f->sid,$this->f->csrf);self::assertFalse($r['dirty']);self::assertSame('admin',$this->f->repository->owner($d->key()));self::assertSame($d->copy('es'),$this->f->repository->get($d->key())->copy('es'));
        try{$this->f->service->adopt($d,$this->f->sid,$this->f->csrf);self::fail('Already owned');}catch(FormsException $e){self::assertSame('forms.conflict',$e->errorCode());}
        $file=$this->createMock(FormDefinitionProviderInterface::class);$file->method('get')->willReturn($d);$file->method('owns')->willReturn(true);$file->method('owner')->willReturn('code');
        $empty=FormExamples::contact();$empty['key']='unpublished_form';$this->save($empty);$provider=new OwnedFormDefinitionProvider($file,$this->f->repository);self::assertNull($provider->get('unpublished_form'));self::assertSame('admin',$provider->owner('unpublished_form'));
    }
    public function testDefinitionsCannotIntroduceActionsOrUnsupportedLocales():void
    {
        $d=FormExamples::contact();$d['action']='arbitrary_handler';try{$this->save($d);self::fail('Action');}catch(FormsException $e){self::assertSame('forms.validation',$e->errorCode());}self::assertSame([],$this->f->repository->records());
    }
    public function testMigrationIsAdditiveRetrySafeAndVerifiedWithNoOtherOptionalModule():void
    {
        $scope=MigrationScope::forTablePrefix('webadmin','wa_');self::assertSame([],(new FormsMigrationVerifier())->issueCodes($this->f->pdo,$scope));
        foreach(WebAdminFormsMigrationProvider::migrations()as$migration){self::assertFalse($migration->isDestructive());foreach($migration->statementsFor('sqlite',$scope)as$sql)$this->f->pdo->exec($sql);}self::assertTrue((new FormsMigrationVerifier())->verify($this->f->pdo,$scope));
        $tables=$this->f->pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);foreach($tables as$table){self::assertStringNotContainsString('blog',$table);self::assertStringNotContainsString('commerce',$table);self::assertStringNotContainsString('submission',$table);}
        $this->f->pdo->exec('ALTER TABLE wa_forms_defs RENAME COLUMN draft_json TO broken_json');self::assertFalse((new FormsMigrationVerifier())->verify($this->f->pdo,$scope));
    }
    public function testMissingCheckOrUnexpectedTriggerCannotPassSchemaProof():void
    {
        $scope=MigrationScope::forTablePrefix('webadmin','wa_');$this->f->pdo->exec("CREATE TRIGGER forms_surprise BEFORE INSERT ON wa_forms_defs BEGIN SELECT RAISE(ABORT,'unexpected'); END");self::assertContains('webadmin.forms.schema_contract_invalid',(new FormsMigrationVerifier())->issueCodes($this->f->pdo,$scope));$this->f->pdo->exec('DROP TRIGGER forms_surprise');
        $this->f->pdo->exec('PRAGMA writable_schema=ON');$this->f->pdo->exec("UPDATE sqlite_master SET sql=replace(sql,'CHECK(lock_version > 0)','') WHERE name='wa_forms_defs'");$this->f->pdo->exec('PRAGMA writable_schema=OFF');self::assertContains('webadmin.forms.schema_contract_invalid',(new FormsMigrationVerifier())->issueCodes($this->f->pdo,$scope));
    }
}
