<?php
declare(strict_types=1);
namespace App\Core\Accounts;
use App\Core\Accounts\Domain\{AccountProfile,InvalidProfile};
use App\Core\Accounts\Persistence\AccountsProfileRepository;
use App\Core\Accounts\Support\{Clock,SystemClock};

final class AccountsProfileStore
{
    private Clock $clock;
    public function __construct(private readonly AccountsProfileRepository $repository,?Clock $clock=null){$this->clock=$clock??new SystemClock();}
    private function namespaceValid(string $namespace):void{if(preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/',$namespace)!==1){throw new InvalidProfile();}}
    public function get(string $accountId,string $namespace):?AccountProfile{$this->namespaceValid($namespace);return $this->repository->get($accountId,$namespace);}
    public function put(string $accountId,string $namespace,#[\SensitiveParameter]array $data,int $expectedRevision,?callable $guard=null):AccountProfile
    {
        $this->namespaceValid($namespace);if($expectedRevision<0){throw new InvalidProfile();}
        try{$json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE,64);}catch(\JsonException){throw new InvalidProfile();}
        if(strlen($json)>65536){throw new InvalidProfile();}
        return $this->repository->put($accountId,$namespace,$json,$expectedRevision,$this->clock->now()->getTimestamp(),$guard);
    }
}
