<?php

declare(strict_types=1);

namespace App\Core\Modules\Blog;

use App\Core\Blog\Http\BlogAdminHttpController;
use App\Core\Blog\Http\BlogAdminHttpRuntimeException;
use App\Core\Blog\Http\BlogAdminHttpRuntimeFactory;
use App\Core\Blog\Http\BlogAdminHttpRuntimeFactoryInterface;
use App\Core\Blog\Http\BlogAdminRequestPolicy;
use App\Core\Blog\Http\BlogAdminHttpRuntimeInterface;
use App\Core\Blog\Http\BlogEditorPreferencesHttpRuntimeInterface;
use App\Core\Blog\EditorPreferences\Http\BlogEditorPreferencesHttpController;
use App\Core\Blog\EditorPreferences\Http\BlogEditorPreferencesRequestPolicy;
use App\Core\Blog\Http\BlogAdminRuntimeIssueReporterInterface;
use App\Core\Blog\Http\PhpErrorLogBlogAdminRuntimeIssueReporter;
use App\Core\Blog\Http\BlogStructuredEditorHttpController;
use App\Core\Blog\Http\BlogStructuredEditorHttpResponseFactory;
use App\Core\Blog\Http\BlogStructuredEditorRequestPolicy;
use App\Core\Blog\Http\BlogStructuredEditorHttpRuntimeInterface;
use App\Core\Http\Request;
use App\Core\Http\PrivateRouteTransportPolicy;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRouteProviderInterface;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminRouteProvider;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfigException;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use RuntimeException;
use Throwable;

final class BlogRouteProvider implements ModuleRouteProviderInterface
{
    private readonly BlogAdminHttpRuntimeFactoryInterface $runtimeFactory;
    private readonly BlogAdminRequestPolicy $requestPolicy;
    private readonly BlogStructuredEditorRequestPolicy
        $structuredRequestPolicy;
    private readonly BlogEditorPreferencesRequestPolicy
        $editorPreferencesRequestPolicy;
    private readonly BlogAdminRuntimeIssueReporterInterface $issueReporter;
    private readonly WebAdminConfigLoader $webAdminConfigLoader;
    private readonly WebAdminRoutePolicy $webAdminRoutePolicy;
    private readonly PrivateRouteTransportPolicy $transportPolicy;
    private ?ModuleRuntimeContext $runtimeContext = null;
    private ?WebAdminConfig $webAdminConfig = null;
    private ?BlogAdminHttpController $controller = null;
    private ?BlogStructuredEditorHttpController $structuredController = null;
    private ?BlogEditorPreferencesHttpController
        $editorPreferencesController = null;
    private ?BlogAdminHttpRuntimeInterface $adminRuntime = null;
    private ?string $startupIssueCode = null;
    private bool $startupBlocked = false;

    public function __construct(
        ?BlogAdminHttpRuntimeFactoryInterface $runtimeFactory = null,
        ?BlogAdminRequestPolicy $requestPolicy = null,
        ?BlogAdminRuntimeIssueReporterInterface $issueReporter = null,
        ?WebAdminConfigLoader $webAdminConfigLoader = null,
        ?WebAdminRoutePolicy $webAdminRoutePolicy = null,
        ?PrivateRouteTransportPolicy $transportPolicy = null,
        ?BlogStructuredEditorRequestPolicy $structuredRequestPolicy = null,
        ?BlogEditorPreferencesRequestPolicy $editorPreferencesRequestPolicy =
            null
    ) {
        $this->runtimeFactory = $runtimeFactory
            ?? new BlogAdminHttpRuntimeFactory();
        $this->requestPolicy = $requestPolicy
            ?? new BlogAdminRequestPolicy();
        $this->issueReporter = $issueReporter
            ?? new PhpErrorLogBlogAdminRuntimeIssueReporter();
        $this->webAdminConfigLoader = $webAdminConfigLoader
            ?? new WebAdminConfigLoader();
        $this->webAdminRoutePolicy = $webAdminRoutePolicy
            ?? new WebAdminRoutePolicy();
        $this->transportPolicy = $transportPolicy
            ?? new PrivateRouteTransportPolicy();
        $this->structuredRequestPolicy = $structuredRequestPolicy
            ?? new BlogStructuredEditorRequestPolicy();
        $this->editorPreferencesRequestPolicy =
            $editorPreferencesRequestPolicy
            ?? new BlogEditorPreferencesRequestPolicy();
    }

    public static function moduleId(): string
    {
        return 'blog';
    }

    public function registerRoutes(
        ModuleRouteCollection $routes,
        ModuleRuntimeContext $context
    ): void {
        $configuration = WebAdminConfig::defaults();
        try {
            $configuration = $this->webAdminConfigLoader->load(
                $context->projectRoot(),
                $context->environment()
            );
        } catch (WebAdminConfigException) {
            $this->startupIssueCode =
                'blog.webadmin_configuration_invalid';
            $this->startupBlocked = true;
        }

        try {
            $languages = $context->languages();
        } catch (RuntimeException) {
            $languages = [];
            $configuration = WebAdminConfig::defaults();
            $this->startupIssueCode ??= 'blog.languages_invalid';
            $this->startupBlocked = true;
        }

        try {
            $resolution = $this->webAdminRoutePolicy->resolve(
                $context->projectRoot(),
                $configuration->basePath(),
                $languages
            );
        } catch (Throwable) {
            return;
        }
        $webAdminPrefix = $resolution->registeredPath();
        if ($webAdminPrefix === null) {
            return;
        }
        if ($configuration->basePath() !== $webAdminPrefix) {
            $configuration = $configuration->withBasePath($webAdminPrefix);
        }
        $prefix = $webAdminPrefix . '/blog';

        try {
            $routes->claimChildPrefix(
                self::moduleId(),
                WebAdminRouteProvider::moduleId(),
                $webAdminPrefix,
                $prefix,
                [$this, 'notFound'],
                [$this, 'methodNotAllowed']
            );
        } catch (RuntimeException) {
            // Blog never escapes or replaces the effective WebAdmin claim.
            return;
        }

        $definitions = [
            ['GET', $prefix, 'index'],
            ['GET', $prefix . '/trash', 'trash'],
            ['GET', $prefix . '/posts/new', 'newPost'],
            ['POST', $prefix . '/posts/create', 'create'],
            ['GET', $prefix . '/posts/edit', 'edit'],
            ['GET', $prefix . '/posts/url', 'urlManager'],
            ['GET', $prefix . '/posts/preview', 'preview'],
            ['POST', $prefix . '/posts/save', 'save'],
            ['POST', $prefix . '/posts/publish', 'publish'],
            ['POST', $prefix . '/posts/unpublish', 'unpublish'],
            ['POST', $prefix . '/posts/url-resolution', 'finalizeUrl'],
            ['POST', $prefix . '/posts/duplicate', 'duplicate'],
            ['POST', $prefix . '/posts/bulk', 'bulk'],
            ['GET', $prefix . '/posts/quick-edit', 'quickEdit'],
            ['POST', $prefix . '/posts/quick-edit', 'quickEdit'],
            ['POST', $prefix . '/posts/trash', 'trashPost'],
            ['POST', $prefix . '/posts/restore', 'restoreFromTrash'],
            ['GET', $prefix . '/posts/updated', 'updated'],
            ['GET', $prefix . '/editor', 'editor'],
            ['POST', $prefix . '/editor/save', 'editorSave'],
            ['POST', $prefix . '/editor/publish', 'editorPublish'],
            ['POST', $prefix . '/editor/seo-analysis', 'editorSeoAnalysis'],
            ['GET', $prefix . '/editor/preview', 'editorPreview'],
            ['GET', $prefix . '/editor/revisions', 'editorRevisions'],
            ['POST', $prefix . '/editor/restore', 'editorRestore'],
            [
                'GET',
                $prefix . '/settings/presentation',
                'editorPreferences',
            ],
            [
                'POST',
                $prefix . '/settings/presentation',
                'editorPreferencesSave',
            ],
        ];
        foreach ($definitions as [$method, $path, $handler]) {
            $routes->add(
                self::moduleId(),
                $method,
                $path,
                [$this, $handler]
            );
        }

        $this->runtimeContext = $context;
        $this->webAdminConfig = $configuration;
    }

    public function index(Request $request): Response
    {
        return $this->handle('index', $request);
    }

    public function newPost(Request $request): Response
    {
        return $this->handle('newPost', $request);
    }

    public function trash(Request $request): Response
    {
        return $this->handle('trash', $request);
    }

    public function create(Request $request): Response
    {
        return $this->handle('create', $request);
    }

    public function edit(Request $request): Response
    {
        return $this->handle('edit', $request);
    }

    public function preview(Request $request): Response
    {
        return $this->handle('preview', $request);
    }

    public function urlManager(Request $request): Response
    {
        return $this->handle('urlManager', $request);
    }

    public function save(Request $request): Response
    {
        return $this->handle('save', $request);
    }

    public function publish(Request $request): Response
    {
        return $this->handle('publish', $request);
    }

    public function unpublish(Request $request): Response
    {
        return $this->handle('unpublish', $request);
    }

    public function finalizeUrl(Request $request): Response
    {
        return $this->handle('finalizeUrl', $request);
    }

    public function duplicate(Request $request): Response
    {
        return $this->handle('duplicate', $request);
    }

    public function bulk(Request $request): Response
    {
        return $this->handle('bulk', $request);
    }

    public function trashPost(Request $request): Response
    {
        return $this->handle('trashPost', $request);
    }

    public function restoreFromTrash(Request $request): Response
    {
        return $this->handle('restoreFromTrash', $request);
    }

    public function updated(Request $request): Response
    {
        return $this->handle('updated', $request);
    }

    public function quickEdit(Request $request): Response
    {
        return $this->handleStructured('quickEdit', $request);
    }

    public function editor(Request $request): Response
    {
        return $this->handleStructured('edit', $request);
    }

    public function editorSave(Request $request): Response
    {
        return $this->handleStructured('save', $request);
    }

    public function editorPublish(Request $request): Response
    {
        return $this->handleStructured('publish', $request);
    }

    public function editorSeoAnalysis(Request $request): Response
    {
        return $this->handleStructured('seoAnalysis', $request);
    }

    public function editorPreview(Request $request): Response
    {
        return $this->handleStructured('preview', $request);
    }

    public function editorRevisions(Request $request): Response
    {
        return $this->handleStructured('revisions', $request);
    }

    public function editorRestore(Request $request): Response
    {
        return $this->handleStructured('restore', $request);
    }

    public function editorPreferences(Request $request): Response
    {
        return $this->handleEditorPreferences('index', $request);
    }

    public function editorPreferencesSave(Request $request): Response
    {
        return $this->handleEditorPreferences('save', $request);
    }

    private function handle(string $operation, Request $request): Response
    {
        if (
            $this->runtimeContext === null
            || $this->webAdminConfig === null
        ) {
            $this->reportStartupIssue();

            return $this->unavailable();
        }
        if (!$this->requestIsAllowed($operation, $request)) {
            return $this->response(400, 'Bad request');
        }
        if (!$this->transportPolicy->accepts(
            $request,
            $this->runtimeContext->environment()
        )) {
            return $this->response(400, 'Bad request');
        }
        if ($request->cookie($this->webAdminConfig->cookieName()) === null) {
            return $this->response(303, '', [
                'Location' => $this->webAdminConfig->basePath() . '/login',
            ]);
        }
        if (!$this->runtimeContext->environmentIsUsable()) {
            $this->issueReporter->report('blog.environment_unusable');

            return $this->unavailable();
        }
        if ($this->startupBlocked) {
            $this->reportStartupIssue();

            return $this->unavailable();
        }

        try {
            $this->controller ??= new BlogAdminHttpController(
                $this->runtime(),
                transportPolicy: $this->transportPolicy,
                environment: $this->runtimeContext->environment()
            );

            return $this->controller->{$operation}($request);
        } catch (Throwable $exception) {
            $this->issueReporter->report(
                $exception instanceof BlogAdminHttpRuntimeException
                    ? $exception->issueCode()
                    : 'blog.admin_runtime_unavailable'
            );

            return $this->unavailable();
        }
    }

    private function handleStructured(
        string $operation,
        Request $request
    ): Response {
        if (
            $this->runtimeContext === null
            || $this->webAdminConfig === null
        ) {
            $this->reportStartupIssue();

            return $this->unavailable();
        }
        $json = $operation === 'quickEdit' ? new BlogStructuredEditorHttpResponseFactory($this->webAdminConfig) : null;
        if (!$this->structuredRequestIsAllowed($operation, $request)
            || !$this->transportPolicy->accepts($request, $this->runtimeContext->environment())) {
            return $json?->json(400, ['ok' => false, 'error' => 'invalid']) ?? $this->response(400, 'Bad request');
        }
        if ($request->cookie($this->webAdminConfig->cookieName()) === null) {
            return $json?->json(401, ['ok' => false, 'error' => 'session_expired']) ?? $this->response(303, '', [
                'Location' => $this->webAdminConfig->basePath() . '/login',
            ]);
        }
        if (!$this->runtimeContext->environmentIsUsable()) {
            $this->issueReporter->report('blog.environment_unusable');

            return $this->unavailable();
        }
        if ($this->startupBlocked) {
            $this->reportStartupIssue();

            return $this->unavailable();
        }

        try {
            $runtime = $this->runtime();
            if (!$runtime instanceof BlogStructuredEditorHttpRuntimeInterface) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.structured_editor_unavailable'
                );
            }
            $this->structuredController ??=
                new BlogStructuredEditorHttpController(
                    $runtime,
                    transportPolicy: $this->transportPolicy,
                    environment: $this->runtimeContext->environment()
                );

            return $this->structuredController->{$operation}($request);
        } catch (Throwable $exception) {
            $this->issueReporter->report(
                $exception instanceof BlogAdminHttpRuntimeException
                    ? $exception->issueCode()
                    : 'blog.structured_editor_runtime_unavailable'
            );

            return $this->unavailable();
        }
    }

    private function handleEditorPreferences(
        string $operation,
        Request $request
    ): Response {
        if (
            $this->runtimeContext === null
            || $this->webAdminConfig === null
        ) {
            $this->reportStartupIssue();

            return $this->unavailable();
        }
        $accepted = $operation === 'index'
            ? $this->editorPreferencesRequestPolicy->acceptsIndex($request)
            : ($operation === 'save'
                && $this->editorPreferencesRequestPolicy->acceptsSave($request));
        if (!$accepted) {
            return $this->response(400, 'Bad request');
        }
        if (!$this->transportPolicy->accepts(
            $request,
            $this->runtimeContext->environment()
        )) {
            return $this->response(400, 'Bad request');
        }
        if ($request->cookie($this->webAdminConfig->cookieName()) === null) {
            return $this->response(303, '', [
                'Location' => $this->webAdminConfig->basePath() . '/login',
            ]);
        }
        if (
            !$this->runtimeContext->environmentIsUsable()
            || $this->startupBlocked
        ) {
            $this->reportStartupIssue();

            return $this->unavailable();
        }

        try {
            $runtime = $this->runtime();
            if (
                !$runtime instanceof BlogEditorPreferencesHttpRuntimeInterface
                || !$runtime->editorPreferencesReady()
            ) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.editor_preferences_runtime_unavailable'
                );
            }
            $this->editorPreferencesController ??=
                new BlogEditorPreferencesHttpController(
                    $runtime,
                    $this->editorPreferencesRequestPolicy,
                    transportPolicy: $this->transportPolicy,
                    environment: $this->runtimeContext->environment()
                );

            return $this->editorPreferencesController->{$operation}($request);
        } catch (Throwable $exception) {
            $this->issueReporter->report(
                $exception instanceof BlogAdminHttpRuntimeException
                    ? $exception->issueCode()
                    : 'blog.editor_preferences_runtime_unavailable'
            );

            return $this->unavailable();
        }
    }

    private function runtime(): BlogAdminHttpRuntimeInterface
    {
        if (
            $this->runtimeContext === null
            || $this->webAdminConfig === null
        ) {
            throw new BlogAdminHttpRuntimeException(
                'blog.admin_runtime_unavailable'
            );
        }

        return $this->adminRuntime ??= $this->runtimeFactory->create(
            $this->runtimeContext,
            $this->webAdminConfig
        );
    }

    private function requestIsAllowed(
        string $operation,
        Request $request
    ): bool {
        return match ($operation) {
            'index' => $this->requestPolicy->acceptsIndex($request),
            'trash' => $this->requestPolicy->acceptsTrashIndex($request),
            'updated' => $this->requestPolicy->acceptsUpdated($request),
            'newPost' => $this->requestPolicy->acceptsNew($request),
            'create' => $this->requestPolicy->acceptsCreate($request),
            'edit' => $this->requestPolicy->acceptsEdit($request),
            'urlManager' => $this->requestPolicy->acceptsUrlManager($request),
            'preview' => $this->requestPolicy->acceptsPreview($request),
            'save' => $this->requestPolicy->acceptsSave($request),
            'publish', 'unpublish' =>
                $this->requestPolicy->acceptsTransition($request),
            'finalizeUrl' =>
                $this->requestPolicy->acceptsUrlResolution($request),
            'duplicate' => $this->requestPolicy->acceptsDuplicate($request),
            'bulk' => $this->requestPolicy->acceptsBulk($request),
            'trashPost' => $this->requestPolicy->acceptsTrash($request),
            'restoreFromTrash' =>
                $this->requestPolicy->acceptsRestoreFromTrash($request),
            default => false,
        };
    }

    private function structuredRequestIsAllowed(
        string $operation,
        Request $request
    ): bool {
        return match ($operation) {
            'edit' => $this->structuredRequestPolicy->acceptsEditor($request),
            'quickEdit' => $this->structuredRequestPolicy->acceptsQuickEdit($request),
            'save' => $this->structuredRequestPolicy->acceptsSave($request),
            'publish' =>
                $this->structuredRequestPolicy->acceptsPublish($request),
            'seoAnalysis' =>
                $this->structuredRequestPolicy->acceptsSeoAnalysis($request),
            'preview' =>
                $this->structuredRequestPolicy->acceptsPreview($request),
            'revisions' =>
                $this->structuredRequestPolicy->acceptsRevisions($request),
            'restore' =>
                $this->structuredRequestPolicy->acceptsRestore($request),
            default => false,
        };
    }

    private function reportStartupIssue(): void
    {
        if ($this->startupIssueCode === null) {
            return;
        }
        $issueCode = $this->startupIssueCode;
        $this->startupIssueCode = null;
        $this->issueReporter->report($issueCode);
    }

    public function notFound(Request $request): Response
    {
        return $this->response(404, 'Not found');
    }

    /** @param list<string> $allowed */
    public function methodNotAllowed(
        Request $request,
        array $allowed
    ): Response {
        return $this->response(405, 'Method not allowed', [
            'Allow' => implode(', ', $allowed),
        ]);
    }

    private function unavailable(): Response
    {
        return $this->response(503, 'Service unavailable');
    }

    /** @param array<string, string> $headers */
    private function html(
        int $status,
        string $body,
        array $headers = []
    ): Response {
        return new Response($status, $body, $headers + $this->headers(
            "default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'"
        ) + [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Language' => 'es',
        ]);
    }

    /** @param array<string, string> $headers */
    private function response(
        int $status,
        string $body,
        array $headers = []
    ): Response {
        return new Response($status, $body, $headers + $this->headers(
            "default-src 'none'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'"
        ) + ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** @return array<string, string> */
    private function headers(string $csp): array
    {
        return [
            'Cache-Control' =>
                'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Security-Policy' => $csp,
            'Permissions-Policy' =>
                'camera=(), microphone=(), geolocation=()',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
    }
}
