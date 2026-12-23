<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\AccountsService;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Environment\ProjectRuntimeProfile;
final class AccountsHttpRuntime
{
    public function __construct(public readonly AccountsConfig $config, public readonly AccountsService $service, public readonly ProjectRuntimeProfile $profile, public readonly string $projectRoot, public readonly ?AccountsFileLocator $files = null) {}
    public function cookies(): AccountsCookieFactory { return new AccountsCookieFactory($this->config, !$this->profile->isDevelopmentLoopbackHttp()); }
}
