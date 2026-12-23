<?php
declare(strict_types=1);
namespace App\Core\Forms;

use App\Core\Http\Request;
use DateTimeImmutable;
use Throwable;

/** Session-scoped public workflow, independent of SQL, WebAdmin and mail transports.
 * The caller must keep the native session lock through submit()/editCopy().
 */
final class FormService
{
    public const SESSION_KEY='liquidstack_forms_v1';
    private const TTL=3600;
    private readonly string $endpoint;
    private readonly array $returnPaths;
    public function __construct(private readonly FormDefinitionProviderInterface $provider,private readonly FormActionRegistry $actions,array $options=[])
    {
        if(array_diff(array_keys($options),['endpoint','return_paths'])!==[])throw new FormDefinitionException('forms.configuration_invalid');
        $endpoint=$options['endpoint']??'/_liquidstack/forms/submit';if(!self::localPath($endpoint)||str_contains($endpoint,'#')||str_contains($endpoint,'?'))throw new FormDefinitionException('forms.configuration_invalid');$this->endpoint=$endpoint;
        $paths=$options['return_paths']??[];if(!is_array($paths))throw new FormDefinitionException('forms.configuration_invalid');
        foreach($paths as $locales){if(!is_array($locales))throw new FormDefinitionException('forms.configuration_invalid');foreach($locales as $path)if(!self::localPath($path))throw new FormDefinitionException('forms.configuration_invalid');}$this->returnPaths=$paths;
    }
    public function state(array &$session,string $key,string $locale,array $values=[],?int $now=null):array
    {
        $now??=time();$this->prune($session,$now);$definition=$this->definition($key,$locale);$clock=self::clock($now);
        $flash=$session[self::SESSION_KEY]['flash'][$key][$locale]??null;unset($session[self::SESSION_KEY]['flash'][$key][$locale]);
        if(is_array($flash)&&$flash['expires']>=$now){$saved=$flash['state'];$entry=$session[self::SESSION_KEY]['forms'][$saved['nonce']??'']??null;
            if(is_array($entry)){
                $terminal=in_array($entry['status'],['sent','uncertain'],true);
                if(!$terminal&&$entry['binding']!==self::binding($definition,$clock)){
                    $fresh=$this->issue($session,$definition,$locale,$now);return array_replace($fresh,['values'=>$saved['values']??[],'errors'=>[],'status'=>'conflict','message'=>FormsText::get('review',$locale)]);
                }
                return $saved;
            }
        }
        return array_replace($this->issue($session,$definition,$locale,$now),['values'=>FormValidator::redisplay($definition,$values)]);
    }
    /** Result includes private values solely for PRG. Use publicResponse() for JSON. */
    public function submit(Request $request,array &$session,string $expectedOrigin,?int $now=null):array
    {
        $now??=time();$this->prune($session,$now);$form=$request->formParams();$key=is_string($form['form_key']??null)?$form['form_key']:'';$locale=is_string($form['lang']??null)?$form['lang']:'en';
        $nonce=is_string($form['nonce']??null)?$form['nonce']:'';$entry=$session[self::SESSION_KEY]['forms'][$nonce]??null;$bound=is_array($entry)&&$entry['form_key']===$key;
        $definition=null;try{$definition=$bound&&in_array($entry['status'],['sent','uncertain'],true)?FormDefinition::fromArray($entry['definition']):$this->provider->get($key);}catch(Throwable){}
        $validLocale=$definition!==null&&in_array($locale,$definition->toArray()['locales'],true);$raw=is_array($form['fields']??null)?$form['fields']:[];
        $values=$definition!==null?FormValidator::redisplay($definition,$raw):[];$state=[];
        if($validLocale&&$bound)$state=$this->model($nonce,$entry,$definition,$locale,$now);
        $fail=fn(int $http,string $status,string $code,array $errors=[]):array=>$this->result($http,$status,$code,FormsText::get($code,$locale),$errors,$state,$values,$locale,$key);
        $type=strtolower(trim(explode(';',$request->header('content-type','')??'')[0]));$length=$request->header('content-length','0')??'0';
        if(!$request->isValid()||$request->method()!=='POST'||$request->path()!==$this->endpoint||$request->queryParams()!==[]
            ||!in_array($type,['application/x-www-form-urlencoded','multipart/form-data'],true)||!ctype_digit($length)||(int)$length>65536||$request->bodySize()>65536||$request->uploadedFiles()!==[]
            ||!$validLocale||!is_array($form['fields']??null)||array_diff(array_keys($form),['form_key','lang','nonce','csrf','captcha_answer','website','fields'])!==[]||strlen(json_encode($form,JSON_THROW_ON_ERROR))>65536)return $fail(400,'invalid','invalid');
        $origin=$request->header('origin');$fetchSite=$request->header('sec-fetch-site');
        if(!self::originValid($expectedOrigin)||($origin!==null&&$origin!==$expectedOrigin)||$fetchSite==='cross-site'||!$bound
            ||!is_string($form['csrf']??null)||!hash_equals($entry['csrf'],$form['csrf']))return $fail(403,'invalid','expired');
        if(($form['website']??'')!=='')return $fail(422,'invalid','invalid');
        if($entry['status']==='uncertain')return $fail(503,'unavailable','uncertain');
        if($entry['status']==='new'&&$entry['binding']!==self::binding($definition,self::clock($now))){
            $state=$this->issue($session,$definition,$locale,$now);return $this->result(409,'conflict','review',FormsText::get('review',$locale),[],$state,$values,$locale,$key);
        }
        if($entry['status']==='new'){
            $rate=array_values(array_filter($session[self::SESSION_KEY]['attempts']??[],static fn($at)=>is_int($at)&&$at>$now-600));
            if(count($rate)>=10)return $fail(429,'invalid','rate');$rate[]=$now;$session[self::SESSION_KEY]['attempts']=$rate;
        }
        try{$validated=FormValidator::validate($definition,$raw,$locale,self::clock($entry['status']==='sent'?$entry['created']:$now));}
        catch(FormDefinitionException){return $fail(400,'invalid','invalid');}
        $fingerprint=hash_hmac('sha256',json_encode($validated['values'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$entry['csrf']);
        if($entry['status']==='sent'){
            if($validated['errors']!==[]||!hash_equals($entry['fingerprint'],$fingerprint))return $fail(409,'conflict','used');
            return $this->result(200,'success','success',$definition->copy($locale)['success'],[],$state,[],$locale,$key);
        }
        if($validated['errors']!==[])return $fail(422,'invalid','fields',$validated['errors']);
        if($now-$entry['created']<2||!is_string($form['captcha_answer']??null)||preg_match('/\A[0-9]{1,2}\z/',$form['captcha_answer'])!==1||(int)$form['captcha_answer']!==$entry['a']+$entry['b'])return $fail(422,'invalid','captcha_error',['captcha_answer'=>FormsText::get('captcha_error',$locale)]);
        if(!$this->actions->has($definition->toArray()['action']))return $fail(503,'unavailable','unavailable');
        // Mark before the side effect. An exception can mean accepted mail followed
        // by a transport failure; that nonce must never be dispatched again.
        $session[self::SESSION_KEY]['forms'][$nonce]['status']='uncertain';
        $state['terminal']=true;
        try{$this->actions->dispatch($definition,$validated['values'],$locale,$validated['evaluation']['facts']+['rules'=>$validated['evaluation']['sets'],'definition_hash'=>$definition->hash(),'revision'=>$definition->revision()]);}
        catch(Throwable){return $fail(503,'unavailable','uncertain');}
        $session[self::SESSION_KEY]['forms'][$nonce]['status']='sent';$session[self::SESSION_KEY]['forms'][$nonce]['fingerprint']=$fingerprint;
        return $this->result(200,'success','success',$definition->copy($locale)['success'],[],$state,[],$locale,$key);
    }
    /** Caller enforces authorised inline capability and same-origin transport. */
    public function editCopy(array &$session,string $key,string $locale,string $nonce,string $csrf,string $path,string $value,string $expectedHash,?int $now=null):array
    {
        $now??=time();$this->prune($session,$now);$entry=$session[self::SESSION_KEY]['forms'][$nonce]??null;
        if(!is_array($entry)||$entry['form_key']!==$key||!hash_equals($entry['csrf'],$csrf)||$entry['status']!=='new')throw new FormDefinitionException('forms.context_expired');
        $current=$this->definition($key,$locale);
        if(!hash_equals($current->hash(),$expectedHash)||!hash_equals($entry['hash'],$expectedHash)||$entry['binding']!==self::binding($current,self::clock($now)))throw new FormDefinitionException('forms.definition_conflict');
        if(!$this->provider instanceof EditableFormDefinitionProviderInterface)throw new FormDefinitionException('forms.copy_read_only');
        $updated=$this->provider->saveCopy($key,$locale,$path,$value,$expectedHash);$state=$this->issue($session,$updated,$locale,$now);
        return ['ok'=>true,'code'=>'forms.copy_saved','definition'=>$updated->project(self::clock($now)),'definition_hash'=>$updated->hash(),'published_revision'=>$updated->revision(),'state'=>$state];
    }
    public function publicResponse(array $result):array
    {
        $payload=$result['payload'];unset($payload['state']['values']);return $payload;
    }
    public function storeFlash(array &$session,array $result,?int $now=null):void
    {
        if(($result['payload']['state']??[])===[])return;
        $state=$result['payload']['state'];$state['values']=$result['values'];$state['status']=$result['payload']['status'];$state['message']=$result['payload']['message'];$state['errors']=$result['payload']['field_errors'];
        $session[self::SESSION_KEY]['flash'][$result['form_key']][$result['locale']]=['expires'=>($now??time())+300,'state'=>$state];
    }
    public function returnPath(string $key,string $locale):string{return $this->returnPaths[$key][$locale]??'/';}
    private function issue(array &$session,FormDefinition $definition,string $locale,int $now):array
    {
        $forms=&$session[self::SESSION_KEY]['forms'];$forms??=[];while(count($forms)>=24)array_shift($forms);$nonce=bin2hex(random_bytes(16));
        $entry=['form_key'=>$definition->key(),'hash'=>$definition->hash(),'binding'=>self::binding($definition,self::clock($now)),'definition'=>$definition->toArray(),'owner'=>$this->provider->owner($definition->key()),'csrf'=>bin2hex(random_bytes(32)),'a'=>random_int(1,9),'b'=>random_int(1,9),'created'=>$now,'status'=>'new','fingerprint'=>''];
        $forms[$nonce]=$entry;return $this->model($nonce,$entry,$definition,$locale,$now);
    }
    private function model(string $nonce,array $entry,FormDefinition $definition,string $locale,int $now):array
    {
        $clock=self::clock(in_array($entry['status'],['sent','uncertain'],true)?$entry['created']:$now);$facts=$definition->facts($clock);$tokens=['year'=>(string)$facts['year']];
        foreach($facts['date_ranges'] as $id=>$range){$tokens['birth_year_min:'.$id]=substr($range['min'],0,4);$tokens['birth_year_max:'.$id]=substr($range['max'],0,4);}
        if(count($facts['date_ranges'])===1){$range=reset($facts['date_ranges']);$tokens['birth_year_min']=substr($range['min'],0,4);$tokens['birth_year_max']=substr($range['max'],0,4);}$facts['tokens']=$tokens;
        $ui=[];foreach($definition->toArray()['locales'] as $language)$ui[$language]=FormsText::all($language);
        return ['definition'=>$definition->project($clock),'definition_hash'=>$definition->hash(),'form_key'=>$definition->key(),'locale'=>$locale,'owner'=>$entry['owner'],'nonce'=>$nonce,'csrf'=>$entry['csrf'],'challenge'=>$entry['a'].' + '.$entry['b'],'action'=>$this->endpoint,'status'=>'idle','terminal'=>in_array($entry['status'],['sent','uncertain'],true),'message'=>'','errors'=>[],'values'=>[],'facts'=>$facts,'ui'=>$ui[$locale],'ui_by_locale'=>$ui];
    }
    private function definition(string $key,string $locale):FormDefinition
    {
        $definition=$this->provider->get($key);if($definition===null)throw new FormDefinitionException('forms.definition_unknown');$definition->copy($locale);return $definition;
    }
    private function prune(array &$session,int $now):void
    {
        foreach($session[self::SESSION_KEY]['forms']??[] as $nonce=>$entry)if(!is_array($entry)||($entry['created']??0)<$now-self::TTL)unset($session[self::SESSION_KEY]['forms'][$nonce]);
        foreach($session[self::SESSION_KEY]['flash']??[] as $key=>$locales)foreach($locales as $locale=>$flash)if(($flash['expires']??0)<$now)unset($session[self::SESSION_KEY]['flash'][$key][$locale]);
    }
    private function result(int $http,string $status,string $code,string $message,array $errors,array $state,array $values,string $locale,string $key):array
    {
        if($state!==[]){$state['status']=$status;$state['message']=$message;$state['errors']=$errors;if($status==='success'||$code==='uncertain')$state['terminal']=true;}
        return ['http'=>$http,'locale'=>$locale,'form_key'=>$key,'values'=>$values,'redirect'=>$this->returnPath($key,$locale),'payload'=>['ok'=>$status==='success','status'=>$status,'code'=>'forms.'.$code,'message'=>$message,'field_errors'=>$errors,'state'=>$state]];
    }
    private static function binding(FormDefinition $definition,DateTimeImmutable $clock):string{return $definition->hash().':'.$definition->facts($clock)['year'];}
    private static function clock(int $now):DateTimeImmutable{return new DateTimeImmutable('@'.$now);}
    private static function localPath(mixed $path):bool{return is_string($path)&&strlen($path)<=2048&&str_starts_with($path,'/')&&!str_starts_with($path,'//')&&!str_contains($path,'\\')&&preg_match('/[\x00-\x20\x7f]/',$path)!==1;}
    private static function originValid(string $origin):bool{$parts=parse_url($origin);return is_array($parts)&&in_array($parts['scheme']??null,['http','https'],true)&&isset($parts['host'])&&!isset($parts['user'])&&!isset($parts['pass'])&&(!isset($parts['path'])||$parts['path']==='')&&!isset($parts['query'])&&!isset($parts['fragment']);}
}
