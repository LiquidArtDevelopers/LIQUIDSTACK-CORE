<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\Http\{Request,Response};
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\{WebAdminAuthorizationService,WebAdminMutationActorGate};
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Http\{WebAdminHttpResponseFactory,WebAdminPageAssets,WebAdminShellContext,WebAdminShellContextFactory};
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
final class WebAdminAccountsAccess implements AccountsAdminAccess
{
    public function __construct(private readonly WebAdminConfig $config, private readonly WebAdminAuthenticationService $authentication, private readonly WebAdminAuthorizationService $authorization, private readonly WebAdminMutationActorGate $mutations, private readonly WebAdminNavigationCatalog $navigation) {}
    public function resolve(Request $request): AccountsAdminActor|Response
    {
        $responses = new WebAdminHttpResponseFactory($this->config);
        $token = $request->cookie($this->config->cookieName());
        if (!is_string($token) || !$this->authorization->mayAccessWebAdmin($token)) return $responses->redirect($this->config->basePath() . '/login');
        if (!$this->authorization->hasCapability($token, self::MANAGE)) return $responses->plain(403,
            WebAdminUi::text('No tienes permiso para gestionar las cuentas web.', 'Ez duzu webguneko kontuak kudeatzeko baimenik.'));
        if ($request->method() === 'HEAD') return new AccountsAdminActor($token, '');
        $person = $this->authentication->resolveAuthenticatedSession($token);
        if ($person === null) return $responses->redirect($this->config->basePath() . '/login');
        $csrf = $this->authentication->authenticatedCsrfToken($token)?->csrfToken();
        return is_string($csrf) ? new AccountsAdminActor($token, $csrf, $person->userPublicId()) : $responses->redirect($this->config->basePath() . '/login');
    }
    public function can(AccountsAdminActor $actor, string $capability): bool { return $this->authorization->hasCapability($actor->sessionToken(), $capability); }
    public function authorizeMutation(AccountsAdminActor $actor, array $capabilities): void
    {
        if ($this->mutations->authorizeAll($actor->sessionToken(), $actor->csrfToken(), $capabilities) === null) throw new AccountsAdminDenied('accounts.admin.unauthorized');
    }
    public function shell(AccountsAdminActor $actor, string $activePath): WebAdminShellContext
    {
        return (new WebAdminShellContextFactory($this->config->basePath(), $this->authorization, $this->navigation))->create(
            $actor->sessionToken(), $actor->csrfToken(), $activePath,
            assets: new WebAdminPageAssets(
                ['/assets/modules/accounts/accounts-admin.css'],
                ['/assets/modules/accounts/accounts-admin.js'],
                revision: 3
            )
        );
    }
}
