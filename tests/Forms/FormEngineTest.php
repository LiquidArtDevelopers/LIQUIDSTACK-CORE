<?php
declare(strict_types=1);
namespace LiquidStack\Tests\Forms;

use App\Core\Forms\{ArrayFormDefinitionProvider,FileFormDefinitionProvider,FormActionRegistry,FormCopyPatch,FormDefinition,FormDefinitionException,FormExamples,FormRuleEvaluator,FormService,FormValidator,OwnedFormDefinitionProvider,FormDefinitionProviderInterface};
use App\Core\Http\Request;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class FormEngineTest extends TestCase
{
    private const NOW=1794394800;
    private function definition(bool $conditional=false):FormDefinition{return FormDefinition::fromArray($conditional?FormExamples::conditional():FormExamples::contact());}
    private function clock(string $date='2026-11-11'):DateTimeImmutable{return new DateTimeImmutable($date.'T12:00:00+01:00');}
    private function service(?\Closure $send=null,?FormDefinitionProviderInterface $provider=null):FormService
    {
        return new FormService($provider??new ArrayFormDefinitionProvider([$this->definition(),$this->definition(true)]),new FormActionRegistry(['contact'=>$send??static function(){}]),['return_paths'=>['contact_basic'=>['es'=>'/contacto/#form','eu'=>'/eu/kontaktua/#form']]]);
    }
    private function fields():array{return ['name'=>'Ane Example','email'=>'ane@example.test','message'=>'Prueba aislada sin transporte.','privacy'=>'1'];}
    private function request(array $state,array $fields, array $overrides=[],array $headers=[]):Request
    {
        $form=array_replace(['form_key'=>$state['form_key'],'lang'=>'es','nonce'=>$state['nonce'],'csrf'=>$state['csrf'],'captcha_answer'=>(string)array_sum(array_map('intval',explode(' + ',$state['challenge']))),'website'=>'','fields'=>$fields],$overrides);
        return Request::fromInput(['REQUEST_METHOD'=>'POST','REQUEST_URI'=>'/_liquidstack/forms/submit','HTTP_HOST'=>'localhost:1309'],[],$form,[],array_replace(['Content-Type'=>'application/x-www-form-urlencoded','Origin'=>'http://localhost:1309'],$headers));
    }
    public function testCanonicalRoundTripAndPublicProjection():void
    {
        $d=$this->definition(true);self::assertSame($d->hash(),FormDefinition::fromArray($d->toArray())->hash());$project=$d->project($this->clock());
        self::assertSame('date_between',$project['rule_sets'][0]['rules'][0]['when']['op']);self::assertSame('2011-01-01',$project['rule_sets'][0]['rules'][0]['when']['min']);
        self::assertSame('1926-01-01',$project['fields'][2]['min']);self::assertSame('2026-11-11',$project['fields'][2]['max']);self::assertStringContainsString('{year}',$project['copy']['es']['intro']);
    }
    public function testInlineCannotEraseTheAccessibleTitleRequiredByATable():void
    {
        $definition=$this->definition(true);
        $this->expectExceptionMessage('forms.table_title_required');
        FormCopyPatch::apply($definition,'es','blocks.junior_info.title','');
    }
    public function testCompilerRejectsUnknownEffectsAndDerivedCycles():void
    {
        $bad=FormExamples::conditional();$bad['rule_sets'][0]['rules'][0]['show_blocks']=['missing'];
        try{FormDefinition::fromArray($bad);self::fail('Unknown block accepted');}catch(FormDefinitionException $e){self::assertSame('forms.definition_invalid',$e->issueCode());}
        $bad=FormExamples::conditional();$bad['rule_sets'][0]['rules'][0]['when']=['field'=>'category_id','op'=>'eq','value'=>'junior'];
        $this->expectExceptionMessage('forms.rules_cycle');FormDefinition::fromArray($bad);
    }
    public function testNaturalYearClassificationDoesNotUseBirthdayAndRollsOver():void
    {
        $d=$this->definition(true);$a=FormRuleEvaluator::evaluate($d,['birth_date'=>'2011-12-31'],$this->clock());$b=FormRuleEvaluator::evaluate($d,['birth_date'=>'2011-01-01'],$this->clock());
        self::assertSame(['category_id'=>'junior'],$a['derived']);self::assertSame($a['derived'],$b['derived']);self::assertTrue($a['blocks']['junior_info']);self::assertFalse($a['blocks']['open_info']);
        $next=FormRuleEvaluator::evaluate($d,['birth_date'=>'2011-12-31'],$this->clock('2027-01-01'));self::assertSame(['category_id'=>'open'],$next['derived']);
    }
    public function testUnknownFallbackAndIndependentRuleSets():void
    {
        $d=$this->definition(true);$unknown=FormRuleEvaluator::evaluate($d,[],$this->clock());self::assertSame('unknown',$unknown['sets']['birth_categories']);self::assertTrue($unknown['blocks']['junior_info']);self::assertTrue($unknown['blocks']['open_info']);self::assertFalse($unknown['blocks']['experienced_info']);self::assertSame([],$unknown['derived']);
        $active=FormRuleEvaluator::evaluate($d,['birth_date'=>'2018-01-01','sex'=>'female','level'=>'experienced'],$this->clock());self::assertTrue($active['blocks']['experienced_info']);self::assertSame(['afternoon'],$active['options']['schedule_id']);
        $invalid=FormRuleEvaluator::evaluate($d,['birth_date'=>'2099-01-01'],$this->clock());self::assertSame('unknown',$invalid['sets']['birth_categories']);
    }
    public function testServerRejectsStaleCategoryAndFillsMissingDerivedCategory():void
    {
        $d=$this->definition(true);$fields=$this->fields()+['birth_date'=>'2018-02-03','sex'=>'female','level'=>'beginner','schedule_id'=>'afternoon'];
        $valid=FormValidator::validate($d,$fields,'es',$this->clock());self::assertSame([],$valid['errors']);self::assertSame('junior',$valid['values']['category_id']);self::assertTrue($valid['values']['privacy']);
        $invalid=FormValidator::validate($d,$fields+['category_id'=>'open'],'es',$this->clock());self::assertArrayHasKey('category_id',$invalid['errors']);
    }
    public function testInactiveValuesCannotBeSmuggled():void
    {
        $data=FormExamples::contact();$data['rule_sets']=[['id'=>'gating','fallback'=>'hide','rules'=>[['id'=>'allowed','when'=>['field'=>'privacy','op'=>'eq','value'=>true],'show_fields'=>['message']]]]];$d=FormDefinition::fromArray($data);
        $invalid=FormValidator::validate($d,array_replace($this->fields(),['privacy'=>'']),'es',$this->clock());self::assertArrayHasKey('message',$invalid['errors']);self::assertArrayNotHasKey('message',$invalid['values']);
    }
    public function testSessionSubmitIsIdempotentAndPublicJsonDoesNotEchoPersonalData():void
    {
        $sent=0;$service=$this->service(static function(array $values,string $locale,FormDefinition $definition,array $facts)use(&$sent){$sent++;self::assertTrue($values['privacy']);self::assertSame('contact_basic',$definition->key());self::assertSame(2026,$facts['year']);});$session=[];$state=$service->state($session,'contact_basic','es',[],self::NOW);
        self::assertSame(32,strlen($state['nonce']));self::assertSame(64,strlen($state['csrf']));self::assertArrayHasKey('eu',$state['ui_by_locale']);$request=$this->request($state,$this->fields());
        $first=$service->submit($request,$session,'http://localhost:1309',self::NOW+3);$second=$service->submit($request,$session,'http://localhost:1309',self::NOW+4);
        self::assertSame(200,$first['http']);self::assertTrue($first['payload']['ok']);self::assertSame(200,$second['http']);self::assertSame(1,$sent);self::assertSame('/contacto/#form',$first['redirect']);
        $safe=json_encode($service->publicResponse($first));self::assertStringNotContainsString('ane@example.test',$safe);self::assertStringNotContainsString('Ane Example',$safe);
        $different=$service->submit($this->request($state,array_replace($this->fields(),['message'=>'Otra'])),$session,'http://localhost:1309',self::NOW+5);self::assertSame(409,$different['http']);self::assertSame(1,$sent);
    }
    public function testAmbiguousTransportNeverRetriesAndPrgPreservesTerminalStatus():void
    {
        $calls=0;$service=$this->service(static function()use(&$calls){$calls++;throw new \RuntimeException('Transport accepted then failed.');});$session=[];$state=$service->state($session,'contact_basic','es',[],self::NOW);$request=$this->request($state,$this->fields());
        $failed=$service->submit($request,$session,'http://localhost:1309',self::NOW+3);self::assertSame(503,$failed['http']);self::assertTrue($failed['payload']['state']['terminal']);self::assertSame(503,$service->submit($request,$session,'http://localhost:1309',self::NOW+4)['http']);self::assertSame(1,$calls);
        $service->storeFlash($session,$failed,self::NOW+4);$read=$service->state($session,'contact_basic','es',[],self::NOW+5);self::assertSame('unavailable',$read['status']);self::assertTrue($read['terminal']);self::assertSame($state['nonce'],$read['nonce']);
    }
    public function testRequestGatesAndCaptchaDoNotDispatch():void
    {
        $calls=0;$service=$this->service(static function()use(&$calls){$calls++;});$session=[];$state=$service->state($session,'contact_basic','es',[],self::NOW);
        foreach([[['csrf'=>str_repeat('0',64)],[],403],[[],['Origin'=>'https://example.test'],403],[['website'=>'bot'],[],422],[['captcha_answer'=>'99'],[],422],[['unexpected'=>'yes'],[],400]] as [$override,$headers,$status])self::assertSame($status,$service->submit($this->request($state,$this->fields(),$override,$headers),$session,'http://localhost:1309',self::NOW+3)['http']);
        self::assertSame(0,$calls);
    }
    public function testUnsentDefinitionChangeReturnsFreshReviewStateAndPreservesPrgValues():void
    {
        $original=$this->definition();$provider=new class($original) implements FormDefinitionProviderInterface{public function __construct(public FormDefinition $d){}public function get(string $key):?FormDefinition{return $this->d;}public function all():array{return[$this->d];}public function owns(string $key):bool{return true;}public function owner(string $key):string{return'code';}};
        $service=$this->service(null,$provider);$session=[];$state=$service->state($session,'contact_basic','es',[],self::NOW);$provider->d=FormCopyPatch::apply($original,'es','title','Contacto actualizado');
        $result=$service->submit($this->request($state,$this->fields()),$session,'http://localhost:1309',self::NOW+3);self::assertSame(409,$result['http']);self::assertNotSame($state['nonce'],$result['payload']['state']['nonce']);
        $service->storeFlash($session,$result,self::NOW+3);$read=$service->state($session,'contact_basic','es',[],self::NOW+4);self::assertSame('Ane Example',$read['values']['name']);self::assertSame('conflict',$read['status']);
    }
    public function testFlashAcrossJanuaryRequiresNewReview():void
    {
        $before=(new DateTimeImmutable('2026-12-31T23:59:50+01:00'))->getTimestamp();$after=$before+20;$service=$this->service();$session=[];$state=$service->state($session,'contact_basic','es',[],$before);
        $invalid=$service->submit($this->request($state,array_replace($this->fields(),['email'=>'bad'])),$session,'http://localhost:1309',$before+3);$service->storeFlash($session,$invalid,$before+4);
        $read=$service->state($session,'contact_basic','es',[],$after);self::assertSame('conflict',$read['status']);self::assertSame('Ane Example',$read['values']['name']);self::assertSame(2027,$read['facts']['year']);self::assertNotSame($state['nonce'],$read['nonce']);
    }
    public function testFileCopyCasAndOwnershipAreExplicit():void
    {
        $root=sys_get_temp_dir().'/ls-forms-'.bin2hex(random_bytes(6));mkdir($root.'/App/config/forms',0777,true);$path=$root.'/App/config/forms/contact.json';file_put_contents($path,json_encode(FormExamples::contact(),JSON_THROW_ON_ERROR));
        try{$files=new FileFormDefinitionProvider($root,['contact_basic'=>'App/config/forms/contact.json']);$old=$files->get('contact_basic');$new=$files->saveCopy('contact_basic','es','title','Nuevo título',$old->hash());self::assertSame($old->revision()+1,$new->revision());self::assertSame('Nuevo título',$files->get('contact_basic')->copy('es')['title']);
            try{$files->saveCopy('contact_basic','es','title','Stale',$old->hash());self::fail('CAS accepted');}catch(FormDefinitionException $e){self::assertSame('forms.definition_conflict',$e->issueCode());}
            $managed=new class implements FormDefinitionProviderInterface{public function get(string $key):?FormDefinition{return null;}public function all():array{return [];}public function owns(string $key):bool{return $key==='contact_basic';}public function owner(string $key):string{return $this->owns($key)?'admin':'';}};
            $owned=new OwnedFormDefinitionProvider($files,$managed);self::assertNull($owned->get('contact_basic'));self::assertSame([],$owned->all());self::assertSame('admin',$owned->owner('contact_basic'));
        }finally{if(is_file($path.'.lock'))unlink($path.'.lock');if(is_file($path))unlink($path);rmdir($root.'/App/config/forms');rmdir($root.'/App/config');rmdir($root.'/App');rmdir($root);}
    }
    public function testInlineCopyCannotMutateStructureOrRemoveDynamicTokens():void
    {
        $d=$this->definition(true);try{FormCopyPatch::apply($d,'es','intro','Sin el año');self::fail('Token removed');}catch(FormDefinitionException $e){self::assertSame('forms.copy_tokens_changed',$e->issueCode());}
        $patched=FormCopyPatch::apply($d,'es','intro','Información del año {year}.');self::assertSame('Información del año {year}.',$patched->copy('es')['intro']);
        $this->expectExceptionMessage('forms.copy_path_invalid');FormCopyPatch::apply($d,'es','fields.birth_date.required','false');
    }
    public function testIndependentSetsIntersectOptionsInsteadOfExpandingThem():void
    {
        $data=FormExamples::conditional();$data['rule_sets'][]=['id'=>'extra_filter','fallback'=>'show_all','rules'=>[['id'=>'no_junior_slot','when'=>['field'=>'level','op'=>'eq','value'=>'experienced'],'allow_options'=>['schedule_id'=>['evening']]]]];
        $r=FormRuleEvaluator::evaluate(FormDefinition::fromArray($data),['birth_date'=>'2018-01-01','level'=>'experienced'],$this->clock());self::assertSame([],$r['options']['schedule_id']);
    }
    public function testRawInvalidInputsDoNotActivateRulesAndFilledRejectsInvalidDates():void
    {
        $data=FormExamples::conditional();$data['rule_sets'][1]['rules'][0]['when']=['field'=>'birth_date','op'=>'filled'];$d=FormDefinition::fromArray($data);
        $r=FormRuleEvaluator::evaluate($d,['birth_date'=>'not-a-date','sex'=>[['nested']],'level'=>[]],$this->clock());self::assertSame('unknown',$r['sets']['birth_categories']);self::assertFalse($r['blocks']['experienced_info']);
        self::assertSame('unknown',$r['sets']['level_information']);
    }
    public function testStaticDateRestrictionsAreNeverExpandedByDynamicRanges():void
    {
        $data=FormExamples::conditional();$data['fields'][2]['max']='2020-12-31';$d=FormDefinition::fromArray($data);self::assertSame('2020-12-31',$d->project($this->clock())['fields'][2]['max']);self::assertSame('2020-12-31',$d->facts($this->clock())['date_ranges']['birth_date']['max']);
    }
    public function testRateLimitsAndExpiryRemainBounded():void
    {
        $service=$this->service();$session=[];$state=$service->state($session,'contact_basic','es',[],self::NOW);
        for($i=0;$i<10;$i++)self::assertSame(422,$service->submit($this->request($state,$this->fields(),['captcha_answer'=>'99']),$session,'http://localhost:1309',self::NOW+3+$i)['http']);
        self::assertSame(429,$service->submit($this->request($state,$this->fields()),$session,'http://localhost:1309',self::NOW+20)['http']);
        self::assertSame(403,$service->submit($this->request($state,$this->fields()),$session,'http://localhost:1309',self::NOW+3601)['http']);
    }
    public function testReactiveLocaleDoesNotRequireANewNonce():void
    {
        $localeReceived='';$service=$this->service(static function(array $v,string $locale)use(&$localeReceived){$localeReceived=$locale;});$session=[];$state=$service->state($session,'contact_basic','es',[],self::NOW);
        $r=$service->submit($this->request($state,$this->fields(),['lang'=>'eu']),$session,'http://localhost:1309',self::NOW+3);self::assertSame(200,$r['http']);self::assertSame('eu',$localeReceived);self::assertSame('/eu/kontaktua/#form',$r['redirect']);self::assertSame($state['nonce'],$r['payload']['state']['nonce']);
    }
    public function testUtf8LengthUsesCharactersAndUnknownFieldsAreRejected():void
    {
        $d=$this->definition();$f=$this->fields();$f['name']=str_repeat('ñ',160);self::assertSame([],FormValidator::validate($d,$f,'es',$this->clock())['errors']);
        $this->expectExceptionMessage('forms.fields_unknown');FormValidator::validate($d,$f+['arbitrary'=>'bad'],'es',$this->clock());
    }
    public function testInlineServiceRequiresCurrentNonceCsrfAndHash():void
    {
        $root=sys_get_temp_dir().'/ls-forms-'.bin2hex(random_bytes(6));mkdir($root.'/App/config/forms',0777,true);$path=$root.'/App/config/forms/contact.json';file_put_contents($path,json_encode(FormExamples::contact(),JSON_THROW_ON_ERROR));
        try{$provider=new FileFormDefinitionProvider($root,['contact_basic'=>'App/config/forms/contact.json']);$service=$this->service(null,$provider);$session=[];$state=$service->state($session,'contact_basic','es',[],self::NOW);
            try{$service->editCopy($session,'contact_basic','es',$state['nonce'],'bad','title','New',$state['definition_hash'],self::NOW+3);self::fail('Bad CSRF accepted');}catch(FormDefinitionException $e){self::assertSame('forms.context_expired',$e->issueCode());}
            $saved=$service->editCopy($session,'contact_basic','es',$state['nonce'],$state['csrf'],'title','Nuevo',$state['definition_hash'],self::NOW+3);self::assertTrue($saved['ok']);self::assertNotSame($state['nonce'],$saved['state']['nonce']);
            $review=$service->submit($this->request($state,$this->fields()),$session,'http://localhost:1309',self::NOW+4);self::assertSame(409,$review['http']);
        }finally{if(is_file($path.'.lock'))unlink($path.'.lock');if(is_file($path))unlink($path);rmdir($root.'/App/config/forms');rmdir($root.'/App/config');rmdir($root.'/App');rmdir($root);}
    }
    public function testHiddenParentCannotActivateAChainedBranch():void
    {
        $data=FormExamples::conditional();$data['rule_sets'][1]['rules'][0]['when']=['field'=>'level','op'=>'eq','value'=>'experienced'];
        $data['rule_sets'][]=['id'=>'parent_visibility','fallback'=>'hide','rules'=>[['id'=>'female_level','when'=>['field'=>'sex','op'=>'eq','value'=>'female'],'show_fields'=>['level']]]];$d=FormDefinition::fromArray($data);
        $r=FormRuleEvaluator::evaluate($d,['sex'=>'male','level'=>'experienced'],$this->clock());self::assertFalse($r['fields']['level']);self::assertFalse($r['blocks']['experienced_info']);self::assertSame('unknown',$r['sets']['level_information']);
    }
    public function testConditionalVisibilityCycleIsRejected():void
    {
        $data=FormExamples::conditional();$data['rule_sets'][]=['id'=>'cycle_one','fallback'=>'hide','rules'=>[['id'=>'a','when'=>['field'=>'sex','op'=>'eq','value'=>'female'],'show_fields'=>['level']]]];$data['rule_sets'][]=['id'=>'cycle_two','fallback'=>'hide','rules'=>[['id'=>'b','when'=>['field'=>'level','op'=>'eq','value'=>'experienced'],'show_fields'=>['sex']]]];
        $this->expectExceptionMessage('forms.rules_cycle');FormDefinition::fromArray($data);
    }
    public function testLocaleTableStructureCannotDrift():void
    {
        $data=FormExamples::conditional();$data['copy']['eu']['blocks']['junior_info']['rows'][]=['Other','Row'];$this->expectExceptionMessage('forms.copy_structure_mismatch');FormDefinition::fromArray($data);
    }
    public function testDigitsLengthRejectsInvalidLengthAndLettersBeforeDispatch():void
    {
        $data=FormExamples::contact();$data['fields'][]=['id'=>'reference_digits','type'=>'text','required'=>true,'digits_length'=>20];foreach($data['copy'] as &$copy)$copy['fields']['reference_digits']=['label'=>'Referencia'];unset($copy);$definition=FormDefinition::fromArray($data);
        $calls=0;$service=$this->service(static function()use(&$calls){$calls++;},new ArrayFormDefinitionProvider([$definition]));
        foreach([str_repeat('1',19),str_repeat('1',21),str_repeat('a',20),'1234567890123456789x'] as $invalid){$session=[];$state=$service->state($session,'contact_basic','es',[],self::NOW);$r=$service->submit($this->request($state,$this->fields()+['reference_digits'=>$invalid]),$session,'http://localhost:1309',self::NOW+3);self::assertSame(422,$r['http']);self::assertArrayHasKey('reference_digits',$r['payload']['field_errors']);}self::assertSame(0,$calls);
        $spaced='1234 5678 9012 3456 7890';$session=[];$state=$service->state($session,'contact_basic','es',[],self::NOW);$valid=$service->submit($this->request($state,$this->fields()+['reference_digits'=>$spaced]),$session,'http://localhost:1309',self::NOW+3);self::assertSame(200,$valid['http']);self::assertSame(1,$calls);self::assertSame($spaced,FormValidator::redisplay($definition,['reference_digits'=>$spaced])['reference_digits']);
    }
    public function testDigitsLengthCompilerOnlyAllowsBoundedTextConstraint():void
    {
        foreach([['type'=>'email','digits_length'=>20],['type'=>'text','digits_length'=>0],['type'=>'text','digits_length'=>257],['type'=>'text','digits_length'=>'20']] as $patch){$data=FormExamples::contact();$data['fields'][0]=array_replace($data['fields'][0],$patch);try{FormDefinition::fromArray($data);self::fail('Invalid digits_length accepted');}catch(FormDefinitionException $e){self::assertSame('forms.definition_invalid',$e->issueCode());}}
    }
}
