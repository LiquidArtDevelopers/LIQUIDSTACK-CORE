<?php

declare(strict_types=1);

namespace App\Core\Accounts\Http;

use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\{PrivateRouteTransportPolicy, Request, Response};
use App\Core\Modules\ModuleRuntimeContext;
use Throwable;

/** Separate from /context so public shells never cache CSRF values or private page HTML. */
final class AccountsLogoutForm
{
    public function __construct(
        private readonly AccountsHttpRuntimeFactoryInterface $factory,
        private readonly AccountsRequestPolicy $policy
    ) {
    }

    public function respond(?ModuleRuntimeContext $context, ?AccountsConfig $config, Request $request): Response
    {
        $responses = new AccountsHttpResponseFactory();
        if (!$context?->environmentIsUsable() || !$config) {
            return $responses->plain(503, 'Accounts unavailable');
        }
        try {
            $profile = ProjectRuntimeProfile::fromEnvironment($context->environment());
            $locale = $request->header('x-liquidstack-locale');
            if (!$this->policy->accepts('context', $request)
                || !(new PrivateRouteTransportPolicy())->accepts($request, $context->environment())
                || !$this->policy->sameOrigin($request, $profile->origin(), $profile->authority())
                || !is_string($locale) || !in_array($locale, $config->locales(), true)) {
                return $responses->plain(400, 'Bad request');
            }
            $token = $request->cookie($config->cookieName());
            if (!is_string($token) || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token) !== 1) {
                return $responses->plain(401, 'Authentication required');
            }
            $session = $this->factory->create($context, $config)->service->sessionReadonly($token);
            if (!$session?->isAuthenticated()) {
                return $responses->plain(401, 'Authentication required');
            }
            $page = new AccountsPageState($config, $locale, 'private', $session->csrfToken(), principal: $session->principal());
            return $responses->html(200, (new AccountsAuthHtmlRenderer())->logoutForm($page))
                ->withAddedHeader('Cross-Origin-Resource-Policy', 'same-origin');
        } catch (Throwable) {
            return $responses->plain(503, 'Accounts unavailable');
        }
    }
}
