<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Display;

use App\Core\Accounts\Http\Admin\AccountsAdminAccess;
use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\PrivateRouteTransportPolicy;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminHttpResponseFactory;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContextFactory;
use App\Core\WebAdmin\Http\WebAdminUi as Ui;
use App\Core\WebAdmin\SchoolDocuments\FamilyDocumentStore;
use App\Core\WebAdmin\SchoolDocuments\PublishedSchoolDocuments;
use App\Core\WebAdmin\Security\ConstantTime;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use InvalidArgumentException;
use Throwable;

final class DisplayController
{
    public function __construct(
        private readonly ModuleRuntimeContext $context,
        private readonly WebAdminConfig $config,
        private readonly WebAdminHttpRuntimeFactoryInterface $factory,
        private readonly PrivateRouteTransportPolicy $transport
    ) {
    }

    public function register(ModuleRouteCollection $routes): void
    {
        $root = $this->context->projectRoot();
        $manifest = ResourceSettings::manifest($root);
        $sections = [];
        if (!empty($manifest['calendar'])) $sections[] = 'calendar';
        if (!empty($manifest['documents']) && PublishedSchoolDocuments::enabled($root)) {
            $sections[] = 'documents';
            $sections[] = 'categories';
        }
        foreach ($sections as $section) {
            $path = $this->config->basePath() . '/display/' . $section;
            foreach (['GET', 'POST'] as $method) {
                $routes->add('webadmin', $method, $path, fn(Request $request): Response => $this->handle($section, $path, $request));
            }
        }
    }

    private function handle(string $section, string $path, Request $request): Response
    {
        $response = new WebAdminHttpResponseFactory($this->config);
        $root = $this->context->projectRoot();
        $env = $this->context->environment();
        $base = $this->config->basePath();
        $post = $request->method() === 'POST';
        $fields = $request->formParams();
        $calendar = $section === 'calendar';
        $invalid = $response->plain(400, Ui::text('Solicitud no válida.', 'Eskaera ez da baliozkoa.'));
        $denied = $response->plain(403, Ui::text('Acceso denegado.', 'Sarbidea ukatuta.'));
        try {
            if (!$request->isValid() || !$this->transport->accepts($request, $env)
                || $request->uploadedFiles() || $request->isMultipartFormData()
                || (!$post && $fields) || array_diff(array_keys($request->queryParams()), ['saved'])
                || ($post && ($request->header('Origin') !== ProjectRuntimeProfile::fromEnvironment($env)->origin()
                    || strtolower((string) $request->header('Sec-Fetch-Site')) === 'cross-site'
                    || strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0])) !== 'application/x-www-form-urlencoded'))) {
                return $invalid;
            }
            $sid = $request->cookie($this->config->cookieName());
            if (!is_string($sid) || !(new SecureTokenGenerator())->hasValidFormat($sid)) return $response->redirect($base . '/login');
            $runtime = $this->factory->create($this->context, $this->config);
            $auth = $runtime->authorization();
            if (!$auth->mayAccessWebAdmin($sid)) return $response->redirect($base . '/login');
            $edit = $auth->hasCapability($sid, 'webadmin.calendar.manage') && $auth->hasCapability($sid, 'webadmin.calendar.publish')
                && ($calendar || ($auth->hasCapability($sid, 'webadmin.media.view') && $auth->hasCapability($sid, 'webadmin.media.upload')));
            if (!$auth->hasCapability($sid, 'webadmin.calendar.view') || ($post && !$edit)) return $denied;
            if ($request->method() === 'HEAD') return $response->html(200, '');
            $csrf = $runtime->authentication()->authenticatedCsrfToken($sid)?->csrfToken();
            if (!$csrf) return $response->redirect($base . '/login');
            if ($post && (!is_string($fields['csrf'] ?? null) || !ConstantTime::equals($csrf, $fields['csrf']))) return $denied;
            $settings = new ResourceSettings($root, $env);
            $catalog = $calendar ? CalendarCategoryOptions::forProject($root, $env, Ui::language()) : $settings->categories();
            $rows = $settings->rows($section);
            $files = [];
            if ($section === 'documents') {
                $files['public'] = PublishedSchoolDocuments::library($root, $env);
                $private = FamilyDocumentStore::forProject($root, $env);
                if ($private && (!$private->audience || $auth->hasCapability($sid, AccountsAdminAccess::MANAGE))) {
                    $files['private'] = array_map(FamilyDocumentStore::presentation(...), $private->records());
                }
                $rows = array_filter($rows, static fn(array $row) => isset($files[$row['source']]));
            }
            $status = 200;
            $message = $request->query('saved') === '1' ? Ui::text('Cambios guardados.', 'Aldaketak gorde dira.') : '';
            $opened = '';
            if ($post) {
                $allowed = $section === 'categories' ? ['slug', 'label', 'create'] : ['key', 'visible', 'mode', 'placement', 'categories', 'file'];
                if (array_diff(array_keys($fields), [...$allowed, 'csrf', 'version'])
                    || !is_string($fields['version'] ?? null)) return $invalid;
                foreach ($fields as $field => $value) {
                    if ($field === 'categories' ? !is_array($value) : !is_string($value)) return $invalid;
                }
                try {
                    if ($section === 'categories') {
                        $slug = $fields['slug'] ?? '';
                        if (isset($fields['create']) === isset($catalog[$slug])) throw new InvalidArgumentException('display.category');
                        $settings->category($slug, $fields['label'] ?? '', $fields['version']);
                    } else {
                        $opened = $fields['key'] ?? '';
                        $row = $rows[$opened] ?? null;
                        if (!$row) return $denied;
                        if (!in_array($fields['visible'] ?? null, ['0', '1'], true)) return $invalid;
                        $fields['visible'] = $fields['visible'] === '1';
                        $choices = array_filter($files[$row['source']] ?? [], static fn(array $file): bool =>
                            ($fields['placement'] ?? '') === 'all' || $file['placement'] === ($fields['placement'] ?? ''));
                        $settings->save($section, $opened, $fields, $fields['version'], array_keys($catalog), array_column($choices, 'id'));
                    }
                    return $response->redirect($path . '?saved=1' . ($opened ? '#slot-' . $opened : ''));
                } catch (InvalidArgumentException $exception) {
                    $status = $exception->getMessage() === 'display.conflict' ? 409 : 422;
                    $message = $status === 409
                        ? Ui::text('La configuración ha cambiado. Recarga la página y revisa la selección.', 'Ezarpenak aldatu dira. Kargatu orria berriro eta berrikusi hautapena.')
                        : Ui::text('Revisa la categoría y los filtros. El documento debe corresponder a la ubicación elegida.', 'Berrikusi kategoria eta iragazkiak. Dokumentuak hautatutako kokalekukoa izan behar du.');
                }
            }
            $shell = (new WebAdminShellContextFactory($base, $auth, $runtime->navigation()))->create($sid, $csrf, $path,
                assets: new WebAdminPageAssets(['/assets/modules/webadmin/webadmin-school-documents.css'], [], revision: 5));
            $html = (new DisplayView())->render($shell, $section, $path, $csrf, $settings->version(), $catalog, $rows, $files,
                $edit, $message, $opened, $status);
            return $response->html($status, $html, ['Referrer-Policy' => 'same-origin']);
        } catch (Throwable) {
            return $response->plain(503, Ui::text('No se pudo leer la configuración de la web.', 'Ezin izan dira webgunearen ezarpenak irakurri.'));
        }
    }
}
