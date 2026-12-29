<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Profile\WebAdminPublicProfile;
use InvalidArgumentException;

final class WebAdminHtmlRenderer
{
    private readonly WebAdminAuthHtmlRenderer $authRenderer;
    private readonly WebAdminShellRenderer $shellRenderer;

    public function __construct(
        ?WebAdminPageDocumentRenderer $documentRenderer = null,
        ?WebAdminAuthHtmlRenderer $authRenderer = null,
        ?WebAdminShellRenderer $shellRenderer = null
    ) {
        $documentRenderer ??= new WebAdminPageDocumentRenderer();
        $this->authRenderer = $authRenderer
            ?? new WebAdminAuthHtmlRenderer(
                documents: $documentRenderer
            );
        $this->shellRenderer = $shellRenderer
            ?? new WebAdminShellRenderer($documentRenderer);
    }

    public function login(
        string $basePath,
        string $csrf,
        bool $failed,
        ?string $notice = null
    ): string {
        return $this->authRenderer->login(
            $basePath,
            $csrf,
            $failed,
            $notice
        );
    }

    public function loginNotice(bool $activated): string
    {
        return $this->authRenderer->labels->text($activated ? 'activated' : 'updated');
    }

    public function accessLanguage(): string
    {
        return $this->authRenderer->labels->language;
    }

    /** @param list<WebAdminNavigationItem> $moduleNavigation */
    public function dashboard(
        string $basePath,
        string $csrf,
        bool $showUsersLink = false,
        array $moduleNavigation = [],
        ?WebAdminShellContext $shell = null,
        bool $showProfileLink = false,
        array $summary = [],
        ?string $viewerName = null,
        string $timeZone = 'UTC'
    ): string {
        if (!array_is_list($moduleNavigation)) {
            throw new InvalidArgumentException(
                'Invalid WebAdmin navigation presentation list.'
            );
        }

        foreach ($moduleNavigation as $item) {
            if (!$item instanceof WebAdminNavigationItem) {
                throw new InvalidArgumentException(
                    'Invalid WebAdmin navigation presentation item.'
                );
            }
        }

        $shell ??= new WebAdminShellContext(
            basePath: $basePath,
            logoutCsrf: $csrf,
            activePath: '',
            showUsersLink: $showUsersLink,
            moduleNavigation: $moduleNavigation
        );

        $assets = $shell->assets();
        // The dashboard can open the same product editor without navigating to Commerce.
        $catalog = array_filter($shell->moduleNavigation(),
            static fn(WebAdminNavigationItem $item): bool => $item->suffix() === '/commerce');
        $dashboardShell = new WebAdminShellContext(
            $shell->basePath(), $shell->logoutCsrf(), $shell->activePath(),
            $shell->showUsersLink(), $shell->moduleNavigation(), $shell->inspectorHtml(),
            new WebAdminPageAssets(
                [...$assets->stylesheets(), '/assets/modules/webadmin/webadmin-dashboard.css',
                    ...($catalog ? ['/assets/modules/commerce/admin.css'] : [])],
                [...$assets->scripts(), ...($catalog ? ['/assets/modules/commerce/admin.js'] : [])],
                $assets->revision
            ),
            $shell->brand
        );
        return $this->shellRenderer->render('Gestión web',
            (new WebAdminDashboardHtmlRenderer())->render(
                $basePath, $summary, $showProfileLink, $viewerName, $timeZone, $shell->moduleNavigation()
            ),
            $dashboardShell);
    }

    public function profile(
        string $basePath,
        string $csrf,
        WebAdminPublicProfile $profile,
        bool $updated = false,
        ?WebAdminShellContext $shell = null,
        #[\SensitiveParameter] ?string $account = null,
        ?string $passwordError = null
    ): string {
        $shell ??= new WebAdminShellContext(
            basePath: $basePath,
            logoutCsrf: $csrf,
            activePath: '/profile'
        );
        $notice = $updated
            ? '<p role="status">Perfil actualizado.</p>' : '';
        return $this->shellRenderer->render(
            'Mi perfil',
            '<article class="webadminAccount webadminAccount--profile" aria-labelledby="webadmin-profile-title">'
            . '<h1 id="webadmin-profile-title">Mi perfil</h1>'
            . '<p>Tu nombre y tu rol de <strong>' . $this->escape($profile->roleLabel())
            . '</strong> aparecen en las firmas de los art&iacute;culos.</p>' . $notice
            . '<form method="post" action="'
            . $this->path($basePath, '/profile') . '">'
            . $this->csrfInput($csrf)
            . '<input type="hidden" name="lock_version" value="'
            . $profile->lockVersion() . '">'
            . '<div><label for="webadmin-profile-name">Nombre visible</label>'
            . '<input id="webadmin-profile-name" name="display_name" '
            . 'type="text" maxlength="120" value="'
            . $this->escape($profile->displayName() ?? '') . '"></div>'
            . '<div><label for="webadmin-profile-zone">Zona horaria IANA</label>'
            . '<input id="webadmin-profile-zone" name="time_zone" type="text" '
            . 'maxlength="64" autocapitalize="none" spellcheck="false" '
            . 'aria-describedby="webadmin-profile-zone-help" '
            . 'data-webadmin-profile-time-zone value="'
            . ($profile->timeZoneConfigured()
                ? $this->escape($profile->timeZone()->value()) : '')
            . '"><small id="webadmin-profile-zone-help">Usa un identificador como '
            . '<code>Europe/Madrid</code>. Deja el campo en blanco para usar UTC.</small>'
            . '<span role="status" aria-live="polite" hidden '
            . 'data-webadmin-profile-time-zone-status></span></div>'
            . '<div class="webadminActionGroup">'
            . '<button class="webadminAction webadminAction--primary" '
            . 'type="submit">Guardar perfil</button>'
            . $this->backToDashboard($basePath) . '</div></form>'
            . ($account === null ? '' : $this->authRenderer->profilePasswordForm(
                $basePath, $csrf, $account, $passwordError
            ))
            . '</article>',
            $shell
        );
    }

    /**
     * @param list<array{
     *     public_id: string,
     *     email: string,
     *     display_name: ?string,
     *     status: string,
     *     delegated?: bool
     * }> $editors
     */
    public function editorList(
        string $basePath,
        array $editors,
        ?string $nextAfter,
        bool $canInvite,
        ?WebAdminShellContext $shell = null,
        bool $canChooseProfile = false
    ): string {
        $rows = '';
        foreach ($editors as $editor) {
            $editor = $this->editorRow($editor);
            $displayName = $editor['display_name'] !== null
                && trim($editor['display_name']) !== ''
                    ? $editor['display_name']
                    : 'Sin nombre indicado';
            $editUrl = $this->pathWithQuery(
                $basePath,
                '/users/edit',
                ['user' => $editor['public_id']]
            );

            $manage = $editor['delegated'] ? 'Gestionar acceso' : 'Gestionar editor';
            $rows .= '<tr><th scope="row">'
                . $this->escape($displayName) . '</th><td>'
                . $this->escape($editor['email']) . '</td><td>'
                . $this->profileLabel($editor['delegated']) . '</td><td>'
                . $this->statusLabel($editor['status'])
                . '</td><td><a class="webadminAction webadminAction--secondary webadminAction--compact" '
                . 'aria-label="' . $manage . ' ' . $this->escape($editor['email']) . '" href="' . $editUrl
                . '">' . $manage . '</a></td></tr>';
        }

        $title = 'Equipo del panel';
        $caption = $canChooseProfile ? 'Personas invitadas al panel' : 'Listado de editores';
        $invite = $canChooseProfile ? 'Invitar al panel' : 'Invitar editor';
        $listing = $rows === ''
            ? '<section aria-label="' . $caption . '"><p>' . ($canChooseProfile
                ? 'No hay cuentas para mostrar.' : 'No hay editores para mostrar.') . '</p></section>'
            : '<table class="webadminEditors"><caption>' . $caption . '</caption><thead><tr>'
                . '<th scope="col">Nombre</th><th scope="col">Correo</th>'
                . '<th scope="col">Perfil</th><th scope="col">Estado</th><th scope="col">Acciones</th>'
                . '</tr></thead><tbody>' . $rows . '</tbody></table>';

        $inviteLink = $canInvite
            ? '<a data-webadmin-dialog-url class="webadminAction webadminAction--primary" href="'
                . $this->path($basePath, '/users/invite')
                . '"><span aria-hidden="true">+</span>' . $invite . '</a>'
            : '';
        $nextLink = $nextAfter !== null && $nextAfter !== ''
            ? '<a class="webadminAction webadminAction--secondary" rel="next" href="'
                . $this->pathWithQuery(
                    $basePath,
                    '/users',
                    ['after' => $nextAfter]
                )
                . '">Ver m&aacute;s<span aria-hidden="true">&rarr;</span></a>'
            : '';

        $shell ??= new WebAdminShellContext(
            basePath: $basePath,
            logoutCsrf: null,
            activePath: '/users',
            showUsersLink: true
        );

        return $this->shellRenderer->render(
            $title,
            '<article class="webadminAccount webadminAccount--list" aria-labelledby="webadmin-users-title">'
            . '<header class="webadminActionGroup">'
            . '<div class="webadminHelpHeading"><h1 id="webadmin-users-title">' . $title . '</h1>'
            . ($canInvite ? WebAdminContextHelp::steps('¿Cómo doy acceso al panel?', [
                'Pulsa «' . $invite . '» y escribe el correo de la persona que va a entrar.',
                $canChooseProfile ? 'Elige el perfil. Un administrador delegado también puede invitar a otras personas.'
                    : 'Elige los permisos que necesita y pulsa «Enviar invitación».',
                'La persona recibe un enlace para crear su contraseña.',
                'Consulta el estado de cada invitación en el listado.',
            ]) : WebAdminContextHelp::steps('¿Qué puedo consultar aquí?', [
                'Busca el correo del editor y comprueba su estado.',
                'Para dar de alta a otra persona, pide a un administrador que la invite.',
            ])) . '</div>'
            . $inviteLink . '</header>'
            . $listing
            . '<div class="webadminActionGroup">' . $nextLink
            . $this->backToDashboard($basePath) . '</div></article>',
            $shell
        );
    }

    /**
     * @param list<array{code: string, label: string, selected: bool}> $capabilities
     */
    public function editorInvite(
        string $basePath,
        string $csrf,
        array $capabilities,
        bool $failed = false,
        ?WebAdminShellContext $shell = null,
        bool $canChooseProfile = false,
        string $selectedProfile = 'editor'
    ): string {
        $feedback = $this->formError(
            $failed,
            'webadmin-user-invite-error'
        );

        $shell ??= new WebAdminShellContext(
            basePath: $basePath,
            logoutCsrf: null,
            activePath: '/users',
            showUsersLink: true
        );

        $title = $canChooseProfile ? 'Invitar al panel' : 'Invitar editor';
        $profile = $canChooseProfile
            ? '<div class="webadminInviteProfile"><label for="webadmin-user-profile">Perfil</label>'
                . '<select id="webadmin-user-profile" name="profile" aria-describedby="webadmin-profile-help">'
                . '<option value="editor">Editor</option>'
                . '<option value="delegated_admin"' . ($selectedProfile === 'delegated_admin' ? ' selected' : '')
                . '>Administrador delegado</option></select>'
                . '<small id="webadmin-profile-help">El administrador delegado puede invitar a más editores y administradores delegados.</small></div>'
            : '';
        $canAssign = !$canChooseProfile || $capabilities !== [];
        return $this->shellRenderer->render(
            $title,
            '<article class="webadminAccount" data-webadmin-dialog-content aria-labelledby="webadmin-user-invite-title">'
            . '<div class="webadminHelpHeading"><h1 id="webadmin-user-invite-title">' . $title . '</h1>'
            . $this->invitationHelp($shell, $canChooseProfile, $canAssign) . '</div>'
            . '<p id="webadmin-user-invite-description">La persona recibirá un enlace para crear su contraseña.</p>'
            . $feedback
            . '<form method="post" action="'
            . $this->path($basePath, '/users/invite')
            . '" aria-describedby="webadmin-user-invite-description'
            . ($failed ? ' webadmin-user-invite-error' : '') . '">'
            . $this->csrfInput($csrf)
            . '<div class="webadminAccount-fields">'
            . '<div><label for="webadmin-user-email">Correo electr&oacute;nico</label>'
            . '<input id="webadmin-user-email" name="email" type="email" '
            . 'autocomplete="off" autocapitalize="none" spellcheck="false" '
            . 'maxlength="254" required></div>'
            . '<div><label for="webadmin-user-display-name">Nombre visible (opcional)</label>'
            . '<input id="webadmin-user-display-name" name="display_name" '
            . 'type="text" autocomplete="off" maxlength="120"></div></div>'
            . $profile
            . ($canAssign ? $this->capabilityFieldset($capabilities, 'invite', $canChooseProfile) : '')
            . '<div class="webadminActionGroup">'
            . '<button class="webadminAction webadminAction--primary" '
            . 'type="submit">Enviar invitaci&oacute;n</button>'
            . $this->backToUsers($basePath)
            . '</div></form></article>',
            $shell
        );
    }

    /**
     * @param array{
     *     public_id: string,
     *     email: string,
     *     display_name: ?string,
     *     status: string,
     *     delegated?: bool
     * } $editor
     * @param list<array{code: string, label: string, selected: bool}> $capabilities
     */
    public function editorDetail(
        string $basePath,
        string $csrf,
        array $editor,
        array $capabilities,
        bool $canReplaceCapabilities,
        bool $canSuspend,
        bool $canResendInvite,
        bool $failed = false,
        ?WebAdminShellContext $shell = null,
        bool $canTransfer = false
    ): string {
        $editor = $this->editorRow($editor);
        $delegated = $editor['delegated'];
        $title = $delegated ? 'Gestionar acceso' : 'Gestionar editor';
        $target = $this->targetInput($editor['public_id']);
        $displayName = $editor['display_name'] !== null
            && trim($editor['display_name']) !== ''
                ? $editor['display_name']
                : 'Sin nombre indicado';
        $feedback = $this->formError($failed, 'webadmin-user-edit-error');
        $actions = '';

        if ($canReplaceCapabilities) {
            $actions .= '<form method="post" action="'
                . $this->path($basePath, '/users/capabilities') . '">'
                . $this->csrfInput($csrf) . $target
                . $this->capabilityFieldset($capabilities, 'replace', $delegated)
                . '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Guardar capacidades</button>'
                . '</form>';
        }

        $stateActions = '';
        if ($canResendInvite && $editor['status'] === 'invited') {
            $stateActions .= $this->editorStateForm(
                $basePath,
                $csrf,
                $target,
                '/users/invite/resend',
                'Reenviar invitaci&oacute;n',
                'webadminAction--secondary'
            );
        }

        if ($canSuspend && $editor['status'] === 'suspended') {
            $stateActions .= $this->editorStateForm(
                $basePath,
                $csrf,
                $target,
                '/users/resume',
                $delegated ? 'Reactivar acceso' : 'Reactivar editor',
                'webadminAction--primary'
            );
        } elseif ($canSuspend && in_array(
            $editor['status'],
            ['active', 'invited'],
            true
        )) {
            $stateActions .= $this->editorStateForm(
                $basePath,
                $csrf,
                $target,
                '/users/suspend',
                $delegated ? 'Suspender acceso' : 'Suspender editor',
                'webadminAction--danger'
            );
        }

        if ($stateActions !== '') {
            $actions .= '<div class="webadminActionGroup webadminAccount-state">'
                . $stateActions . '</div>';
        }

        if ($canTransfer && $delegated && $editor['status'] === 'active') {
            $actions .= '<details class="webadminTransfer"><summary>Traspasar titularidad</summary>'
                . '<form method="post" action="' . $this->path($basePath, '/users/transfer')
                . '" aria-describedby="webadmin-transfer-description">'
                . $this->csrfInput($csrf) . $target
                . '<p id="webadmin-transfer-description">La cuenta <strong>'
                . $this->escape($editor['email']) . '</strong> pasará a ser titular del sitio. '
                . 'La cuenta titular anterior quedará suspendida y perderá todos sus permisos. '
                . 'Se cerrarán las sesiones de ambas cuentas.</p>'
                . '<label><input type="checkbox" name="confirm" value="transfer" required>'
                . 'Confirmo el cambio de titular y la suspensión de la cuenta anterior.</label>'
                . '<button class="webadminAction webadminAction--danger" type="submit">'
                . 'Confirmar traspaso de titularidad</button></form></details>';
        }
        if ($actions === '') {
            $actions = '<p>No tienes acciones disponibles para este editor.</p>';
        }

        $shell ??= new WebAdminShellContext(
            basePath: $basePath,
            logoutCsrf: null,
            activePath: '/users',
            showUsersLink: true
        );

        return $this->shellRenderer->render(
            $title,
            '<article class="webadminAccount" aria-labelledby="webadmin-user-edit-title">'
            . '<header class="webadminActionGroup">'
            . '<div class="webadminHelpHeading"><h1 id="webadmin-user-edit-title">' . $title . '</h1>'
            . WebAdminContextHelp::steps('¿Qué significa el estado de la cuenta?', [
                'Invitación pendiente. Aún tiene que abrir el enlace del correo y crear su contraseña.',
                'Activo. Ya puede acceder al panel con sus permisos.',
                'Suspendido. No puede entrar hasta que se reactive su cuenta.',
            ]) . '</div>'
            . $this->backToUsers($basePath) . '</header>'
            . $feedback
            . '<dl><div><dt>Nombre</dt><dd>' . $this->escape($displayName)
            . '</dd></div><div><dt>Correo</dt><dd>'
            . $this->escape($editor['email'])
            . '</dd></div><div><dt>Perfil</dt><dd>' . $this->profileLabel($delegated)
            . '</dd></div><div><dt>Estado</dt><dd>'
            . $this->statusLabel($editor['status'])
            . '</dd></div></dl>'
            . $actions . '</article>',
            $shell
        );
    }

    private function invitationHelp(WebAdminShellContext $shell, bool $canChooseProfile, bool $canAssign): string
    {
        $steps = ['Usa el correo de quien va a entrar. Puedes dejar el nombre vacío.'];
        if ($canChooseProfile) {
            $steps[] = 'Elige «Editor» para trabajar en la web. Reserva «Administrador delegado» para quien deba invitar a otras personas.';
            $steps[] = 'Solo el titular del sitio y el equipo de mantenimiento pueden gestionar los accesos delegados.';
        }
        foreach ($shell->moduleNavigation() as $item) {
            if ($item->suffix() === '/schoolpress') {
                $steps[] = 'El acceso al panel ya permite revisar y publicar en el periódico escolar. Para eso basta con la invitación.';
            }
        }
        if ($canAssign) {
            $steps[] = 'Abre cada grupo y marca solo las tareas que va a realizar. Podrás cambiarlas más adelante.';
            $steps[] = '«Consultar editores» permite ver el listado. Solo los administradores pueden invitar a otras personas.';
        } else {
            $steps[] = 'Si necesita permisos adicionales, pídeselos al titular del sitio.';
        }
        $steps[] = 'Revisa el correo antes de enviar. La persona elegirá su propia contraseña.';
        return WebAdminContextHelp::steps('¿Qué permisos elijo?', $steps);
    }

    public function editorOperationCompleted(
        string $basePath,
        bool $showUsersLink = true,
        ?WebAdminShellContext $shell = null
    ): string {
        $returnLink = $showUsersLink
            ? $this->backToUsers($basePath)
            : $this->backToDashboard($basePath);

        $shell ??= new WebAdminShellContext(
            basePath: $basePath,
            logoutCsrf: null,
            activePath: '/users',
            showUsersLink: $showUsersLink
        );

        return $this->shellRenderer->render(
            'Operaci&oacute;n completada',
            '<article aria-labelledby="webadmin-user-operation-title">'
            . '<h1 id="webadmin-user-operation-title">Operaci&oacute;n completada</h1>'
            . '<p role="status" aria-live="polite">La operaci&oacute;n se ha '
            . 'completado correctamente.</p>'
            . $returnLink
            . '</article>',
            $shell
        );
    }

    public function forgotPassword(string $basePath, string $csrf): string
    {
        return $this->authRenderer->forgotPassword($basePath, $csrf);
    }

    public function forgotPasswordSent(string $basePath): string
    {
        return $this->authRenderer->forgotPasswordSent($basePath);
    }

    public function forgotPasswordUnavailable(string $basePath): string
    {
        return $this->authRenderer->forgotPasswordUnavailable($basePath);
    }

    public function credentialAction(
        string $basePath,
        string $purpose,
        string $csrf,
        bool $failed,
        #[\SensitiveParameter] ?string $account = null
    ): string {
        return $this->authRenderer->credentialAction(
            $basePath,
            $purpose,
            $csrf,
            $failed,
            $account
        );
    }

    public function actionUnavailable(string $basePath): string
    {
        return $this->authRenderer->actionUnavailable($basePath);
    }

    /**
     * @param array<string, mixed> $editor
     * @return array{
     *     public_id: string,
     *     email: string,
     *     display_name: ?string,
     *     status: string,
     *     delegated: bool
     * }
     */
    private function editorRow(array $editor): array
    {
        $requiredStrings = ['public_id', 'email', 'status'];
        foreach ($requiredStrings as $key) {
            if (!isset($editor[$key]) || !is_string($editor[$key])) {
                throw new InvalidArgumentException(
                    'Invalid editor presentation row.'
                );
            }
        }

        $displayName = $editor['display_name'] ?? null;
        if ($displayName !== null && !is_string($displayName)) {
            throw new InvalidArgumentException(
                'Invalid editor presentation row.'
            );
        }

        return [
            'public_id' => $editor['public_id'],
            'email' => $editor['email'],
            'display_name' => $displayName,
            'status' => $editor['status'],
            'delegated' => ($editor['delegated'] ?? false) === true,
        ];
    }

    private function profileLabel(bool $delegated): string
    {
        return $delegated ? 'Administrador delegado' : 'Editor';
    }

    /**
     * @param list<array{code: string, label: string, selected: bool}> $capabilities
     */
    private function capabilityFieldset(
        array $capabilities,
        string $idPrefix,
        bool $additional = false
    ): string {
        $groups = [];
        foreach ($capabilities as $index => $capability) {
            if (
                !isset($capability['code'], $capability['label'])
                || !is_string($capability['code'])
                || !is_string($capability['label'])
                || !array_key_exists('selected', $capability)
                || !is_bool($capability['selected'])
            ) {
                throw new InvalidArgumentException(
                    'Invalid capability presentation row.'
                );
            }

            $id = 'webadmin-' . $idPrefix . '-capability-' . $index;
            $parts = explode('.', $capability['code']);
            $group = match ($parts[0] === 'webadmin' ? ($parts[1] ?? '') : $parts[0]) {
                'blog' => 'Blog',
                'commerce' => 'Comercio',
                'calendar' => 'Calendario',
                'forms' => 'Formularios',
                'media' => 'Biblioteca de medios',
                'users' => 'Editores',
                default => 'Otros permisos',
            };
            $groups[$group][] = '<div><input id="' . $id
                . '" name="capabilities[]" type="checkbox" value="'
                . $this->escape($capability['code']) . '"'
                . ($capability['selected'] ? ' checked' : '') . '>'
                . '<label for="' . $id . '">'
                . $this->escape($capability['label']) . '</label></div>';
        }

        $checkboxes = '';
        foreach ($groups as $title => $controls) {
            $checkboxes .= '<details class="webadminPermissions"' . (count($groups) === 1 ? ' open' : '') . '>'
                . '<summary>' . $title . '<span data-webadmin-selected></span></summary>'
                . implode('', $controls) . '</details>';
        }
        if ($checkboxes === '') {
            $checkboxes = '<p>No hay capacidades delegables disponibles.</p>';
        }

        return '<fieldset><legend>' . ($additional ? 'Permisos adicionales' : 'Permisos del editor') . '</legend>'
            . $checkboxes . '</fieldset>';
    }

    private function editorStateForm(
        string $basePath,
        string $csrf,
        string $targetInput,
        string $action,
        string $button,
        string $variant
    ): string {
        if (!in_array($variant, [
            'webadminAction--primary',
            'webadminAction--secondary',
            'webadminAction--danger',
        ], true)) {
            throw new InvalidArgumentException(
                'Invalid WebAdmin action presentation.'
            );
        }

        return '<form method="post" action="'
            . $this->path($basePath, $action) . '">'
            . $this->csrfInput($csrf) . $targetInput
            . '<button class="webadminAction ' . $variant
            . '" type="submit">' . $button . '</button></form>';
    }

    private function targetInput(string $publicId): string
    {
        return '<input type="hidden" name="target" value="'
            . $this->escape($publicId) . '">';
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'invited' => 'Invitaci&oacute;n pendiente',
            'active' => 'Activo',
            'suspended' => 'Suspendido',
            default => 'Estado no disponible',
        };
    }

    private function formError(bool $failed, string $id): string
    {
        if (!$failed) {
            return '';
        }

        return '<p id="' . $id . '" role="alert" aria-live="assertive">'
            . 'No se pudo completar la operaci&oacute;n. Revisa los datos e '
            . 'int&eacute;ntalo de nuevo.</p>';
    }

    private function backToUsers(string $basePath): string
    {
        return '<a data-webadmin-dialog-close class="webadminAction webadminAction--secondary" href="'
            . $this->path($basePath, '/users')
            . '"><span aria-hidden="true">&larr;</span>Volver al listado</a>';
    }

    private function backToDashboard(string $basePath): string
    {
        return '<a class="webadminAction webadminAction--secondary" href="'
            . $this->path($basePath, '')
            . '"><span aria-hidden="true">&larr;</span>Volver al resumen</a>';
    }

    /** @param array<string, string> $query */
    private function pathWithQuery(
        string $basePath,
        string $suffix,
        array $query
    ): string {
        $encoded = http_build_query(
            $query,
            '',
            '&',
            PHP_QUERY_RFC3986
        );

        return $this->escape(
            rtrim($basePath, '/') . $suffix . '?' . $encoded
        );
    }

    private function path(string $basePath, string $suffix): string
    {
        $path = rtrim($basePath, '/') . $suffix;

        return $this->escape($path === '' ? '/' : $path);
    }

    private function csrfInput(string $csrf): string
    {
        return '<input type="hidden" name="csrf" value="'
            . $this->escape($csrf) . '">';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}
