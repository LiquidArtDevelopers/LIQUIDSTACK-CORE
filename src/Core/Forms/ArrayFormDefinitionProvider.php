<?php
declare(strict_types=1);
namespace App\Core\Forms;
final class ArrayFormDefinitionProvider implements FormDefinitionProviderInterface
{
    private array $definitions=[];
    public function __construct(array $definitions,private readonly string $source='code')
    {
        if(!in_array($source,['code','admin'],true))throw new FormDefinitionException();
        foreach($definitions as $definition){$d=$definition instanceof FormDefinition?$definition:FormDefinition::fromArray($definition);if(isset($this->definitions[$d->key()]))throw new FormDefinitionException();$this->definitions[$d->key()]=$d;}
    }
    public function get(string $key):?FormDefinition{return $this->definitions[$key]??null;}
    public function all():array{return array_values($this->definitions);}
    public function owns(string $key):bool{return isset($this->definitions[$key]);}
    public function owner(string $key):string{return $this->owns($key)?$this->source:'';}
}
