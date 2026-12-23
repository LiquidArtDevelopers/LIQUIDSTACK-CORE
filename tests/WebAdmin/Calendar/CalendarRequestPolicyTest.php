<?php
declare(strict_types=1);
use App\Core\Http\Request;
use App\Core\WebAdmin\Calendar\Http\CalendarRequestPolicy;
use PHPUnit\Framework\TestCase;

final class CalendarRequestPolicyTest extends TestCase
{
    private function post(array $input,array $headers=[]):Request
    {
        return Request::fromInput(['REQUEST_METHOD'=>'POST','REQUEST_URI'=>'/admin/calendar/events/save'],[],$input,[],array_replace(['Content-Type'=>'application/x-www-form-urlencoded','Origin'=>'https://example.test'],$headers));
    }
    private function form():array{return ['csrf'=>str_repeat('a',43),'public_id'=>'30000000-0000-4000-8000-000000000003','lock_version'=>'0','localizations'=>['es'=>['title'=>'Título','slug'=>'','description'=>'Texto','description_format'=>'plain'],'eu'=>['title'=>'','slug'=>'','description'=>'','description_format'=>'plain']],'recurrence'=>['frequency'=>'none','interval'=>'1','weekdays'=>['2'],'count'=>'5','until'=>'2030-01-01']];}
    public function testMalformedShapesUnknownFieldsAndUnsafeTransportAreRejectedBeforeRuntime():void
    {
        $policy=new CalendarRequestPolicy();self::assertTrue($policy->accepts('saveEvent',$this->post($this->form())));
        foreach (['public_id','organizer_id','featured_media_id','lock_version'] as $key) {$input=$this->form();$input[$key]=['bad'];self::assertFalse($policy->accepts('saveEvent',$this->post($input)));}
        $input=$this->form();$input['category_ids']='one';self::assertFalse($policy->accepts('saveEvent',$this->post($input)));
        $input=$this->form();$input['localizations']['es']['description']=['unsafe'];self::assertFalse($policy->accepts('saveEvent',$this->post($input)));
        $input=$this->form();$input['actor_user_id']='1';self::assertFalse($policy->accepts('saveEvent',$this->post($input)));
        foreach (['true','banana','',true] as $allDay) {$input=$this->form();$input['all_day']=$allDay;self::assertFalse($policy->accepts('saveEvent',$this->post($input)));}
        $input=$this->form();$input['featured_media_id']='<img src=x onerror=alert(1)>';self::assertFalse($policy->accepts('saveEvent',$this->post($input)));
        foreach ([['Content-Type'=>'application/json'],['Content-Length'=>'262145'],['Sec-Fetch-Site'=>'cross-site']] as $headers)self::assertFalse($policy->accepts('saveEvent',$this->post($this->form(),$headers)));
        self::assertFalse($policy->sameOrigin($this->post($this->form(),['Origin'=>'https://foreign.test']),'https://example.test'));
    }
    public function testOpaqueNullOriginRemainsRejectedForNativeFormPosts():void
    {
        $policy=new CalendarRequestPolicy();
        self::assertTrue($policy->sameOrigin($this->post($this->form()),'https://example.test'));
        foreach (['null','https://foreign.test','https://example.test.evil','https://example.test/'] as $origin) {
            self::assertFalse($policy->sameOrigin($this->post($this->form(),['Origin'=>$origin]),'https://example.test'));
        }
    }
    public function testInactiveRecurrenceAndEmptyTranslationsNormalizeWithoutInventingContent():void
    {
        $policy=new CalendarRequestPolicy();$input=$policy->input('saveEvent',$this->post($this->form()));
        self::assertSame(['frequency'=>'none'],$input['recurrence']);self::assertSame(['es'],array_keys($input['localizations']));self::assertArrayNotHasKey('description_format',$input['localizations']['es']);self::assertSame('<p>Texto</p>',$input['localizations']['es']['description']);self::assertSame(0,$input['lock_version']);self::assertFalse($input['all_day']);
        $form=$this->form();$form['recurrence']['frequency']='monthly';$input=$policy->input('saveEvent',$this->post($form));self::assertSame([],$input['recurrence']['weekdays']);self::assertSame(5,$input['recurrence']['count']);
        $form=['csrf'=>str_repeat('a',43),'kind'=>'organizers','name'=>'Nombre','localizations'=>['eu'=>['name'=>'']]];
        self::assertTrue($policy->accepts('saveDirectory',$this->post($form)));self::assertSame([],$policy->input('saveDirectory',$this->post($form))['localizations']);
    }
    public function testQueryBoundsAndHeadRejectBody():void
    {
        $policy=new CalendarRequestPolicy();
        foreach ([['page'=>'0'],['page'=>'2002'],['q'=>str_repeat('x',201)],['id'=>'1'],['q'=>[]],['actor'=>'x']] as $query)self::assertFalse($policy->accepts('index',Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/admin/calendar'],$query)));
        self::assertFalse($policy->accepts('index',Request::fromInput(['REQUEST_METHOD'=>'HEAD','REQUEST_URI'=>'/admin/calendar'],[],['x'=>'1'])));
    }
    public function testExplicitHtmlIsPreservedForDomainValidationAndUnknownFormatsAreRejected():void
    {
        $policy=new CalendarRequestPolicy();$form=$this->form();
        $html='<table><tr><th scope="col">Encuentro</th><td>TEAM &amp; equipo</td></tr></table>';
        $form['localizations']['es']['description_format']='html';$form['localizations']['es']['description']=$html;
        self::assertTrue($policy->accepts('saveEvent',$this->post($form)));
        $input=$policy->input('saveEvent',$this->post($form));
        self::assertSame($html,$input['localizations']['es']['description']);self::assertArrayNotHasKey('description_format',$input['localizations']['es']);
        foreach(['HTML','markdown','', '<script>','plain,html'] as $format){$form['localizations']['es']['description_format']=$format;self::assertFalse($policy->accepts('saveEvent',$this->post($form)));}
    }
    public function testUnknownEndModeRemovesOnlyTheTransportMarkerAndDoesNotKeepAStaleEnd():void
    {
        $policy=new CalendarRequestPolicy();$form=$this->form();$form['end_mode']='unknown';$form['ends_local']='2030-02-05T18:00';
        self::assertTrue($policy->accepts('saveEvent',$this->post($form)));$input=$policy->input('saveEvent',$this->post($form));
        self::assertNull($input['ends_local']);self::assertArrayNotHasKey('end_mode',$input);
        $form['end_mode']='known';self::assertSame('2030-02-05T18:00',$policy->input('saveEvent',$this->post($form))['ends_local']);
        $form['end_mode']='maybe';self::assertFalse($policy->accepts('saveEvent',$this->post($form)));
    }
    public function testInlinePatchAllowsOnlyCopyAndExactCasTransportBeforeRuntime():void
    {
        $policy=new CalendarRequestPolicy();$form=['csrf'=>str_repeat('a',43),'id'=>'30000000-0000-4000-8000-000000000003','locale'=>'es','field'=>'description','value'=>'<p>Fuente</p>','expected_revision'=>'1','expected_hash'=>str_repeat('b',64)];
        self::assertTrue($policy->accepts('inline',$this->post($form)));
        foreach(['slug','status','starts_local','recurrence','localizations.es.title'] as $field){$bad=$form;$bad['field']=$field;self::assertFalse($policy->accepts('inline',$this->post($bad)));}
        foreach(['expected_revision'=>'0','expected_hash'=>'bad','value'=>['nested'],'actor_user_id'=>'1'] as $key=>$value){$bad=$form;$bad[$key]=$value;self::assertFalse($policy->accepts('inline',$this->post($bad)));}
        self::assertFalse($policy->accepts('inline',$this->post($form,['Sec-Fetch-Site'=>'cross-site'])));
        self::assertFalse($policy->accepts('inline',$this->post($form,['Content-Length'=>'262145'])));
        $read=Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/admin/calendar/inline/context'],['id'=>$form['id'],'locale'=>'es']);self::assertTrue($policy->accepts('inlineContext',$read));
        $badRead=Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/admin/calendar/inline/context'],['id'=>$form['id'],'locale'=>'es','draft'=>'1']);self::assertFalse($policy->accepts('inlineContext',$badRead));
    }
}
