<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms;

use App\Core\Forms\FormDefinition;
use App\Core\Forms\FormCopyPatch;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\SystemClock;
use Throwable;

final class FormsService
{
    public function __construct(private readonly PdoFormsRepository $repository, private readonly WebAdminMutationActorGate $gate, private readonly array $actions, private readonly array $locales, private readonly ClockInterface $clock=new SystemClock()) {}
    public function save(string $key,int $expected,array $definition,#[\SensitiveParameter]string $sid,#[\SensitiveParameter]string $csrf): array
    {
        return $this->repository->transaction(function()use($key,$expected,$definition,$sid,$csrf):array{
            $actor=$this->gate->authorizeAll($sid,$csrf,['webadmin.forms.view','webadmin.forms.manage']); if($actor===null)throw new FormsException('forms.unauthorized');
            $definition=$this->validate($key,$definition); return $this->repository->put($key,$expected,$definition,false,$actor,$this->clock->now());
        });
    }
    public function publish(string $key,int $expected,#[\SensitiveParameter]string $sid,#[\SensitiveParameter]string $csrf): array
    {
        return $this->repository->transaction(function()use($key,$expected,$sid,$csrf):array{
            $actor=$this->gate->authorizeAll($sid,$csrf,['webadmin.forms.view','webadmin.forms.manage','webadmin.forms.publish']); if($actor===null)throw new FormsException('forms.unauthorized');
            $old=$this->repository->record($key,true)??throw new FormsException('forms.not_found');
            if($old['lock_version']!==$expected)throw new FormsException('forms.conflict');
            if(!$old['dirty'])return $old;
            return $this->repository->put($key,$expected,$this->validate($key,$old['draft']),true,$actor,$this->clock->now());
        });
    }
    public function adopt(FormDefinition $source,#[\SensitiveParameter]string $sid,#[\SensitiveParameter]string $csrf): array
    {
        return $this->repository->transaction(function()use($source,$sid,$csrf):array{
            $actor=$this->gate->authorizeAll($sid,$csrf,['webadmin.forms.view','webadmin.forms.manage','webadmin.forms.publish']);if($actor===null)throw new FormsException('forms.unauthorized');
            if($this->repository->record($source->key(),true)!==null)throw new FormsException('forms.conflict');
            return $this->repository->put($source->key(),0,$this->validate($source->key(),$source->toArray()),true,$actor,$this->clock->now());
        });
    }
    /** Copy-only inline publication never publishes someone else's pending draft. */
    public function inline(string $key,string $locale,string $path,string $value,int $revision,#[\SensitiveParameter]string $sid,#[\SensitiveParameter]string $csrf): array
    {
        return $this->repository->transaction(function()use($key,$locale,$path,$value,$revision,$sid,$csrf):array{
            $actor=$this->gate->authorizeAll($sid,$csrf,['webadmin.forms.view','webadmin.forms.manage','webadmin.forms.publish']); if($actor===null)throw new FormsException('forms.unauthorized');
            $old=$this->repository->record($key,true)??throw new FormsException('forms.not_found');
            if($old['published']===null||$old['published_revision']!==$revision)throw new FormsException('forms.conflict');
            if($old['dirty'])throw new FormsException('forms.pending_draft');
            $definition=self::patchCopy($old['published'],$locale,$path,$value);
            return $this->repository->put($key,$old['lock_version'],$this->validate($key,$definition),true,$actor,$this->clock->now());
        });
    }
    /** The code-owner writer is injected by the runtime, never selected by a request path. */
    public function fileInline(callable $writer,#[\SensitiveParameter]string $sid,#[\SensitiveParameter]string $csrf): FormDefinition
    {
        return $this->repository->transaction(function()use($writer,$sid,$csrf):FormDefinition{
            if($this->gate->authorizeAll($sid,$csrf,['webadmin.forms.view','webadmin.forms.manage','webadmin.forms.publish'])===null)throw new FormsException('forms.unauthorized');
            return $writer();
        });
    }
    public function validate(string $key,array $definition): array
    {
        PdoFormsRepository::key($key);
        if(($definition['key']??null)!==$key)throw new FormsException('forms.validation',['key'=>'immutable']);
        if(!in_array($definition['action']??null,$this->actions,true))throw new FormsException('forms.validation',['action'=>'unregistered']);
        if(array_diff($definition['locales']??[],$this->locales)!==[])throw new FormsException('forms.validation',['locales'=>'unsupported']);
        try{return FormDefinition::fromArray($definition)->toArray();}catch(Throwable $e){throw new FormsException('forms.validation',method_exists($e,'fieldErrors')?$e->fieldErrors():['definition'=>'invalid']);}
    }
    public static function patchCopy(array $definition,string $locale,string $path,string $value): array
    {
        try{return FormCopyPatch::apply(FormDefinition::fromArray($definition),$locale,$path,$value)->toArray();}catch(Throwable){throw new FormsException('forms.validation',['path'=>'not_editable_or_tokens_changed']);}
    }
}
