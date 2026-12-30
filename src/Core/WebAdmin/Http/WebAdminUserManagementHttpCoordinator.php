<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Security\ConstantTime;
use App\Core\WebAdmin\UserManagement\DelegableCapability;
use App\Core\WebAdmin\UserManagement\DelegableCapabilityCatalog;
use App\Core\WebAdmin\UserManagement\EditorInviteResult;
use App\Core\WebAdmin\UserManagement\EditorMutationResult;
use App\Core\WebAdmin\UserManagement\EditorSummary;

/** Coordinates the private editor-management HTTP surface. */
final class WebAdminUserManagementHttpCoordinator
{
    private const USERS_VIEW = 'webadmin.users.view';
    private const USERS_INVITE = 'webadmin.users.invite';
    private const USERS_SUSPEND = 'webadmin.users.suspend';
    private const USERS_CAPABILITIES_MANAGE =
        'webadmin.users.capabilities.manage';

    public function __construct(
        private readonly WebAdminHttpRuntime $runtime,
        private readonly WebAdminHttpRequestPolicy $requestPolicy,
        private readonly WebAdminHtmlRenderer $renderer,
        private readonly WebAdminHttpResponseFactory $responses,
        private readonly WebAdminShellContextFactory $shells
    ) {
    }

    public function users(Request $request): Response
    {
        if (!$this->requestPolicy->acceptsUserListNavigation($request)) {
            return $this->responses->plain(400, 'Bad request');
        }
        if ($request->method() === 'HEAD') {
            return $this->responses->html(200, '');
        }

        $context = $this->managementContext($request, true);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->hasCapability($context['token'], self::USERS_VIEW)) {
            return $this->responses->plain(403, 'Forbidden');
        }

        $cursor = $request->query('after');
        $page = $this->runtime->userManagement()->listEditors(
            $context['token'],
            50,
            is_string($cursor) ? $cursor : null
        );
        if ($page === null) {
            return $this->hasCapability($context['token'], self::USERS_VIEW)
                ? $this->responses->plain(400, 'Bad request')
                : $this->responses->plain(403, 'Forbidden');
        }

        $canInvite = $this->canInvite($context['token']);
        return $this->responses->html(200, $this->renderer->editorList(
            basePath: $this->responses->rootPath(),
            editors: array_map(
                fn (EditorSummary $editor): array =>
                    $this->editorRow($editor),
                $page->editors()
            ),
            nextAfter: $page->nextCursor(),
            canInvite: $canInvite,
            canChooseProfile: $canInvite && $this->runtime->userManagement()->delegatedAdminAvailable(),
            shell: $this->shells->create(
                $context['token'],
                $context['csrf'],
                '/users'
            )
        ), allowEditorRequests: $canInvite);
    }

    public function inviteEditorForm(Request $request): Response
    {
        if (!$this->requestPolicy->acceptsSafeNavigation($request)) {
            return $this->responses->plain(400, 'Bad request');
        }
        if ($request->method() === 'HEAD') {
            return $this->responses->html(200, '');
        }

        $context = $this->managementContext($request, true);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->canInvite($context['token'])) {
            return $this->responses->plain(403, 'Forbidden');
        }

        $capabilities = $this->delegableCapabilityRows(
            $context['token'],
            []
        );
        if ($capabilities === null) {
            return $this->responses->plain(403, 'Forbidden');
        }

        return $this->responses->html(200, $this->renderer->editorInvite(
            basePath: $this->responses->rootPath(),
            csrf: $context['csrf'],
            capabilities: $capabilities,
            canChooseProfile: $this->runtime->userManagement()->delegatedAdminAvailable(),
            shell: $this->shells->create(
                $context['token'],
                $context['csrf'],
                '/users'
            )
        ));
    }

    public function inviteEditor(Request $request): Response
    {
        if (!$this->requestPolicy->acceptsUserInvitation($request)) {
            return $this->responses->plain(400, 'Bad request');
        }

        $context = $this->managementContext($request, true);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->validSubmittedCsrf($request, $context['csrf'])) {
            return $this->responses->plain(403, 'Forbidden');
        }
        if (!$this->canInvite($context['token'])) {
            return $this->responses->plain(403, 'Forbidden');
        }

        $profile = (string) $request->form('profile', 'editor');
        $canChooseProfile = $this->runtime->userManagement()->delegatedAdminAvailable();
        if ($profile === 'delegated_admin' && !$canChooseProfile) {
            return $this->responses->plain(403, 'Forbidden');
        }
        $capabilities = $this->submittedCapabilities($request);
        $result = $this->runtime->userManagement()->inviteEditor(
            $context['token'],
            (string) $request->form('csrf'),
            (string) $request->form('display_name'),
            (string) $request->form('email'),
            $capabilities,
            locale: $this->renderer->accessLanguage(),
            role: $profile
        );
        if ($result->status() === EditorInviteResult::INVITED) {
            return $this->responses->redirect(
                $this->responses->rootPath() . '/users/updated'
            );
        }
        if ($result->status() === EditorInviteResult::DENIED) {
            return $this->responses->plain(403, 'Forbidden');
        }

        $rows = $this->delegableCapabilityRows(
            $context['token'],
            $capabilities
        );
        if ($rows === null) {
            return $this->responses->plain(403, 'Forbidden');
        }

        return $this->responses->html(422, $this->renderer->editorInvite(
            basePath: $this->responses->rootPath(),
            csrf: $context['csrf'],
            capabilities: $rows,
            failed: true,
            canChooseProfile: $canChooseProfile,
            selectedProfile: $profile,
            shell: $this->shells->create(
                $context['token'],
                $context['csrf'],
                '/users'
            )
        ));
    }

    public function editEditor(Request $request): Response
    {
        if (!$this->requestPolicy->acceptsUserDetailNavigation($request)) {
            return $this->responses->plain(400, 'Bad request');
        }
        if ($request->method() === 'HEAD') {
            return $this->responses->html(200, '');
        }

        $context = $this->managementContext($request, true);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->hasCapability($context['token'], self::USERS_VIEW)) {
            return $this->responses->plain(403, 'Forbidden');
        }

        $target = (string) $request->query('user');
        $editor = $this->runtime->userManagement()->editorDetail(
            $context['token'],
            $target
        );
        if ($editor === null) {
            return $this->hasCapability($context['token'], self::USERS_VIEW)
                ? $this->responses->plain(404, 'Not found')
                : $this->responses->plain(403, 'Forbidden');
        }

        $role = $this->runtime->userManagement()->managementRole($context['token']);
        $owner = in_array($role, ['system_superadmin', 'site_admin'], true);
        $canManage = $owner && $this->hasCapability(
            $context['token'],
            self::USERS_CAPABILITIES_MANAGE
        );
        $capabilities = $canManage ? $this->delegableCapabilityRows(
            $context['token'],
            $editor->directCapabilities()
        ) : [];
        if ($capabilities === null) {
            return $this->responses->plain(403, 'Forbidden');
        }
        $isSelf = ConstantTime::equals(
            $context['user_public_id'],
            $editor->publicId()
        );
        $canInvite = $this->canInvite($context['token'], $role);
        $canSuspend = $owner && $this->hasCapability(
            $context['token'],
            self::USERS_SUSPEND
        );
        if (
            $editor->status() === 'suspended'
            && $editor->activatedAt() === null
            && !$canInvite
        ) {
            $canSuspend = false;
        }

        return $this->responses->html(200, $this->renderer->editorDetail(
            basePath: $this->responses->rootPath(),
            csrf: $context['csrf'],
            editor: $this->editorRow($editor),
            capabilities: $capabilities,
            canReplaceCapabilities: $canManage && !$isSelf,
            canSuspend: $canSuspend && !$isSelf,
            canResendInvite: $canInvite && !$isSelf,
            deleteToken: $canManage && !$isSelf ? $editor->deleteToken() : null,
            mediaCount: $editor->mediaCount(),
            canTransfer: $role === 'system_superadmin' && $canManage && $canSuspend && $canInvite
                && !$isSelf && $editor->delegated() && $editor->status() === 'active'
                && $editor->activatedAt() !== null
                && $this->hasCapability($context['token'], 'webadmin.system.diagnose'),
            shell: $this->shells->create(
                $context['token'],
                $context['csrf'],
                '/users'
            )
        ));
    }

    public function replaceEditorCapabilities(Request $request): Response
    {
        if (!$this->requestPolicy->acceptsCapabilitiesFormPost(
            $request,
            ['csrf', 'target']
        )) {
            return $this->responses->plain(400, 'Bad request');
        }

        $context = $this->managementContext($request, true);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->validSubmittedCsrf($request, $context['csrf'])) {
            return $this->responses->plain(403, 'Forbidden');
        }
        if (!$this->hasCapability(
            $context['token'],
            self::USERS_CAPABILITIES_MANAGE
        )) {
            return $this->responses->plain(403, 'Forbidden');
        }

        return $this->mutationResponse(
            $this->runtime->userManagement()->replaceCapabilities(
                $context['token'],
                (string) $request->form('csrf'),
                (string) $request->form('target'),
                $this->submittedCapabilities($request)
            )
        );
    }

    public function suspendEditor(Request $request): Response
    {
        return $this->stateMutation(
            $request,
            self::USERS_SUSPEND,
            fn (string $token, string $csrf, string $target):
                EditorMutationResult => $this->runtime->userManagement()
                    ->suspendEditor($token, $csrf, $target)
        );
    }

    public function deleteEditor(Request $request): Response
    {
        if (!$this->requestPolicy->acceptsEditorDeletion($request)) {
            return $this->responses->plain(400, 'Bad request');
        }
        $context = $this->managementContext($request, true);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->validSubmittedCsrf($request, $context['csrf'])) {
            return $this->responses->plain(403, 'Forbidden');
        }
        $result = $this->runtime->userManagement()->deleteEditor(
            $context['token'],
            (string) $request->form('csrf'),
            (string) $request->form('target'),
            (string) $request->form('delete_token')
        );
        if (in_array($result->status(), [EditorMutationResult::REFERENCED, EditorMutationResult::STATE_CONFLICT], true)) {
            return $this->responses->html(409, $this->renderer->editorDeletionBlocked(
                $this->responses->rootPath(),
                $this->shells->create($context['token'], $context['csrf'], '/users'),
                $result->status() === EditorMutationResult::REFERENCED
            ));
        }

        return $this->mutationResponse($result);
    }

    public function resumeEditor(Request $request): Response
    {
        return $this->stateMutation(
            $request,
            self::USERS_SUSPEND,
            fn (string $token, string $csrf, string $target):
                EditorMutationResult => $this->runtime->userManagement()
                    ->resumeEditor($token, $csrf, $target, $this->renderer->accessLanguage())
        );
    }

    public function resendEditorInvitation(Request $request): Response
    {
        return $this->stateMutation(
            $request,
            self::USERS_INVITE,
            fn (string $token, string $csrf, string $target):
                EditorMutationResult => $this->runtime->userManagement()
                    ->resendInvitation($token, $csrf, $target, $this->renderer->accessLanguage())
        );
    }

    public function transferSiteAdmin(Request $request): Response
    {
        if (!$this->requestPolicy->acceptsOwnershipTransfer($request)) {
            return $this->responses->plain(400, 'Bad request');
        }
        $context = $this->managementContext($request, true);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->validSubmittedCsrf($request, $context['csrf'])
            || $this->runtime->userManagement()->managementRole($context['token']) !== 'system_superadmin') {
            return $this->responses->plain(403, 'Forbidden');
        }

        return $this->mutationResponse($this->runtime->userManagement()->transferSiteAdmin(
            $context['token'],
            (string) $request->form('csrf'),
            (string) $request->form('target')
        ));
    }

    public function usersUpdated(Request $request): Response
    {
        if (!$this->requestPolicy->acceptsSafeNavigation($request)) {
            return $this->responses->plain(400, 'Bad request');
        }
        if ($request->method() === 'HEAD') {
            return $this->responses->html(200, '');
        }

        $context = $this->managementContext($request, true);
        if ($context instanceof Response) {
            return $context;
        }

        return $this->responses->html(
            200,
            $this->renderer->editorOperationCompleted(
                basePath: $this->responses->rootPath(),
                showUsersLink: $this->hasCapability(
                    $context['token'],
                    self::USERS_VIEW
                ),
                shell: $this->shells->create(
                    $context['token'],
                    $context['csrf'],
                    '/users'
                )
            )
        );
    }

    /**
     * @return array{token: string, csrf: string, user_public_id: string}|Response
     */
    private function managementContext(
        Request $request,
        bool $requiresCsrf = false
    ): array|Response {
        $token = $request->cookie($this->runtime->config()->cookieName());
        if ($token === null) {
            return $this->responses->redirect($this->responses->loginPath());
        }
        $session = $this->runtime->authentication()
            ->resolveAuthenticatedSession($token);
        if ($session === null) {
            return $this->responses->withExpiredCookie(
                $this->responses->redirect($this->responses->loginPath())
            );
        }
        if (!$this->runtime->authorization()->mayAccessWebAdmin($token)) {
            $this->runtime->authentication()->revokeSession($token);

            return $this->responses->withExpiredCookie(
                $this->responses->redirect($this->responses->loginPath())
            );
        }

        $csrf = '';
        if ($requiresCsrf) {
            $secrets = $this->runtime->authentication()
                ->authenticatedCsrfToken($token);
            if ($secrets === null) {
                return $this->responses->withExpiredCookie(
                    $this->responses->redirect(
                        $this->responses->loginPath()
                    )
                );
            }
            $csrf = $secrets->csrfToken();
        }

        return [
            'token' => $token,
            'csrf' => $csrf,
            'user_public_id' => $session->userPublicId(),
        ];
    }

    private function hasCapability(string $token, string $capability): bool
    {
        return $this->runtime->authorization()->hasCapability(
            $token,
            $capability
        );
    }

    private function canInvite(string $token, ?string $role = null): bool
    {
        return $this->hasCapability($token, self::USERS_INVITE)
            && in_array($role ?? $this->runtime->userManagement()->managementRole($token), [
                'system_superadmin', 'site_admin', 'delegated_admin',
            ], true);
    }

    private function validSubmittedCsrf(
        Request $request,
        string $expected
    ): bool {
        $submitted = $request->form('csrf');

        return is_string($submitted)
            && ConstantTime::equals($expected, $submitted);
    }

    /** @return list<string> */
    private function submittedCapabilities(Request $request): array
    {
        $submitted = $request->form('capabilities', []);
        if (!is_array($submitted) || !array_is_list($submitted)) {
            return [];
        }

        return array_values(array_filter(
            $submitted,
            static fn (mixed $value): bool => is_string($value)
        ));
    }

    /**
     * @param list<string> $selected
     * @return list<array{code: string, label: string, selected: bool}>|null
     */
    private function delegableCapabilityRows(
        string $token,
        array $selected
    ): ?array {
        if (!$this->hasCapability(
            $token,
            self::USERS_CAPABILITIES_MANAGE
        )) {
            return [];
        }
        $catalog = $this->runtime->userManagement()
            ->delegableCapabilities($token);
        if (!$catalog instanceof DelegableCapabilityCatalog) {
            return null;
        }
        $selected = array_fill_keys($selected, true);

        return array_map(
            fn (DelegableCapability $capability): array => [
                'code' => $capability->code(),
                'label' => $this->capabilityLabel($capability),
                'selected' => isset($selected[$capability->code()]),
            ],
            $catalog->capabilities()
        );
    }

    private function capabilityLabel(DelegableCapability $capability): string
    {
        return match ($capability->labelKey()) {
            'webadmin.capabilities.users_view' => WebAdminUi::text('Consultar editores', 'Ikusi editoreak'),
            'webadmin.capabilities.media_view' =>
                WebAdminUi::text('Consultar la biblioteca de medios', 'Ikusi multimedia-liburutegia'),
            'webadmin.capabilities.media_upload' =>
                WebAdminUi::text('Subir imágenes a la biblioteca', 'Igo irudiak liburutegira'),
            'webadmin.capabilities.media_delete' =>
                WebAdminUi::text('Eliminar imágenes de la biblioteca', 'Ezabatu irudiak liburutegitik'),
            'webadmin.capabilities.calendar_view' =>
                WebAdminUi::text('Consultar el calendario', 'Ikusi egutegia'),
            'webadmin.capabilities.calendar_manage' =>
                WebAdminUi::text('Gestionar el calendario y sus eventos', 'Kudeatu egutegia eta ekitaldiak'),
            'webadmin.capabilities.calendar_publish' =>
                WebAdminUi::text('Publicar eventos del calendario', 'Argitaratu egutegiko ekitaldiak'),
            'webadmin.capabilities.forms_view' =>
                WebAdminUi::text('Consultar formularios', 'Ikusi inprimakiak'),
            'webadmin.capabilities.forms_manage' =>
                WebAdminUi::text('Crear y editar borradores de formularios', 'Sortu eta editatu inprimakien zirriborroak'),
            'webadmin.capabilities.forms_publish' =>
                WebAdminUi::text('Publicar formularios y sus textos en línea', 'Argitaratu inprimakiak eta haien testuak webgunean'),
            'blog.capabilities.articles_view' =>
                WebAdminUi::text('Consultar artículos del Blog', 'Ikusi blogeko artikuluak'),
            'blog.capabilities.articles_edit' =>
                WebAdminUi::text('Crear y editar artículos del Blog', 'Sortu eta editatu blogeko artikuluak'),
            'blog.capabilities.articles_publish' =>
                WebAdminUi::text('Publicar y retirar artículos del Blog', 'Argitaratu eta kendu blogeko artikuluak'),
            'blog.capabilities.articles_delete' =>
                WebAdminUi::text('Enviar artículos del Blog a la papelera y restaurarlos', 'Bidali blogeko artikuluak zakarrontzira eta berreskuratu'),
            'blog.capabilities.analytics_view' =>
                WebAdminUi::text('Consultar analítica del Blog', 'Ikusi blogaren estatistikak'),
            'blog.capabilities.categories_view' =>
                WebAdminUi::text('Consultar categorías del Blog', 'Ikusi blogeko kategoriak'),
            'blog.capabilities.categories_edit' =>
                WebAdminUi::text('Crear y editar categorías del Blog', 'Sortu eta editatu blogeko kategoriak'),
            'blog.capabilities.tags_view' =>
                WebAdminUi::text('Consultar etiquetas del Blog', 'Ikusi blogeko etiketak'),
            'blog.capabilities.tags_edit' =>
                WebAdminUi::text('Crear y asignar etiquetas del Blog', 'Sortu eta esleitu blogeko etiketak'),
            'commerce.capabilities.products_view' =>
                WebAdminUi::text('Consultar productos', 'Ikusi produktuak'),
            'commerce.capabilities.products_edit' =>
                WebAdminUi::text('Crear y editar productos', 'Sortu eta editatu produktuak'),
            'commerce.capabilities.products_publish' =>
                WebAdminUi::text('Publicar productos', 'Argitaratu produktuak'),
            'commerce.capabilities.products_archive' =>
                WebAdminUi::text('Archivar productos', 'Artxibatu produktuak'),
            'commerce.capabilities.taxonomies_view' =>
                WebAdminUi::text('Consultar categorías y etiquetas de productos', 'Ikusi produktuen kategoriak eta etiketak'),
            'commerce.capabilities.taxonomies_edit' =>
                WebAdminUi::text('Gestionar categorías y etiquetas de productos', 'Kudeatu produktuen kategoriak eta etiketak'),
            'commerce.capabilities.inquiries_view' =>
                WebAdminUi::text('Consultar solicitudes', 'Ikusi eskaerak'),
            'commerce.capabilities.inquiries_manage' =>
                WebAdminUi::text('Gestionar solicitudes', 'Kudeatu eskaerak'),
            'commerce.capabilities.settings_manage' =>
                WebAdminUi::text('Gestionar la configuración de la tienda', 'Kudeatu dendaren ezarpenak'),
            default => $capability->code(),
        };
    }

    /**
     * @return array{
     *     public_id: string,
     *     email: string,
     *     display_name: ?string,
     *     status: string,
     *     delegated: bool
     * }
     */
    private function editorRow(EditorSummary $editor): array
    {
        return [
            'public_id' => $editor->publicId(),
            'email' => $editor->emailCanonical(),
            'display_name' => $editor->displayName(),
            'status' => $editor->status(),
            'delegated' => $editor->delegated(),
        ];
    }

    /**
     * @param callable(string, string, string): EditorMutationResult $mutation
     */
    private function stateMutation(
        Request $request,
        string $requiredCapability,
        callable $mutation
    ): Response {
        if (!$this->requestPolicy->acceptsFormPost(
            $request,
            ['csrf', 'target']
        )) {
            return $this->responses->plain(400, 'Bad request');
        }
        $context = $this->managementContext($request, true);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->validSubmittedCsrf($request, $context['csrf'])) {
            return $this->responses->plain(403, 'Forbidden');
        }
        if (!$this->hasCapability($context['token'], $requiredCapability)) {
            return $this->responses->plain(403, 'Forbidden');
        }

        return $this->mutationResponse($mutation(
            $context['token'],
            (string) $request->form('csrf'),
            (string) $request->form('target')
        ));
    }

    private function mutationResponse(EditorMutationResult $result): Response
    {
        return match ($result->status()) {
            EditorMutationResult::APPLIED,
            EditorMutationResult::UNCHANGED,
            EditorMutationResult::ALREADY_QUEUED =>
                $this->responses->redirect(
                    $this->responses->rootPath() . '/users/updated'
                ),
            EditorMutationResult::DENIED =>
                $this->responses->plain(403, 'Forbidden'),
            EditorMutationResult::NOT_FOUND =>
                $this->responses->plain(404, 'Not found'),
            EditorMutationResult::INVALID =>
                $this->responses->plain(400, 'Bad request'),
            EditorMutationResult::REFERENCED, EditorMutationResult::STATE_CONFLICT =>
                $this->responses->plain(409, 'Conflict'),
        };
    }
}
