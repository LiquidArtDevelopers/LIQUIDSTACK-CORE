<?php
declare(strict_types=1);
namespace App\Core\Forms;
final class FormCopyPatch
{
    /** Patch one existing plain-text scalar. Structure and placeholder names stay immutable. */
    public static function apply(FormDefinition $definition,string $locale,string $path,string $value):FormDefinition
    {
        if(preg_match('/\A(?:title|intro|submit|success|fields\.[a-z][a-z0-9_]{0,63}\.(?:label|help|placeholder|options\.[a-z][a-z0-9_]{0,63})|blocks\.[a-z][a-z0-9_]{0,63}\.(?:title|text|columns\.[0-7]|rows\.[0-9]{1,2}\.[0-7]))\z/',$path)!==1)throw new FormDefinitionException('forms.copy_path_invalid');
        $data=$definition->toArray();if(!isset($data['copy'][$locale]))throw new FormDefinitionException('forms.locale_unknown');
        $target=&$data['copy'][$locale];foreach(explode('.',$path) as $part){if(!is_array($target)||!array_key_exists($part,$target))throw new FormDefinitionException('forms.copy_path_invalid');$target=&$target[$part];}
        if(!is_string($target))throw new FormDefinitionException('forms.copy_path_invalid');
        preg_match_all('/\{[^{}]+\}/u',$target,$previous);preg_match_all('/\{[^{}]+\}/u',$value,$next);sort($previous[0]);sort($next[0]);
        if($previous[0]!==$next[0])throw new FormDefinitionException('forms.copy_tokens_changed');
        $target=$value;unset($target);$data['revision']++;return FormDefinition::fromArray($data);
    }
}
