<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms\Http;
use App\Core\Forms\FileFormDefinitionProvider;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Forms\FormsService;
use App\Core\WebAdmin\Forms\PdoFormsRepository;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
final class FormsHttpRuntime
{
    public function __construct(public readonly WebAdminConfig $config,public readonly WebAdminAuthenticationService $authentication,public readonly WebAdminAuthorizationService $authorization,public readonly PdoFormsRepository $repository,public readonly FormsService $service,public readonly WebAdminNavigationCatalog $navigation,public readonly array $locales,public readonly array $actions,public readonly FileFormDefinitionProvider $files,public readonly bool $allowFileWrites=false) {}
}
