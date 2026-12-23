<?php
declare(strict_types=1);
namespace App\Core\Forms;
use Closure;
/** Actions are registered by trusted project code; definition authors select IDs only. */
final class FormActionRegistry
{
    public function __construct(private readonly array $handlers)
    {
        foreach($handlers as $key=>$handler)if(!is_string($key)||preg_match('/\A[a-z][a-z0-9_]{0,63}\z/',$key)!==1||!$handler instanceof Closure)throw new FormDefinitionException('forms.action_invalid');
    }
    public function keys():array{return array_keys($this->handlers);}
    public function has(string $key):bool{return isset($this->handlers[$key]);}
    public function dispatch(FormDefinition $definition,#[\SensitiveParameter] array $values,string $locale,array $facts):void
    {
        $key=$definition->toArray()['action'];if(!$this->has($key))throw new FormDefinitionException('forms.action_unknown');($this->handlers[$key])($values,$locale,$definition,$facts);
    }
}
