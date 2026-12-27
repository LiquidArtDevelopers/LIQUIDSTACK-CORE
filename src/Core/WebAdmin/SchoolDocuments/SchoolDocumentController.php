<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Http\WebAdminHttpResponseFactory;
use App\Core\WebAdmin\Http\WebAdminHttpRuntime;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContextFactory;
use App\Core\WebAdmin\Security\ConstantTime;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class SchoolDocumentController
{
    public function __construct(
        private readonly WebAdminHttpRuntime $runtime,
        private readonly SchoolDocumentStore $store,
        private readonly WebAdminHttpResponseFactory $responses,
        private readonly ?FamilyDocumentStore $families = null
    ) {
    }

    public function handle(string $action, Request $request, #[\SensitiveParameter] string $sid): Response
    {
        $base = $this->runtime->config()->basePath();
        $path = $base . '/school-documents';
        $auth = $this->runtime->authorization();
        $identity = $this->runtime->authentication();
        if (!$auth->mayAccessWebAdmin($sid)) {
            return $this->responses->redirect($base . '/login');
        }
        $canPublish = $auth->hasCapability($sid, 'webadmin.calendar.manage')
            && $auth->hasCapability($sid, 'webadmin.calendar.publish')
            && $auth->hasCapability($sid, 'webadmin.media.view')
            && $auth->hasCapability($sid, 'webadmin.media.upload');
        if (!$auth->hasCapability($sid, 'webadmin.calendar.view') || ($action !== 'index' && !$canPublish)) {
            return $this->responses->plain(403, 'No tienes permiso para esta acción.');
        }
        if ($request->method() === 'HEAD') {
            return $this->responses->html(200, '');
        }
        $user = $identity->resolveAuthenticatedSession($sid);
        $csrf = $identity->authenticatedCsrfToken($sid)?->csrfToken();
        if (!$user || !$csrf) {
            return $this->responses->redirect($base . '/login');
        }
        if ($action !== 'index' && !ConstantTime::equals($csrf, (string) $request->form('csrf'))) {
            return $this->responses->plain(403, 'La sesión del formulario ha caducado. Recarga la página.');
        }
        $family = str_starts_with($action, 'family-');
        if ($family && (!$this->families || !in_array($request->form('level'), $this->families->levels, true))) {
            return $this->responses->plain(403, 'Este nivel no está habilitado en el área privada.');
        }
        if (!$family && $action !== 'index' && !isset($this->store->kinds[(string) $request->form('kind')])) {
            return $this->responses->plain(403, 'Este tipo de documento no está habilitado en el centro.');
        }

        $today = new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid'));
        $current = (int) $today->format('Y') - ((int) $today->format('n') < 9 ? 1 : 0);
        $year = $action === 'index' ? (int) ($request->query('year') ?? $current) : (int) $request->form('year');
        $status = 200;
        $message = match ($request->query('done')) {
            'saved' => 'Documento publicado. Puedes abrir el PDF para comprobarlo.',
            'removed' => 'Se ha retirado el documento del panel. Si hay una edición original en la web, vuelve a estar disponible.',
            'family-saved' => 'PDF disponible únicamente en el área privada de familias.',
            'family-removed' => 'PDF retirado del área privada de familias.',
            default => '',
        };
        if ($action !== 'index') {
            try {
                $upload = str_ends_with($action, 'save') ? $request->uploadedFile('pdf') : null;
                $saved = $family
                    ? $this->families->publish($request->formParams(), $user->userId(), $upload)
                    : $this->store->publish($year, (string) $request->form('kind'), (string) $request->form('version'), $user->userId(), $upload);
                if ($saved) {
                    $result = ($family ? 'family-' : '') . ($upload ? 'saved' : 'removed');
                    return $this->responses->redirect($path . '?year=' . $year . '&done=' . $result);
                }
                $status = 409;
                $message = 'El documento ha cambiado desde que abriste la página. Revisa la versión actual antes de volver a publicar.';
            } catch (InvalidArgumentException $error) {
                $status = 422;
                $message = $error->getMessage();
            }
        }

        $shell = (new WebAdminShellContextFactory($base, $auth, $this->runtime->navigation()))->create(
            $sid, $csrf, $path, assets: new WebAdminPageAssets(['/assets/modules/webadmin/webadmin-school-documents.css'])
        );
        $html = (new SchoolDocumentView())->render(
            $shell, $this->store, $csrf, $year, $current, $canPublish, $message, $status >= 400, $this->families
        );
        return $this->responses->html($status, $html, ['Referrer-Policy' => 'same-origin']);
    }
}
