<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\Configuration\{AccountsConfig,AccountsConfigLoader};
use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\{PrivateRouteTransportPolicy,Request,Response};
use App\Core\Modules\ModuleRuntimeContext;
use Throwable;
/** Explicit, pre-DOCTYPE hook for native project SSR pages. No parallel router or PHP identity session. */
final class AccountsPageBootstrap
{
    public function __construct(private readonly AccountsHttpRuntimeFactoryInterface $factory = new AccountsHttpRuntimeFactory()) {}
    public function prepare(ModuleRuntimeContext $context, Request $request, string $kind, ?string $locale = null, string $permission = 'portal'): AccountsPageState|Response
    {
        $result = $this->preparePage($context, $request, $kind, $locale, $permission);
        return $result instanceof Response && $request->method() === 'HEAD' ? $result->withoutBody() : $result;
    }
    private function preparePage(ModuleRuntimeContext $context, Request $request, string $kind, ?string $locale, string $permission): AccountsPageState|Response
    {
        $responses = new AccountsHttpResponseFactory();
        try {
            $config = (new AccountsConfigLoader())->load($context->projectRoot(), $context->environment());
            $profile = ProjectRuntimeProfile::fromEnvironment($context->environment());
            if (!$context->environmentIsUsable() || !$request->isValid() || !in_array($request->method(), ['GET', 'HEAD'], true) || $request->formParams() !== [] || $request->body() !== '' || !$this->authorityAndTransport($request, $context, $profile)) return $responses->plain(400, 'Bad request');
            $kind = match ($kind) { 'recovery' => 'recover', default => $kind };
            $locale ??= $this->localeForPath($config, $request->path());
            if (!is_string($locale) || !in_array($locale, $config->locales(), true)) return $responses->plain(404, 'Not found');
            $public = $config->publicPaths($locale);
            if (($kind === 'private' && !in_array($request->path(), [$public['home'], $public['documents'], $public['communications']], true)) || ($kind !== 'private' && ($public[$kind] ?? null) !== $request->path())) return $responses->plain(404, 'Not found');
            $allowed = $kind === 'reset' ? ['token', 'status'] : ($kind === 'login' ? ['status'] : []);
            if (array_diff(array_keys($request->queryParams()), $allowed) !== []) return $responses->plain(400, 'Bad request');
            foreach ($request->queryParams() as $value) if (!is_string($value) || strlen($value) > 128) return $responses->plain(400, 'Bad request');
            $runtime = $this->factory->create($context, $config); $cookies = $runtime->cookies();
            $authenticated = $request->method() === 'HEAD' ? $runtime->service->sessionReadonly($request->cookie($config->cookieName())) : $runtime->service->session($request->cookie($config->cookieName()));
            if ($kind === 'private') {
                if ($authenticated === null) {
                    $response = $responses->redirect($public['login']);
                    return $request->method() === 'HEAD' ? $response : $response->withAddedHeader('Set-Cookie', $cookies->expire($config->cookieName()));
                }
                if ($authenticated->principal() === null || !$authenticated->principal()->hasPermission($permission)) {
                    if ($request->method() === 'HEAD') return $responses->html(403, '')->withoutBody();
                    $deniedPage = new AccountsPageState($config, $locale, 'private', $authenticated->csrfToken(), principal: $authenticated->principal());
                    return $responses->html(403, (new AccountsAuthHtmlRenderer())->accessDenied($deniedPage));
                }
                if ($request->method() === 'HEAD') return $responses->plain(200, '')->withoutBody();
                return new AccountsPageState($config, $locale, 'private', $authenticated->csrfToken(), principal: $authenticated->principal());
            }
            // Reset links are capabilities. They may be used while a different account is signed in;
            // other auth pages simply return an already authenticated visitor to the private home.
            if ($authenticated !== null && $kind !== 'reset') return $responses->redirect($public['home']);
            $rawToken = $request->query('token');
            if ($kind === 'reset' && $rawToken !== null) {
                $valid = is_string($rawToken) && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $rawToken) === 1 && $runtime->service->resetTokenIsValid($rawToken);
                $response = $responses->redirect($public['reset'] . ($valid ? '' : '?status=invalid'));
                if ($request->method() !== 'HEAD') $response = $response->withAddedHeader('Set-Cookie', $valid ? $cookies->action($rawToken) : $cookies->expire($config->actionCookieName()));
                return $response;
            }
            if ($request->method() === 'HEAD') return $responses->plain(200, '')->withoutBody();
            $cookieHeaders = [];
            $preauth = $runtime->service->preAuthenticationSession($request->cookie($config->preAuthenticationCookieName()));
            if ($preauth === null) {
                $preauth = $runtime->service->beginSession($request->clientIp() ?? 'unidentified-peer');
                $cookieHeaders[] = $cookies->preauth($preauth);
            }
            $message = ''; $state = ''; $canSubmit = true; $acceptanceVersion = null;
            if ($kind === 'reset') {
                $action = $request->cookie($config->actionCookieName()) ?? '';
                if (!$runtime->service->resetTokenIsValid($action)) { $message = AccountsText::text($locale, 'invalidToken'); $state = 'error'; $canSubmit = false; }
                elseif ($config->acceptanceVersion() !== null) $acceptanceVersion = $runtime->service->requiredAcceptanceVersion($action);
            } elseif ($kind === 'login') {
                $notice = match ($request->query('status')) { 'requested' => 'requested', 'reset' => 'resetDone', 'logout' => 'loggedOut', default => null };
                if ($notice !== null) { $message = AccountsText::text($locale, $notice); $state = 'success'; }
            }
            return new AccountsPageState($config, $locale, $kind, $preauth->csrfToken(), feedback: $message, status: $state, canSubmit: $canSubmit, cookieHeaders: $cookieHeaders, acceptanceVersion: $acceptanceVersion);
        } catch (Throwable) { return $responses->plain(503, 'El acceso privado no está disponible. Inténtalo más tarde.'); }
    }
    private function localeForPath(AccountsConfig $config, string $path): ?string
    {
        foreach ($config->locales() as $locale) if (in_array($path, $config->publicPaths($locale), true)) return $locale;
        return null;
    }
    private function authorityAndTransport(Request $request, ModuleRuntimeContext $context, ProjectRuntimeProfile $profile): bool
    {
        return $request->header('host') === $profile->authority() && (new PrivateRouteTransportPolicy())->accepts($request, $context->environment());
    }
}
