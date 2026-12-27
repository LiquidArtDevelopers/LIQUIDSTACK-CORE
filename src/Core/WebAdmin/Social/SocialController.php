<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Social;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Http\WebAdminHttpResponseFactory;
use App\Core\WebAdmin\Http\WebAdminHttpRuntime;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContextFactory;
use App\Core\WebAdmin\Security\ConstantTime;
use InvalidArgumentException;
use RuntimeException;

final class SocialController
{
    /** Non-delegable capability shared by the two protected administrator roles. */
    public const CAPABILITY = 'webadmin.users.capabilities.manage';

    public function __construct(
        private readonly WebAdminHttpRuntime $runtime,
        private readonly SocialStore $store,
        private readonly WebAdminHttpResponseFactory $responses,
        private readonly SocialView $view = new SocialView()
    ) {
    }

    public function handle(string $action, Request $request, #[\SensitiveParameter] string $sid): Response
    {
        $auth = $this->runtime->authorization();
        $identity = $this->runtime->authentication();
        $base = $this->runtime->config()->basePath();
        $path = $base . '/social';
        $user = $identity->resolveAuthenticatedSession($sid);
        if (!$user || !$auth->mayAccessWebAdmin($sid)) {
            return $this->responses->redirect($base . '/login');
        }
        if (!$auth->hasCapability($sid, self::CAPABILITY)) {
            return $this->responses->plain(403, 'No tienes permiso para administrar redes sociales.');
        }
        if ($request->method() === 'HEAD') {
            return $this->responses->html(200, '');
        }
        $csrf = $identity->authenticatedCsrfToken($sid)?->csrfToken();
        // Confirm only displays the challenge. Every mutation requires the live admin CSRF.
        if (!$csrf || (!in_array($action, ['index', 'confirm'], true)
            && !ConstantTime::equals($csrf, (string) $request->form('csrf')))) {
            return $this->responses->plain(403, 'Vuelve a abrir Redes sociales e inténtalo de nuevo.');
        }
        $shell = (new WebAdminShellContextFactory($base, $auth, $this->runtime->navigation()))->create(
            $sid, $csrf, '/social', assets: new WebAdminPageAssets(
                ['/assets/modules/webadmin/webadmin-social.css'],
                ['/assets/modules/webadmin/webadmin-social.js']
            )
        );
        $show = fn(int $status, string $message, array $draft = []): Response => $this->responses->html(
            $status,
            $this->view->page($path, $shell, $csrf, $this->store->read(), $message, $draft),
            ['Referrer-Policy' => 'same-origin']
        );
        if ($action === 'index') {
            return $show(200, (string) $request->query('done'));
        }
        $draft = [];
        $actor = $user->userId();
        try {
            if ($action === 'save') {
                $draft = [
                    'mode' => $request->form('mode'),
                    'profile' => (bool) $request->form('profile'),
                    'posts' => array_map(static fn(int $n): string => (string) $request->form('post' . $n), [1, 2, 3]),
                    'version' => $request->form('version'),
                ];
                $this->store->save(array_diff_key($draft, ['version' => true]), $draft['version'], $actor);
                return $this->responses->redirect($path . '?done=saved');
            }
            if ($action === 'disconnect') {
                $this->store->disconnect($actor);
                return $this->responses->redirect($path . '?done=disconnected');
            }
            if ($action === 'sync') {
                $this->store->sync();
                return $this->responses->redirect($path . '?done=synced');
            }
            $challenge = new SocialChallenge($this->store->sessionDirectory(), $user->sessionPublicId());
            if ($action === 'connect') {
                $session = [];
                $url = $this->store->begin($session, $actor);
                if (!str_starts_with($url, 'https://www.instagram.com/oauth/authorize?')) {
                    throw new RuntimeException('social.redirect');
                }
                $challenge->remember($session);
                // Keep form-action self. An explicit navigation starts the external OAuth flow.
                return $this->responses->html(200, $this->view->start($path, $shell, $url));
            }
            $state = (string) $request->form('state');
            $code = (string) $request->form('code');
            $session = $challenge->verify($state, $action === 'callback');
            if ($action === 'confirm') {
                return $this->responses->html(200, $this->view->confirm(
                    $path, $shell, $csrf, $state, $code, $this->store->read()['username']
                ), ['Referrer-Policy' => 'origin']);
            }
            if ($code === '' || $request->form('cancel') === '1') {
                return $this->responses->redirect($path . '?done=cancelled');
            }
            $this->store->connect($session, $state, $code, $actor);
            return $this->responses->redirect($path . '?done=connected');
        } catch (InvalidArgumentException $exception) {
            return $show(422, $exception->getMessage(), $draft);
        } catch (RuntimeException $exception) {
            return match ($exception->getMessage()) {
                'social.conflict' => $show(409, 'social.conflict', $draft),
                'social.challenge' => $show(403, 'social.challenge'),
                'social.wait' => $show(429, 'social.rate'),
                default => $show(503, $action === 'save' ? 'social.storage' : 'social.unavailable', $draft),
            };
        }
    }
}
