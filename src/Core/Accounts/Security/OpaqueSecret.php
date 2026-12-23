<?php
declare(strict_types=1);
namespace App\Core\Accounts\Security;
use LogicException;
use WeakMap;

/** Process-local storage: object casts/export/debug never contain the bytes. */
final class OpaqueSecret
{
    private static ?WeakMap $values=null;
    private function __construct(){}
    public static function fromString(#[\SensitiveParameter]string $value):self
    {
        $secret=new self();self::$values??=new WeakMap();self::$values[$secret]=$value;return $secret;
    }
    public function reveal():string
    {
        $value=self::$values[$this]??null;if(!is_string($value)){throw new LogicException('Account secret is unavailable.');}return $value;
    }
    public function __debugInfo():array{return ['secret'=>'[redacted]'];}
    public function __serialize():array{throw new LogicException('Account secrets cannot be serialized.');}
    public function __unserialize(array $data):void{throw new LogicException('Account secrets cannot be unserialized.');}
    private function __clone(){}
}
