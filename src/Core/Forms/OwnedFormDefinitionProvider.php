<?php
declare(strict_types=1);
namespace App\Core\Forms;
/** Admin ownership deliberately masks a file definition even while unpublished. */
final class OwnedFormDefinitionProvider implements EditableFormDefinitionProviderInterface
{
    public function __construct(private readonly FormDefinitionProviderInterface $files,private readonly FormDefinitionProviderInterface $managed){}
    private function source(string $key):FormDefinitionProviderInterface{return $this->managed->owns($key)?$this->managed:$this->files;}
    public function get(string $key):?FormDefinition{return $this->source($key)->get($key);}
    public function owns(string $key):bool{return $this->managed->owns($key)||$this->files->owns($key);}
    public function owner(string $key):string{return $this->source($key)->owner($key);}
    public function all():array{$all=[];foreach($this->files->all() as $definition)if(!$this->managed->owns($definition->key()))$all[$definition->key()]=$definition;foreach($this->managed->all() as $definition)$all[$definition->key()]=$definition;return array_values($all);}
    public function saveCopy(string $key,string $locale,string $path,string $value,string $expectedHash):FormDefinition{$source=$this->source($key);if(!$source instanceof EditableFormDefinitionProviderInterface)throw new FormDefinitionException('forms.copy_read_only');return $source->saveCopy($key,$locale,$path,$value,$expectedHash);}
}
