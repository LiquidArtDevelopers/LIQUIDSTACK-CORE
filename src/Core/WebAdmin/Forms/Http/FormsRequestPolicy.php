<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms\Http;
use App\Core\Http\Request;
/** Reject malformed/unbounded browser input before any database connection. */
final class FormsRequestPolicy
{
    public function accepts(string $operation,Request $request): bool
    {
        if(!$request->isValid()||!$request->hasValidHeaders()||$request->uploadedFiles()!==[])return false;
        $read=in_array($operation,['index','edit','newForm','export','inlineContext'],true);
        if($read){
            if(!in_array($request->method(),['GET','HEAD'],true)||$request->formParams()!==[])return false;$values=$request->queryParams();
            if(array_diff(array_keys($values),['key','locale','saved','revision'])!==[])return false;
        }else{
            if(!in_array($operation,['save','publish','preview','adopt','inline'],true)||$request->method()!=='POST'||$request->queryParams()!==[]||$request->isMultipartFormData())return false;
            if(strtolower(explode(';',(string)$request->header('Content-Type'))[0])!=='application/x-www-form-urlencoded'||strtolower((string)$request->header('Sec-Fetch-Site'))==='cross-site')return false;
            $length=$request->header('Content-Length');if($length!==null&&(preg_match('/\A[0-9]{1,7}\z/',$length)!==1||(int)$length>524288))return false;
            $values=$request->formParams();if(array_diff(array_keys($values),['csrf','key','lock_version','definition','locale','path','value','expected_revision','expected_hash','confirm','values','today'])!==[]||!is_string($values['csrf']??null)||strlen($values['csrf'])<32||strlen($values['csrf'])>128)return false;
        }
        foreach($values as $key=>$value)if(!is_string($value)||strlen($value)>(in_array($key,['definition','values'],true)?450000:($key==='value'?16000:200))||preg_match('//u',$value)!==1||str_contains($value,"\0"))return false;
        if(isset($values['key'])&&preg_match('/\A[a-z][a-z0-9_]{0,63}\z/',$values['key'])!==1)return false;
        foreach(['lock_version','revision'] as $integer)if(isset($values[$integer])&&preg_match('/\A[0-9]{1,9}\z/',$values[$integer])!==1)return false;
        if(isset($values['locale'])&&preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/',$values['locale'])!==1)return false;
        return true;
    }
    public function sameOrigin(Request $request,string $origin): bool { $submitted=$request->header('Origin');return $request->method()!=='POST'||$submitted===null||hash_equals($origin,$submitted); }
}
