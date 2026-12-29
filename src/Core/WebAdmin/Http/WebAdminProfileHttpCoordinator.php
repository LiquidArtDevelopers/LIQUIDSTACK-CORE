<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\CredentialAction\PasswordChangeResult;
use App\Core\WebAdmin\Security\ConstantTime;

/** SSR boundary for the authenticated actor's live public profile. */
final class WebAdminProfileHttpCoordinator
{
    public function __construct(
        private readonly WebAdminHttpRuntime $runtime,
        private readonly WebAdminHttpRequestPolicy $requestPolicy,
        private readonly WebAdminHtmlRenderer $renderer,
        private readonly WebAdminHttpResponseFactory $responses,
        private readonly WebAdminShellContextFactory $shells
    ) {
    }

    public function profile(Request $request): Response
    {
        if (!$this->runtime->profilesReady()) {
            return $this->responses->plain(404, 'Not found');
        }
        if (!$this->requestPolicy->acceptsProfileNavigation($request)) {
            return $this->responses->plain(400, 'Bad request');
        }
        return $this->profileDocument($request);
    }

    private function profileDocument(Request $request, ?string $passwordError = null, int $status = 200): Response
    {
        $token = $request->cookie($this->runtime->config()->cookieName());
        if ($token === null) {
            return $this->responses->redirect($this->responses->loginPath());
        }
        $session = $this->runtime->authentication()->resolveAuthenticatedSession($token);
        $csrf = $this->runtime->authentication()->authenticatedCsrfToken($token);
        if ($session === null || $csrf === null
            || !$this->runtime->authorization()->hasCapability($token, 'webadmin.profile.manage_self')) {
            return $this->responses->withExpiredCookie(
                $this->responses->redirect($this->responses->loginPath())
            );
        }
        $profile = $this->runtime->profiles()->livePublicProfile($session->userPublicId());
        if ($profile === null) {
            return $this->responses->plain(403, 'Forbidden');
        }
        if ($request->method() === 'HEAD') {
            return $this->responses->html(200, '');
        }
        return $this->responses->html($status, $this->renderer->profile(
            $this->responses->rootPath(),
            $csrf->csrfToken(),
            $profile,
            $request->query('updated') === '1',
            $this->shells->create($token, $csrf->csrfToken(), '/profile'),
            account: $session->emailCanonical(),
            passwordError: $passwordError
        ));
    }

    public function changeOwnPassword(Request $request): Response
    {
        if (!$this->runtime->profilesReady()) {
            return $this->responses->plain(404, 'Not found');
        }
        if (!$this->requestPolicy->acceptsPasswordChange($request)) {
            return $this->responses->plain(400, 'Bad request');
        }
        $token = $request->cookie($this->runtime->config()->cookieName());
        if ($token === null) {
            return $this->responses->redirect($this->responses->loginPath());
        }
        $csrf = $this->runtime->authentication()->authenticatedCsrfToken($token);
        if ($csrf === null) {
            return $this->responses->withExpiredCookie(
                $this->responses->redirect($this->responses->loginPath())
            );
        }
        if (!ConstantTime::equals($csrf->csrfToken(), (string) $request->form('csrf'))) {
            return $this->responses->plain(403, 'Forbidden');
        }
        $password = (string) $request->form('new_password');
        if (!ConstantTime::equals($password, (string) $request->form('password_confirmation'))) {
            return $this->profileDocument($request, 'passwordMismatch', 422);
        }
        $result = $this->runtime->credentialActions()->changeOwnPassword(
            $token,
            $csrf->csrfToken(),
            (string) $request->form('current_password'),
            $password,
            $request->clientIp() ?? '',
            $request->header('user-agent')
        );
        return match ($result) {
            PasswordChangeResult::CHANGED => $this->responses->withExpiredCookie(
                $this->responses->withExpiredActionCookie(
                    $this->responses->withExpiredPreAuthenticationCookie(
                        $this->responses->redirect($this->responses->loginPath() . '/password-reset')
                    )
                )
            ),
            PasswordChangeResult::DENIED => $this->responses->plain(403, 'Forbidden'),
            PasswordChangeResult::CURRENT_INVALID => $this->profileDocument($request, 'wrongPassword', 422),
            PasswordChangeResult::INVALID_NEW => $this->profileDocument($request, 'invalidNewPassword', 422),
            PasswordChangeResult::UNCHANGED => $this->profileDocument($request, 'samePassword', 422),
            PasswordChangeResult::RATE_LIMITED => $this->profileDocument($request, 'passwordRateLimited', 429),
        };
    }

    public function saveProfile(Request $request): Response
    {
        if (!$this->runtime->profilesReady()) {
            return $this->responses->plain(404, 'Not found');
        }
        if (!$this->requestPolicy->acceptsFormPost(
            $request,
            ['csrf', 'display_name', 'lock_version', 'time_zone']
        )) {
            return $this->responses->plain(400, 'Bad request');
        }
        $token = $request->cookie($this->runtime->config()->cookieName());
        if ($token === null) {
            return $this->responses->redirect($this->responses->loginPath());
        }
        $lock = filter_var(
            $request->form('lock_version'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        );
        if (!is_int($lock)) {
            return $this->responses->plain(400, 'Bad request');
        }
        try {
            $saved = $this->runtime->profiles()->updateCurrent(
                $token,
                (string) $request->form('csrf'),
                (string) $request->form('display_name'),
                (string) $request->form('time_zone'),
                $lock
            );
        } catch (\InvalidArgumentException) {
            return $this->responses->plain(400, 'Bad request');
        }
        if (!$saved) {
            return $this->responses->plain(409, 'Conflict');
        }
        return $this->responses->redirect(
            $this->responses->rootPath() . '/profile?updated=1'
        );
    }
}
