<?php

declare(strict_types=1);

namespace App\Core\Modules\WebAdmin;

use App\Core\Accounts\AccountsCategories;
use App\Core\WebAdmin\Http\WebAdminUi as Ui;
use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\PrivateRouteTransportPolicy;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleProjectProviderInterface;
use App\Core\Modules\ModuleRouteProviderInterface;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\ModuleWebAdminNavigationProviderInterface;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Http\WebAdminHttpResponseFactory;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactory;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use App\Core\WebAdmin\SchoolDocuments\DocumentMetadata;
use App\Core\WebAdmin\SchoolDocuments\FamilyDocumentStore;
use App\Core\WebAdmin\SchoolDocuments\PublishedSchoolDocuments;
use App\Core\WebAdmin\SchoolDocuments\SchoolDocumentController;
use App\Core\WebAdmin\SchoolDocuments\SchoolDocumentStore;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use Throwable;

final class WebAdminSchoolDocumentsProvider implements ModuleProjectProviderInterface, ModuleRouteProviderInterface, ModuleWebAdminNavigationProviderInterface
{
    public function __construct(
        private readonly WebAdminHttpRuntimeFactoryInterface $factory = new WebAdminHttpRuntimeFactory(),
        private readonly PrivateRouteTransportPolicy $transport = new PrivateRouteTransportPolicy()
    ) {
    }

    public static function moduleId(): string
    {
        return 'webadmin';
    }

    public static function availableIn(string $projectRoot): bool
    {
        return PublishedSchoolDocuments::enabled($projectRoot);
    }

    public function webAdminNavigationItem(): WebAdminNavigationItem
    {
        return new WebAdminNavigationItem('webadmin', 'Documentos', '/school-documents', 'webadmin.calendar.view');
    }

    public function registerRoutes(ModuleRouteCollection $routes, ModuleRuntimeContext $context): void
    {
        if (!$context->environmentIsUsable() || !self::availableIn($context->projectRoot())) {
            return;
        }
        try {
            $config = (new WebAdminConfigLoader())->load($context->projectRoot(), $context->environment());
            $base = (new WebAdminRoutePolicy())->resolve($context->projectRoot(), $config->basePath(), $context->languages())->registeredPath();
            if ($base === null) {
                return;
            }
            if ($base !== $config->basePath()) {
                $config = $config->withBasePath($base);
            }
            $responses = new WebAdminHttpResponseFactory($config);
            $prefix = $base . '/school-documents';
            $routes->claimChildPrefix('webadmin', 'webadmin', $base, $prefix,
                static fn(Request $request): Response => $responses->plain(404, 'Not found'),
                static fn(Request $request, array $allowed = []): Response => $responses->plain(405, 'Method not allowed')->withAddedHeader('Allow', implode(', ', $allowed))
            );
            $operations = ['index' => '', 'save' => '/save', 'remove' => '/remove'];
            if ($private = FamilyDocumentStore::forProject($context->projectRoot(), $context->environment())) {
                if ($private->audience) $operations['family-access'] = '/family-access';
                $operations += ['family-save' => '/family-save', 'family-remove' => '/family-remove', 'family-edit' => '/family-edit'];
            }
            if (FamilyDocumentStore::forPublicProject($context->projectRoot(), $context->environment())) {
                $operations += ['library-save' => '/library-save', 'library-remove' => '/library-remove', 'library-edit' => '/library-edit'];
            }
            foreach ($operations as $action => $suffix) {
                $routes->add('webadmin', $suffix === '' ? 'GET' : 'POST', $prefix . $suffix,
                    fn(Request $request): Response => $this->handle($action, $request, $context, $config));
            }
        } catch (Throwable) {
            // A disabled or colliding route must not take over a project namespace.
        }
    }

    private function handle(string $action, Request $request, ModuleRuntimeContext $context, WebAdminConfig $config): Response
    {
        $responses = new WebAdminHttpResponseFactory($config);
        $bad = $responses->plain(400, Ui::text('Comprueba el tamaño del PDF y los campos del formulario.', 'Egiaztatu PDFaren tamaina eta formularioko eremuak.'));
        if (!$this->transport->accepts($request, $context->environment()) || !$this->accepts($action, $request)) {
            return $bad;
        }
        if ($action !== 'index') {
            try {
                if ($request->header('Origin') !== ProjectRuntimeProfile::fromEnvironment($context->environment())->origin()
                    || strtolower((string) $request->header('Sec-Fetch-Site')) === 'cross-site') {
                    return $bad;
                }
            } catch (Throwable) {
                return $bad;
            }
        }
        $sid = $request->cookie($config->cookieName());
        if (!is_string($sid) || !(new SecureTokenGenerator())->hasValidFormat($sid)) {
            return $responses->redirect($config->basePath() . '/login');
        }
        try {
            $runtime = $this->factory->create($context, $config);
            $store = new SchoolDocumentStore($context->projectRoot(), $context->environment());
            $family = FamilyDocumentStore::forProject($context->projectRoot(), $context->environment());
            $library = FamilyDocumentStore::forPublicProject($context->projectRoot(), $context->environment());
            return (new SchoolDocumentController($runtime, $store, $responses, $family, $library))->handle($action, $request, $sid);
        } catch (Throwable) {
            return $responses->plain(503, Ui::text('No se ha podido abrir Documentos. Revisa el almacenamiento privado y los permisos.', 'Ezin izan dira dokumentuak ireki. Egiaztatu biltegiratze pribatua eta baimenak.'));
        }
    }

    private function accepts(string $action, Request $request): bool
    {
        if (!$request->isValid()) {
            return false;
        }
        if ($action === 'index') {
            $query = $request->queryParams();
            return !$request->formParams() && !$request->isMultipartFormData() && !$request->uploadedFiles()
                && !array_diff(array_keys($query), ['year', 'done', 'page', 'view', 'search', 'placement'])
                && (!isset($query['search']) || (is_string($query['search']) && strlen($query['search']) <= 300))
                && (!isset($query['placement']) || in_array($query['placement'], ['', 'fixed', 'dated', 'personal'], true))
                && (!isset($query['page']) || (is_string($query['page']) && preg_match('/\A[1-9]\d{0,4}\z/', $query['page'])))
                && (!isset($query['view']) || in_array($query['view'], ['private', 'public', 'school'], true))
                && (!isset($query['year']) || (is_string($query['year']) && preg_match('/\A20\d\d\z/', $query['year'])))
                && (!isset($query['done']) || in_array($query['done'], ['saved', 'removed', 'family-saved', 'family-removed', 'family-edited', 'access',
                    'library-saved', 'library-removed', 'library-edited'], true));
        }
        $fields = $request->formParams();
        $family = str_starts_with($action, 'family-');
        $library = str_starts_with($action, 'library-');
        $collection = $family || $library;
        $save = str_ends_with($action, 'save');
        $edit = str_ends_with($action, '-edit');
        $keys = $collection ? ['csrf', 'year', 'level', 'type', 'id', 'version'] : ['csrf', 'year', 'kind', 'version'];
        if ($collection && ($save || $edit)) {
            $keys[] = 'title_eu';
            $keys[] = 'title_es';
            // Existing private forms without a classification retain the original date.
            if ($library || $edit || isset($fields['placement'])) $keys[] = 'placement';
            if (isset($fields['date'], $fields['placement'])) $keys[] = 'date';
            if (array_key_exists('document_categories_present', $fields)) {
                if ($fields['document_categories_present'] !== '1') return false;
                $keys[] = 'document_categories_present';
            }
            if (array_key_exists('document_categories', $fields)) {
                if (!DocumentMetadata::validSlugs($fields['document_categories'])) return false;
                unset($fields['document_categories']);
            }
        }
        if ($family && ($save || $action === 'family-access')) {
            foreach (['match', 'revoke', 'reviewed'] as $name) if (isset($fields[$name])) $keys[] = $name;
            if (isset($fields['match']) && !in_array($fields['match'], ['any','all'], true)) return false;
            if (isset($fields['revoke']) && (!is_string($fields['revoke']) || $action !== 'family-access'
                || !preg_match('/\A[a-f0-9-]{36}\z/', $fields['revoke']))) return false;
            if (isset($fields['reviewed']) && (!is_string($fields['reviewed']) || strlen($fields['reviewed']) > 750000)) return false;
            if (isset($fields['individual'])) {
                $values = $fields['individual'];
                if (!is_array($values) || !array_is_list($values) || count($values) > 400) return false;
                foreach ($values as $id) if (!is_string($id) || !preg_match('/\A[a-f0-9-]{36}\z/', $id)) return false;
                unset($fields['individual']);
            }
            if (isset($fields['scope'])) $keys[] = 'scope';
            if (array_key_exists('categories', $fields)) {
                $values = $fields['categories'];
                if (!is_array($values) || !array_is_list($values) || count($values) > AccountsCategories::LIMIT
                    || count(array_filter($values, AccountsCategories::validKey(...))) !== count($values)) return false;
                unset($fields['categories']);
            }
        }
        if (!$save && !$edit) {
            $keys[] = 'confirm';
        }
        if ($request->queryParams() || count($fields) !== count($keys) || array_diff(array_keys($fields), $keys)
            || count(array_filter($fields, 'is_string')) !== count($fields)
            || strlen($fields['csrf']) > 128 || !preg_match('/\A20\d\d\z/', $fields['year'])
            || (!$collection && !isset(PublishedSchoolDocuments::TYPES[$fields['kind']]))
            || ($library && ($fields['type'] !== 'document' || $fields['level'] !== 'general'))
            || ($edit && ($fields['id'] === 'new' || $fields['type'] !== 'document'))
            || strlen($fields['date'] ?? '') > 10 || strlen($fields['placement'] ?? '') > 12
            || ($collection && ((!preg_match('/\A(?:new|[a-f0-9]{24})\z/', $fields['id'])
                    && !($library && preg_match('/\A(?:calendar|hh|lh)-20\d\d\z/', $fields['id'])))
                || !in_array($fields['type'], ['timetable', 'document'], true)
                || strlen($fields['level']) > 7 || strlen($fields['title_eu'] ?? '') > 480 || strlen($fields['title_es'] ?? '') > 480))
            || !preg_match('/\A(?:initial|[a-f0-9]{32})\z/', $fields['version'])) {
            return false;
        }
        return $save
            ? $request->isMultipartFormData() && array_keys($request->uploadedFiles()) === ['pdf']
            : !$request->uploadedFiles() && !$request->isMultipartFormData() && ($edit || $fields['confirm'] === '1')
                && strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0])) === 'application/x-www-form-urlencoded';
    }
}
