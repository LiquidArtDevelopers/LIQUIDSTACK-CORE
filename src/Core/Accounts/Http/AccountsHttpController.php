<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\Domain\{AcceptanceRequired,InvalidCredentials,InvalidCsrf,InvalidActionToken,InvalidPassword,RateLimitExceeded};
use App\Core\Http\{Request,Response};
use Throwable;
final class AccountsHttpController
{
    public function __construct(private readonly AccountsHttpRuntime $runtime, private readonly AccountsRequestPolicy $policy = new AccountsRequestPolicy(), private readonly AccountsAuthHtmlRenderer $renderer = new AccountsAuthHtmlRenderer()) {}
    public function handle(string $operation, Request $request): Response
    {
        $responses = new AccountsHttpResponseFactory(); $config = $this->runtime->config;
        if ($operation === 'reset' && $config->acceptanceVersion() === null
            && array_intersect(['accepted', 'acceptance_version'], array_keys($request->formParams())) !== []) {
            return $responses->plain(400, 'Bad request');
        }
        if ($operation === 'context') {
            // A read-only capability projection, never a serialized identity or session.
            $principal = $this->runtime->service->sessionReadonly($request->cookie($config->cookieName()))?->principal();
            return $responses->json(200, ['authenticated' => $principal !== null, 'permissions' => $principal === null ? [] : array_values($principal->permissions())]);
        }
        if ($operation === 'file') {
            $session = $this->runtime->service->sessionReadonly($request->cookie($config->cookieName()));
            if ($session === null || $session->principal() === null) return $responses->plain(401, 'Authentication required');
            return (new AccountsFileResponder())->respond($this->runtime->files, $session->principal(), (string)$request->query('id'), $request->method() === 'HEAD');
        }
        $locale = (string)$request->form('locale', $config->locales()[0] ?? 'es');
        if (!in_array($locale, $config->locales(), true)) return $responses->plain(400, 'Bad request');
        $cookies = $this->runtime->cookies();
        try {
            $preauth = $request->cookie($config->preAuthenticationCookieName()) ?? '';
            $csrf = (string)$request->form('csrf', '');
            $client = $request->clientIp() ?? 'unidentified-peer';
            switch ($operation) {
                case 'login':
                    $session = $this->runtime->service->login($preauth, $csrf, (string)$request->form('email', ''), (string)$request->form('password', ''), $client);
                    return $this->success($request, $config->publicPath($locale, 'home'))->withAddedHeader('Set-Cookie', $cookies->authenticated($session))->withAddedHeader('Set-Cookie', $cookies->expire($config->preAuthenticationCookieName()))->withAddedHeader('Set-Cookie', $cookies->expire($config->actionCookieName()));
                case 'recover':
                    $this->runtime->service->requestPasswordReset($preauth, $csrf, (string)$request->form('email', ''), $client, $locale);
                    return $this->success($request, $config->publicPath($locale, 'login') . '?status=requested');
                case 'change-password':
                case 'reset':
                    if ($operation === 'change-password') {
                        $this->runtime->service->changePassword(
                            $request->cookie($config->cookieName()) ?? '', $csrf, (string)$request->form('current_password', ''),
                            (string)$request->form('password', ''), (string)$request->form('password_confirmation', ''), $client
                        );
                    } else {
                        $this->runtime->service->completePasswordReset(
                            $preauth, $csrf, $request->cookie($config->actionCookieName()) ?? '',
                            (string)$request->form('password', ''), (string)$request->form('password_confirmation', ''),
                            $client, $request->form('accepted') === '1', $request->form('acceptance_version')
                        );
                    }
                    return $this->success($request, $config->publicPath($locale, 'login') . '?status=reset')->withAddedHeader('Set-Cookie', $cookies->expire($config->actionCookieName()))->withAddedHeader('Set-Cookie', $cookies->expire($config->cookieName()))->withAddedHeader('Set-Cookie', $cookies->expire($config->preAuthenticationCookieName()));
                case 'logout':
                    $this->runtime->service->logout($request->cookie($config->cookieName()) ?? '', $csrf);
                    return $this->success($request, $config->publicPath($locale, 'login') . '?status=logout')->withAddedHeader('Set-Cookie', $cookies->expire($config->cookieName()))->withAddedHeader('Set-Cookie', $cookies->expire($config->actionCookieName()))->withAddedHeader('Set-Cookie', $cookies->expire($config->preAuthenticationCookieName()));
            }
            return $responses->plain(404, 'Not found');
        } catch (Throwable $error) {
            [$status, $code] = match (true) {
                $error instanceof AcceptanceRequired => [422, 'acceptanceRequired'],
                $error instanceof InvalidCredentials => [401, 'invalid'],
                $error instanceof InvalidCsrf => [403, 'csrf'],
                $error instanceof InvalidActionToken => [410, 'invalidToken'],
                $error instanceof InvalidPassword => [422, 'invalidPassword'],
                $error instanceof RateLimitExceeded => [429, 'rate'],
                default => [503, 'unavailable'],
            };
            if ($operation === 'change-password') {
                // Never issue a preauth token for a signed-in request, or return submitted secrets.
                if ($code === 'invalid') $code = 'invalidCurrent';
                $message = AccountsText::text($locale, $code === 'invalidPassword' ? 'invalidNew' : $code);
                if ($this->policy->wantsJson($request)) {
                    $response = $responses->json($status, ['ok' => false, 'code' => $code, 'message' => $message, 'csrf_token' => null, 'retry_after' => $status === 429 ? 900 : null]);
                } else {
                    $session = $status < 500 && $status !== 403 ? $this->runtime->service->sessionReadonly($request->cookie($config->cookieName())) : null;
                    $page = new AccountsPageState($config, $locale, 'change-password', $session?->csrfToken() ?? '', '', $message, 'error', $session !== null, $session?->principal());
                    $response = $responses->html($status, $this->renderer->document($page));
                }
                return $status === 429 ? $response->withAddedHeader('Retry-After', '900') : $response;
            }
            $staleAcceptance = $code === 'acceptanceRequired' && $request->form('acceptance_version') !== $config->acceptanceVersion();
            $message = AccountsText::text($locale, $staleAcceptance && $this->policy->wantsJson($request) ? 'acceptanceChanged' : $code);
            $preauth = $this->runtime->service->preAuthenticationSession($request->cookie($config->preAuthenticationCookieName()));
            $setCookie = null;
            if ($preauth === null && $operation !== 'logout') {
                try { $preauth = $this->runtime->service->beginSession($request->clientIp() ?? 'unidentified-peer'); $setCookie = $cookies->preauth($preauth); } catch (Throwable) { /* The error remains generic if renewal is unavailable. */ }
            }
            $csrfToken = $preauth?->csrfToken() ?? '';
            if ($this->policy->wantsJson($request)) {
                $response = $responses->json($status, ['ok' => false, 'code' => $code, 'message' => $message, 'csrf_token' => $operation === 'logout' ? null : $csrfToken, 'retry_after' => $status === 429 ? 60 : null]);
            } else {
                $canSubmit = $preauth !== null && $code !== 'invalidToken';
                $version = null;
                if ($canSubmit && $operation === 'reset' && $config->acceptanceVersion() !== null) {
                    $action = $request->cookie($config->actionCookieName()) ?? '';
                    $canSubmit = $this->runtime->service->resetTokenIsValid($action);
                    if ($canSubmit) $version = $this->runtime->service->requiredAcceptanceVersion($action);
                }
                $page = new AccountsPageState($config, $locale, $operation === 'logout' ? 'login' : $operation, $csrfToken, (string)$request->form('email', ''), $message, 'error', $canSubmit, acceptanceVersion: $version);
                $response = $responses->html($status, $this->renderer->document($page));
            }
            if ($setCookie !== null) $response = $response->withAddedHeader('Set-Cookie', $setCookie);
            if ($status === 429) $response = $response->withAddedHeader('Retry-After', '60');
            if ($code === 'invalidToken') $response = $response->withAddedHeader('Set-Cookie', $cookies->expire($config->actionCookieName()));
            return $response;
        }
    }
    private function success(Request $request, string $path): Response
    {
        $responses = new AccountsHttpResponseFactory();
        return $this->policy->wantsJson($request) ? $responses->json(200, ['ok' => true, 'redirect_url' => $path]) : $responses->redirect($path);
    }
}
