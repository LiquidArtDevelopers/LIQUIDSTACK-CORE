<?php
declare(strict_types=1);
namespace App\Core\Forms\Runtime;

use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Forms\FormDefinitionException;
use App\Core\Forms\FormService;
use App\Core\Forms\FormsText;
use App\Core\Http\Request;
use App\Core\Http\Response;
use Closure;
use Throwable;

/** Transport adapter; renderer is injected, forms never own a project's view. */
final class FormsPublicHttpController
{
    public function __construct(private readonly FormsPublicBootstrap $bootstrap, private readonly ProjectRuntimeProfile $profile, private readonly Closure $render) {}

    public function submit(Request $request, array &$session): Response
    {
        try {
            $service = $this->bootstrap->service();
            $result = $service->submit($request, $session, $this->profile->origin());
            $result['payload']['state'] = $this->bootstrap->decorateState($result['payload']['state'] ?? []);
            if (str_contains(strtolower($request->header('accept', '') ?? ''), 'application/json')) {
                $payload = $service->publicResponse($result);
                if ($result['http'] === 409 && ($payload['state'] ?? []) !== []) {
                    $payload['state']['html'] = ($this->render)($payload['state']);
                }
                return $this->json($result['http'], $payload);
            }
            $service->storeFlash($session, $result);
            return new Response(303, '', $this->headers() + ['Location' => $result['redirect']]);
        } catch (Throwable) {
            $locale = $request->form('lang') === 'eu' ? 'eu' : 'es';
            return $this->json(503, ['ok' => false, 'status' => 'unavailable', 'code' => 'forms.unavailable',
                'message' => FormsText::get('unavailable', $locale), 'field_errors' => [], 'state' => []]);
        }
    }

    public function inline(Request $request, array &$session): Response
    {
        // File editing is a local developer operation. Production copy is
        // managed through the real Admin session/capabilities and its endpoint.
        $type = strtolower(trim(explode(';', $request->header('content-type', '') ?? '')[0]));
        if (!$this->profile->isDevelopmentLoopbackHttp() || !$request->isValid() || $request->method() !== 'POST'
            || $request->path() !== '/_liquidstack/forms/inline' || $request->queryParams() !== []
            || $request->header('origin') !== $this->profile->origin() || $request->header('sec-fetch-site') === 'cross-site'
            || $type !== 'application/json' || $request->bodySize() > 20000 || $request->uploadedFiles() !== []) {
            return $this->json(403, ['ok' => false, 'message' => 'Edición no disponible.']);
        }
        try {
            $data = json_decode($request->body(), true, 8, JSON_THROW_ON_ERROR);
            $allowed = ['key', 'locale', 'nonce', 'csrf', 'path', 'value', 'expected_hash', 'expected_revision'];
            if (!is_array($data) || array_diff(array_keys($data), $allowed) !== []) throw new FormDefinitionException();
            foreach (['key', 'locale', 'nonce', 'csrf', 'path', 'value', 'expected_hash'] as $key) if (!is_string($data[$key] ?? null)) throw new FormDefinitionException();
            if ($this->bootstrap->provider()->owner($data['key']) !== 'code') return $this->json(403, ['ok' => false, 'message' => 'Edita este formulario desde Administración.']);
            $result = $this->bootstrap->service()->editCopy($session, $data['key'], $data['locale'], $data['nonce'], $data['csrf'], $data['path'], $data['value'], $data['expected_hash']);
            $result['state'] = $this->bootstrap->decorateState($result['state']);
            return $this->json(200, $result);
        } catch (\JsonException) {
            return $this->json(422, ['ok' => false, 'message' => 'Solicitud de edición no válida.']);
        } catch (FormDefinitionException $error) {
            if ($error->issueCode() === 'forms.rates_conflict') {
                return $this->json(409, [
                    'ok' => false,
                    'message' => ($data['locale'] ?? 'es') === 'eu'
                        ? 'Zenbatekoa Tarifak atalean kudeatzen da. Testua editatzean, mantendu argitaratutako prezioa.'
                        : 'El importe se gestiona desde Tarifas. Conserva el precio publicado al editar el texto.',
                ]);
            }
            $conflict = str_contains($error->issueCode(), 'conflict') || str_contains($error->issueCode(), 'expired');
            return $this->json($conflict ? 409 : 422, ['ok' => false, 'message' => $conflict
                ? 'La versión o la sesión ha cambiado. Recarga y revisa antes de guardar.' : 'Revisa el texto y conserva sus marcadores de año.']);
        } catch (Throwable) {
            return $this->json(503, ['ok' => false, 'message' => 'No se ha podido guardar. Inténtalo más tarde.']);
        }
    }

    private function headers(): array { return ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'strict-origin-when-cross-origin']; }
    private function json(int $status, array $data): Response
    {
        $headers = $this->headers() + ['Content-Type' => 'application/json; charset=utf-8'];
        if ($status === 429) $headers['Retry-After'] = '600';
        return new Response($status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR), $headers);
    }
}
