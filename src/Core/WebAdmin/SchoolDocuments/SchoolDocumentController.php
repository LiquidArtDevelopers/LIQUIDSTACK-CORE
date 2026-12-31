<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\Accounts\Http\Admin\AccountsAdminAccess;
use App\Core\WebAdmin\Http\WebAdminUi as Ui;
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
        private readonly ?FamilyDocumentStore $families = null,
        private readonly ?FamilyDocumentStore $library = null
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
            return $this->responses->plain(403, Ui::text('No tienes permiso para esta acción.', 'Ez duzu ekintza hau egiteko baimenik.'));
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
            return $this->responses->plain(403, Ui::text('La sesión del formulario ha caducado. Recarga la página.', 'Formularioaren saioa iraungi da. Kargatu orria berriro.'));
        }
        $family = str_starts_with($action, 'family-');
        $library = str_starts_with($action, 'library-');
        $canTarget = $this->families?->audience && $auth->hasCapability($sid, AccountsAdminAccess::MANAGE);
        if ($family && (!$this->families || (!$this->families->accepts((string) $request->form('level'), (string) $request->form('type'))
                && !($request->form('level') === 'general' && $action === 'family-save' && $this->families->audience))
            || ($this->families->audience && !$canTarget))) {
            return $this->responses->plain(403, Ui::text('Este acceso no está habilitado.', 'Sarbide hau ez dago gaituta.'));
        }
        if (($library && !$this->library)
            || (!$family && !$library && $action !== 'index' && !isset($this->store->kinds[(string) $request->form('kind')]))) {
            return $this->responses->plain(403, Ui::text('Este tipo de documento no está habilitado.', 'Dokumentu mota hau ez dago gaituta.'));
        }

        if ($action !== 'index') {
            $fields = $request->formParams();
            // The generic panel edits existing public slots through library routes. It cannot create new school slots.
            if ($this->store->generic) {
                if ((!$library && !$family) || ($family && $fields['type'] !== 'document')) {
                    return $this->responses->plain(403, Ui::text('Usa la biblioteca de documentos.', 'Erabili dokumentuen liburutegia.'));
                }
            } elseif (isset($fields['document_categories_present']) || isset($fields['document_categories'])
                || ($library && str_contains($fields['id'], '-'))) {
                return $this->responses->plain(400, Ui::text('Selección no disponible.', 'Ezin da hautaketa hori egin.'));
            }
        }
        $today = new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid'));
        $civilYear = (int) $today->format('Y');
        $current = $civilYear - ((int) $today->format('n') < 9 ? 1 : 0);
        $year = $action === 'index' ? (int) ($request->query('year') ?? $current) : (int) $request->form('year');
        $status = 200;
        $done = $request->query('done');
        $view = $request->query('view');
        $split = !$this->store->generic && ($this->library || $this->families?->audience);
        if ($action !== 'index') {
            // Derive the panel from the operation. Neither the query nor the PDF selects the collection.
            $school = $family ? $this->families->audience && $request->form('type') === 'timetable' : !$library && $split;
            $view = $school ? 'school' : ($family ? 'private' : 'public');
        } elseif (is_string($done) && $view !== 'school') {
            $view = $split && in_array($done, ['saved', 'removed'], true) ? 'school'
                : (str_starts_with($done, 'family-') || $done === 'access' ? 'private' : 'public');
        }
        $page = (int) ($request->query('page') ?? 1);
        $message = match ($done) {
            'access' => Ui::text('Acceso actualizado.', 'Sarbidea eguneratu da.'),
            'saved' => Ui::text('PDF publicado en la web.', 'PDFa webgunean argitaratu da.'),
            'removed' => Ui::text('Se ha retirado el PDF. Si existe un original, vuelve a estar disponible.', 'PDFa kendu da. Jatorrizkoa badago, berriro dago eskuragarri.'),
            'library-saved' => Ui::text('PDF publicado en la web.', 'PDFa webgunean argitaratu da.'),
            'library-removed' => Ui::text('PDF retirado de la web pública.', 'PDFa webgune publikotik kendu da.'),
            'library-edited', 'family-edited' => Ui::text('Documento actualizado.', 'Dokumentua eguneratu da.'),
            'family-saved' => Ui::text('PDF compartido en el área privada.', 'PDFa gune pribatuan partekatu da.'),
            'family-removed' => Ui::text('PDF retirado del área privada.', 'PDFa gune pribatutik kendu da.'),
            default => '',
        };
        if ($action !== 'index') {
            try {
                $upload = str_ends_with($action, 'save') ? $request->uploadedFile('pdf') : null;
                if (str_ends_with($action, 'save') && !$upload) {
                    throw new InvalidArgumentException(Ui::text('Elige un archivo PDF.', 'Aukeratu PDF fitxategi bat.'));
                }
                // Routes determine visibility. The form cannot switch a private record to a public store.
                $collection = $family ? $this->families : ($library ? $this->library : null);
                $edit = str_ends_with($action, '-edit');
                if ($collection && ($library || $collection->audience) && $fields['id'] === 'new' && $fields['type'] === 'document') {
                    // New library records use the management year. Old references retain their exact year and level.
                    $year = $civilYear;
                    $fields['year'] = (string) $year;
                    $fields['level'] = 'general';
                }
                $saved = $collection
                    ? $collection->publish($fields, $user->userId(), $upload, $action === 'family-access', $edit)
                    : $this->store->publish($year, (string) $request->form('kind'), (string) $request->form('version'), $user->userId(), $upload);
                if ($saved) {
                    $prefix = $family ? 'family-' : ($library ? 'library-' : '');
                    $result = $action === 'family-access' ? 'access' : $prefix . ($edit ? 'edited' : ($upload ? 'saved' : 'removed'));
                    return $this->responses->redirect($path . '?year=' . $year . '&done=' . $result . ($view === 'school' ? '&view=school' : ''));
                }
                $status = 409;
                $message = Ui::text('El documento ha cambiado. Revisa la versión actual antes de continuar.', 'Dokumentua aldatu da. Jarraitu aurretik, berrikusi uneko bertsioa.');
            } catch (InvalidArgumentException $error) {
                $status = 422;
                $message = $error->getMessage();
            }
        }

        $labels = $canTarget && $view !== 'public' ? $this->families->audience->labels() : [];
        $shell = (new WebAdminShellContextFactory($base, $auth, $this->runtime->navigation()))->create(
            $sid, $csrf, $path, assets: new WebAdminPageAssets(['/assets/modules/webadmin/webadmin-school-documents.css'], ['/assets/modules/webadmin/webadmin-school-documents.js'], revision: 6)
        );
        $html = (new SchoolDocumentView())->render(
            $shell, $this->store, $csrf, $year, $current, $canPublish, $message, $status >= 400, $this->families,
            $view, $page, $canTarget, $labels, $status === 422 ? ['_action' => $action] + $request->formParams() : [], $this->library, $civilYear,
            ($canTarget && $canPublish && $view !== 'public') ? $this->families->audience->people() : [],
            ['search' => trim((string)$request->query('search')), 'placement' => (string)$request->query('placement')]
        );
        return $this->responses->html($status, $html, ['Referrer-Policy' => 'same-origin']);
    }
}
