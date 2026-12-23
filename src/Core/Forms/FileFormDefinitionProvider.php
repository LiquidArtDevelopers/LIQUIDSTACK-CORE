<?php
declare(strict_types=1);
namespace App\Core\Forms;

/** Only explicitly registered project JSON files may be read or edited. */
final class FileFormDefinitionProvider implements EditableFormDefinitionProviderInterface
{
    private readonly string $root;
    private readonly array $catalog;
    public function __construct(string $projectRoot,?array $catalog=null)
    {
        $root=realpath($projectRoot);if($root===false||!is_dir($root))throw new FormDefinitionException('forms.catalog_invalid');$this->root=str_replace('\\','/',$root);
        if($catalog===null){$config=$this->root.'/App/config/forms.php';$catalog=is_file($config)?(static fn($file)=>require $file)($config):[];}
        if(!is_array($catalog)||count($catalog)>256)throw new FormDefinitionException('forms.catalog_invalid');
        foreach($catalog as $key=>$path)if(!is_string($key)||preg_match('/\A[a-z][a-z0-9_]{0,63}\z/',$key)!==1||!is_string($path)||preg_match('/\AApp\/config\/forms\/[a-zA-Z0-9_\/-]+\.json\z/',$path)!==1||str_contains($path,'//'))throw new FormDefinitionException('forms.catalog_invalid');
        $this->catalog=$catalog;
    }
    public function owns(string $key):bool{return array_key_exists($key,$this->catalog);}
    public function owner(string $key):string{return $this->owns($key)?'code':'';}
    public function get(string $key):?FormDefinition
    {
        if(!$this->owns($key))return null;return $this->read($this->path($key),$key);
    }
    public function all():array{$all=[];foreach(array_keys($this->catalog) as $key)$all[]=$this->get($key);return $all;}
    public function saveCopy(string $key,string $locale,string $path,string $value,string $expectedHash):FormDefinition
    {
        if(preg_match('/\A[a-f0-9]{64}\z/',$expectedHash)!==1)throw new FormDefinitionException('forms.definition_conflict');
        $file=$this->path($key);$lockFile=$file.'.lock';if(is_link($lockFile))throw new FormDefinitionException('forms.catalog_invalid');
        $lock=@fopen($lockFile,'c+b');if($lock===false)throw new FormDefinitionException('forms.copy_write_failed');
        $temp=null;
        try{if(!flock($lock,LOCK_EX))throw new FormDefinitionException('forms.copy_write_failed');
            $file=$this->path($key);$current=$this->read($file,$key);if(!hash_equals($current->hash(),$expectedHash))throw new FormDefinitionException('forms.definition_conflict');
            $updated=FormCopyPatch::apply($current,$locale,$path,$value);$json=json_encode($updated->toArray(),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";if(strlen($json)>1048576)throw new FormDefinitionException('forms.definition_too_large');
            $temp=tempnam(dirname($file),'.forms-');if($temp===false||file_put_contents($temp,$json,LOCK_EX)!==strlen($json))throw new FormDefinitionException('forms.copy_write_failed');
            if(!@rename($temp,$file))throw new FormDefinitionException('forms.copy_write_failed');$temp=null;return $updated;
        }finally{if(is_string($temp)&&is_file($temp))@unlink($temp);flock($lock,LOCK_UN);fclose($lock);}
    }
    private function path(string $key):string
    {
        if(!$this->owns($key))throw new FormDefinitionException('forms.definition_unknown');$relative=$this->catalog[$key];$parts=explode('/',$relative);$cursor=$this->root;
        foreach($parts as $part){$cursor.='/'.$part;if(is_link($cursor))throw new FormDefinitionException('forms.catalog_invalid');}
        $resolved=realpath($cursor);$base=realpath($this->root.'/App/config/forms');
        if($resolved===false||$base===false||!is_file($resolved)||!str_starts_with(str_replace('\\','/',$resolved),str_replace('\\','/',$base).'/'))throw new FormDefinitionException('forms.catalog_invalid');
        return $resolved;
    }
    private function read(string $file,string $key):FormDefinition
    {
        $size=filesize($file);if($size===false||$size>1048576)throw new FormDefinitionException('forms.definition_too_large');$json=@file_get_contents($file,false,null,0,1048577);
        if(!is_string($json)||strlen($json)>1048576)throw new FormDefinitionException('forms.definition_invalid');
        try{$data=json_decode($json,true,32,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new FormDefinitionException('forms.definition_invalid');}
        if(!is_array($data))throw new FormDefinitionException();$definition=FormDefinition::fromArray($data);if($definition->key()!==$key)throw new FormDefinitionException('forms.catalog_invalid');return $definition;
    }
}
