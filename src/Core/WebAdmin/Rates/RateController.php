<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Rates;

use App\Core\Forms\OwnedFormDefinitionProvider;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizedActor;
use App\Core\WebAdmin\Forms\FormsException;
use App\Core\WebAdmin\Forms\Http\FormsHttpResponseFactory;
use App\Core\WebAdmin\Forms\Http\FormsHttpRuntime;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContextFactory;
use App\Core\WebAdmin\Security\ConstantTime;
use JsonException;

final class RateController
{
    public function __construct(
        private readonly FormsHttpRuntime $runtime,
        private readonly string $root,
        private readonly FormsHttpResponseFactory $responses = new FormsHttpResponseFactory(),
        private readonly RateRenderer $renderer = new RateRenderer()
    ) {
    }

    public function handle(Request $request, #[\SensitiveParameter] string $session): Response
    {
        $post = $request->method() === 'POST';
        $auth = $this->runtime->authorization;
        $authn = $this->runtime->authentication;
        $base = $this->runtime->config->basePath();
        if (!$auth->mayAccessWebAdmin($session) || $authn->resolveAuthenticatedSession($session) === null) {
            return $post
                ? $this->failure(401, 'La sesión ha caducado. Inicia sesión en otra pestaña.')
                : $this->responses->redirect($base . '/login');
        }
        if (!$auth->hasCapability($session, 'webadmin.forms.view')) {
            return $this->failure(403, 'No tienes permiso para consultar tarifas.');
        }
        if ($request->method() === 'HEAD') {
            return $this->responses->html(200, '');
        }
        $csrf = $authn->authenticatedCsrfToken($session)?->csrfToken();
        $manage = $auth->hasCapability($session, 'webadmin.forms.manage') && $auth->hasCapability($session, 'webadmin.forms.publish');
        if (!$csrf || ($post && (!$manage || !ConstantTime::equals($csrf, (string) $request->form('csrf'))))) {
            return $this->failure(403, 'Comprueba el permiso de publicación y vuelve a abrir Tarifas.');
        }

        $catalog = new RateCatalog($this->root, new OwnedFormDefinitionProvider($this->runtime->files, $this->runtime->repository));
        try {
            if (!$post) {
                $path = $base . '/rates';
                $shell = (new WebAdminShellContextFactory($base, $auth, $this->runtime->navigation))->create(
                    $session, $csrf, '/rates', assets: new WebAdminPageAssets(
                        ['/assets/modules/webadmin/webadmin-rates.css'],
                        ['/assets/modules/webadmin/webadmin-rates.js']
                    )
                );
                $group = $request->query('group');
                $body = $group === null
                    ? $this->renderer->index($path, $shell, $catalog->index())
                    : $this->renderer->edit($path, $shell, $catalog->detail($group), $csrf, $manage);
                return $this->responses->html(200, $body);
            }

            $changes = json_decode((string) $request->form('changes'), true, 4, JSON_THROW_ON_ERROR);
            if (!is_array($changes)) {
                throw new FormsException('forms.validation');
            }
            $group = (string) $request->form('group');
            $published = $this->runtime->service->withAuthorizedPublication(
                static fn(WebAdminAuthorizedActor $actor): array => $catalog->publish(
                    $group, (string) $request->form('version'), $changes, $actor->userPublicId()
                ),
                $session, $csrf
            );
            return $this->responses->json(200, [
                'ok' => true, 'revision' => $published['revision'],
                'message' => 'Tarifas publicadas en todos los idiomas vinculados.',
            ]);
        } catch (JsonException) {
            return $this->failure(422, 'Revisa los importes antes de publicar.');
        } catch (FormsException $error) {
            return match ($error->errorCode()) {
                'forms.validation' => $this->failure(422, 'Revisa los importes o introduce un cambio distinto al valor actual.', $error->fieldErrors()),
                'forms.unauthorized' => $this->failure(403, 'Ya no tienes permiso para publicar.'),
                'forms.not_found' => $this->failure(404, 'No encontramos esta tarifa.'),
                'forms.conflict' => $this->failure(409, 'El origen o la versión ha cambiado. Conserva tus valores y abre de nuevo la tarifa para comparar.'),
                default => $this->failure(503, 'No se pudo confirmar la publicación. Comprueba la última versión antes de reintentar.'),
            };
        }
    }

    private function failure(int $status, string $message, array $fields = []): Response
    {
        return $this->responses->json($status, ['ok' => false, 'message' => $message, 'fields' => array_keys($fields)]);
    }
}
