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
        return $this->shellRenderer->render(WebAdminUi::text('Gestión web', 'Webgunearen kudeaketa'),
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
        $title = WebAdminUi::text('Mi perfil', 'Nire profila');
        $notice = $updated
            ? '<p role="status">' . WebAdminUi::text('Perfil actualizado.', 'Profila eguneratu da.') . '</p>' : '';
        $help = WebAdminContextHelp::steps(WebAdminUi::text('Cómo se usa tu perfil', 'Zertarako da profila?'), [
            WebAdminUi::text(
                'El nombre visible es tu firma. Aparece junto a tu función en los artículos que llevan tu firma. Puedes usar un alias.',
                'Ageriko izena eta zure eginkizuna zuk sinatutako artikuluetan agertzen dira. Ezizen bat erabil dezakezu.'
            ),
            WebAdminUi::text(
                'La zona horaria determina cómo ves las fechas en el panel. Para la hora peninsular escribe Europe/Madrid. Deja el campo en blanco para usar UTC.',
                'Ordu-eremuaren arabera ikusiko dituzu datak panelean. Hemengo ordua ikusteko, idatzi Europe/Madrid. Utzi hutsik UTC erabiltzeko.'
            ),
        ]);
        return $this->shellRenderer->render(
            $title,
            '<article class="webadminAccount webadminAccount--profile" aria-labelledby="webadmin-profile-title">'
            . '<div class="webadminHelpHeading"><h1 id="webadmin-profile-title">' . $title . '</h1>'
            . $help . '</div>' . $notice
            . '<form method="post" action="'
            . $this->path($basePath, '/profile') . '">'
            . $this->csrfInput($csrf)
            . '<input type="hidden" name="lock_version" value="'
            . $profile->lockVersion() . '">'
            . '<div><label for="webadmin-profile-name">' . WebAdminUi::text('Nombre visible', 'Ageriko izena') . '</label>'
            . '<input id="webadmin-profile-name" name="display_name" '
            . 'type="text" maxlength="120" value="'
            . $this->escape($profile->displayName() ?? '') . '"></div>'
            . '<div><label for="webadmin-profile-zone">' . WebAdminUi::text('Zona horaria', 'Ordu-eremua') . '</label>'
            . '<input id="webadmin-profile-zone" name="time_zone" type="text" '
            . 'maxlength="64" autocapitalize="none" spellcheck="false" '
            . 'aria-describedby="webadmin-profile-zone-help" '
            . 'data-webadmin-profile-time-zone value="'
            . ($profile->timeZoneConfigured()
                ? $this->escape($profile->timeZone()->value()) : '')
            . '" placeholder="Europe/Madrid"><small class="webadminShell-visuallyHidden" id="webadmin-profile-zone-help">'
            . WebAdminUi::text('Zona IANA. El valor predeterminado es UTC.', 'IANA eremua. UTC da lehenetsitako balioa.') . '</small>'
            . '<span role="status" aria-live="polite" hidden '
            . 'data-webadmin-profile-time-zone-status></span></div>'
            . '<div class="webadminActionGroup">'
            . '<button class="webadminAction webadminAction--primary" '
            . 'type="submit">' . WebAdminUi::text('Guardar perfil', 'Profila gorde') . '</button>'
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
                    : WebAdminUi::text('Sin nombre indicado', 'Izenik gabe');
            $editUrl = $this->pathWithQuery(
                $basePath,
                '/users/edit',
                ['user' => $editor['public_id']]
            );

            $manage = $this->manageLabel($editor['delegated']);
            $rows .= '<tr><th scope="row">'
                . $this->escape($displayName) . '</th><td>'
                . $this->escape($editor['email']) . '</td><td>'
                . $this->profileLabel($editor['delegated']) . '</td><td>'
                . $this->statusLabel($editor['status'])
                . '</td><td><a class="webadminAction webadminAction--secondary webadminAction--compact" '
                . 'aria-label="' . $manage . ' ' . $this->escape($editor['email']) . '" href="' . $editUrl
                . '">' . $manage . '</a></td></tr>';
        }

        $title = WebAdminUi::text('Equipo del panel', 'Paneleko taldea');
        $caption = $canChooseProfile
            ? WebAdminUi::text('Personas invitadas al panel', 'Panelera gonbidatutako pertsonak')
            : WebAdminUi::text('Listado de editores', 'Editoreen zerrenda');
        $invite = $this->inviteLabel($canChooseProfile);
        $listing = $rows === ''
            ? '<section aria-label="' . $caption . '"><p>' . ($canChooseProfile
                ? WebAdminUi::text('No hay cuentas para mostrar.', 'Ez dago konturik erakusteko.')
                : WebAdminUi::text('No hay editores para mostrar.', 'Ez dago editorerik erakusteko.')) . '</p></section>'
            : '<table class="webadminEditors"><caption>' . $caption . '</caption><thead><tr>'
                . '<th scope="col">' . WebAdminUi::text('Nombre', 'Izena') . '</th>'
                . '<th scope="col">' . WebAdminUi::text('Correo', 'Helbide elektronikoa') . '</th>'
                . '<th scope="col">' . WebAdminUi::text('Perfil', 'Profila') . '</th>'
                . '<th scope="col">' . WebAdminUi::text('Estado', 'Egoera') . '</th>'
                . '<th scope="col">' . WebAdminUi::text('Acciones', 'Ekintzak') . '</th>'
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
                . '">' . WebAdminUi::text('Ver m&aacute;s', 'Ikusi gehiago') . '<span aria-hidden="true">&rarr;</span></a>'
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
            . ($canInvite ? WebAdminContextHelp::steps(WebAdminUi::text('¿Cómo doy acceso al panel?', 'Nola eman dezaket panelera sartzeko baimena?'), [
                WebAdminUi::text('Pulsa «' . $invite . '» y escribe el correo de la persona que va a entrar.',
                    'Sakatu «' . $invite . '» eta idatzi gonbidatu nahi duzun pertsonaren helbide elektronikoa.'),
                $canChooseProfile
                    ? WebAdminUi::text('Elige el perfil. Un administrador delegado también puede invitar a otras personas.',
                        'Aukeratu profila. Administratzaile eskuordeak beste pertsona batzuk ere gonbida ditzake.')
                    : WebAdminUi::text('Elige los permisos que necesita y pulsa «Enviar invitación».',
                        'Aukeratu behar dituen baimenak eta sakatu «Bidali gonbidapena».'),
                WebAdminUi::text('La persona recibe un enlace para crear su contraseña.', 'Gonbidatuak pasahitza sortzeko esteka jasoko du.'),
                WebAdminUi::text('Consulta el estado de cada invitación en el listado.', 'Ikusi gonbidapen bakoitzaren egoera zerrendan.'),
            ]) : WebAdminContextHelp::steps(WebAdminUi::text('¿Qué puedo consultar aquí?', 'Zer ikus dezaket hemen?'), [
                WebAdminUi::text('Busca el correo del editor y comprueba su estado.', 'Bilatu editorearen helbide elektronikoa eta egiaztatu kontuaren egoera.'),
                WebAdminUi::text('Para dar de alta a otra persona, pide a un administrador que la invite.', 'Beste pertsona bati alta emateko, eskatu administratzaile bati gonbidatzeko.'),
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

        $title = $this->inviteLabel($canChooseProfile);
        $profile = $canChooseProfile
            ? '<div class="webadminInviteProfile"><label for="webadmin-user-profile">' . WebAdminUi::text('Perfil', 'Profila') . '</label>'
                . '<select id="webadmin-user-profile" name="profile" aria-describedby="webadmin-profile-help">'
                . '<option value="editor">' . $this->profileLabel(false) . '</option>'
                . '<option value="delegated_admin"' . ($selectedProfile === 'delegated_admin' ? ' selected' : '')
                . '>' . $this->profileLabel(true) . '</option></select>'
                . '<small id="webadmin-profile-help">' . WebAdminUi::text(
                    'El administrador delegado puede invitar a más editores y administradores delegados.',
                    'Administratzaile eskuordeak beste editore eta administratzaile eskuorde batzuk gonbida ditzake.'
                ) . '</small></div>'
            : '';
        $canAssign = !$canChooseProfile || $capabilities !== [];
        return $this->shellRenderer->render(
            $title,
            '<article class="webadminAccount" data-webadmin-dialog-content aria-labelledby="webadmin-user-invite-title">'
            . '<div class="webadminHelpHeading"><h1 id="webadmin-user-invite-title">' . $title . '</h1>'
            . $this->invitationHelp($shell, $canChooseProfile, $canAssign) . '</div>'
            . '<p id="webadmin-user-invite-description">' . WebAdminUi::text(
                'La persona recibirá un enlace para crear su contraseña.', 'Gonbidatuak pasahitza sortzeko esteka jasoko du.'
            ) . '</p>'
            . $feedback
            . '<form method="post" action="'
            . $this->path($basePath, '/users/invite')
            . '" aria-describedby="webadmin-user-invite-description'
            . ($failed ? ' webadmin-user-invite-error' : '') . '">'
            . $this->csrfInput($csrf)
            . '<div class="webadminAccount-fields">'
            . '<div><label for="webadmin-user-email">' . WebAdminUi::text('Correo electr&oacute;nico', 'Helbide elektronikoa') . '</label>'
            . '<input id="webadmin-user-email" name="email" type="email" '
            . 'autocomplete="off" autocapitalize="none" spellcheck="false" '
            . 'maxlength="254" required></div>'
            . '<div><label for="webadmin-user-display-name">' . WebAdminUi::text('Nombre visible (opcional)', 'Ageriko izena (aukerakoa)') . '</label>'
            . '<input id="webadmin-user-display-name" name="display_name" '
            . 'type="text" autocomplete="off" maxlength="120"></div></div>'
            . $profile
            . ($canAssign ? $this->capabilityFieldset($capabilities, 'invite', $canChooseProfile) : '')
            . '<div class="webadminActionGroup">'
            . '<button class="webadminAction webadminAction--primary" '
            . 'type="submit">' . WebAdminUi::text('Enviar invitaci&oacute;n', 'Bidali gonbidapena') . '</button>'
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
        bool $canTransfer = false,
        #[\SensitiveParameter] ?string $deleteToken = null,
        int $mediaCount = 0
    ): string {
        $editor = $this->editorRow($editor);
        $delegated = $editor['delegated'];
        $title = $this->manageLabel($delegated);
        $target = $this->targetInput($editor['public_id']);
        $displayName = $editor['display_name'] !== null
            && trim($editor['display_name']) !== ''
                ? $editor['display_name']
                : WebAdminUi::text('Sin nombre indicado', 'Izenik gabe');
        $feedback = $this->formError($failed, 'webadmin-user-edit-error');
        $actions = '';

        if ($canReplaceCapabilities) {
            $actions .= '<form method="post" action="'
                . $this->path($basePath, '/users/capabilities') . '">'
                . $this->csrfInput($csrf) . $target
                . $this->capabilityFieldset($capabilities, 'replace', $delegated)
                . '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">' . WebAdminUi::text('Guardar capacidades', 'Gorde baimenak') . '</button>'
                . '</form>';
        }

        $stateActions = '';
        if ($canResendInvite && $editor['status'] === 'invited') {
            $stateActions .= $this->editorStateForm(
                $basePath,
                $csrf,
                $target,
                '/users/invite/resend',
                WebAdminUi::text('Reenviar invitaci&oacute;n', 'Bidali berriro gonbidapena'),
                'webadminAction--secondary'
            );
        }

        if ($canSuspend && $editor['status'] === 'suspended') {
            $stateActions .= $this->editorStateForm(
                $basePath,
                $csrf,
                $target,
                '/users/resume',
                $delegated ? WebAdminUi::text('Reactivar acceso', 'Gaitu sarbidea berriro') : WebAdminUi::text('Reactivar editor', 'Gaitu editorea berriro'),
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
                $delegated ? WebAdminUi::text('Suspender acceso', 'Eten sarbidea') : WebAdminUi::text('Suspender editor', 'Eten editorearen kontua'),
                'webadminAction--danger'
            );
        }

        if ($stateActions !== '') {
            $actions .= '<div class="webadminActionGroup webadminAccount-state">'
                . $stateActions . '</div>';
        }

        if ($deleteToken !== null && $canReplaceCapabilities && $editor['status'] === 'suspended') {
            $actions .= '<details class="webadminTransfer"><summary>' . WebAdminUi::text(
                'Eliminar cuenta definitivamente', 'Ezabatu kontua behin betiko'
            ) . '</summary><form method="post" action="' . $this->path($basePath, '/users/delete')
                . '" aria-describedby="webadmin-delete-description">'
                . $this->csrfInput($csrf) . $target
                . '<input type="hidden" name="delete_token" value="' . $this->escape($deleteToken) . '">'
                . '<p id="webadmin-delete-description">' . WebAdminUi::text(
                    'La suspensión se puede revertir. Si eliminas la cuenta de ', 'Etendako kontua berriro gaitu dezakezu. '
                ) . '<strong>' . $this->escape($editor['email']) . '</strong>' . WebAdminUi::text(
                    ', se borrarán su perfil y sus permisos. Para volver a entrar necesitará una nueva invitación. Se conservarán las publicaciones y el historial de actividad.',
                    ' kontua ezabatuz gero, profila eta baimenak galduko ditu. Berriro sartzeko, beste gonbidapen bat beharko du. Argitalpenak eta jarduera-historia gordeko dira.'
                ) . '</p>'
                . ($mediaCount > 0 ? '<p>' . sprintf(WebAdminUi::text(
                    'Archivos de Media que pasarán a tu cargo: %d. Seguirán en la biblioteca con sus enlaces y se conservará el registro de quién los subió.',
                    'Zure ardurapean geratuko diren fitxategiak: %d. Liburutegian jarraituko dute, estekak aldatu gabe. Nork igo zituen ere jasota geratuko da.'
                ), $mediaCount) . '</p>' : '')
                . '<label><input type="checkbox" name="confirm" value="delete" required>'
                . WebAdminUi::text('Entiendo que no podré recuperar esta cuenta.', 'Badakit ezingo dudala kontu hau berreskuratu.')
                . '</label><button class="webadminAction webadminAction--danger" type="submit">'
                . WebAdminUi::text('Eliminar cuenta', 'Ezabatu kontua') . '</button></form></details>';
        }

        if ($canTransfer && $delegated && $editor['status'] === 'active') {
            $actions .= '<details class="webadminTransfer"><summary>' . WebAdminUi::text('Traspasar titularidad', 'Aldatu titularra') . '</summary>'
                . '<form method="post" action="' . $this->path($basePath, '/users/transfer')
                . '" aria-describedby="webadmin-transfer-description">'
                . $this->csrfInput($csrf) . $target
                . '<p id="webadmin-transfer-description">' . WebAdminUi::text('La cuenta ', '') . '<strong>'
                . $this->escape($editor['email']) . '</strong>' . WebAdminUi::text(
                    ' pasará a ser titular del sitio. La cuenta titular anterior quedará suspendida y perderá todos sus permisos. Se cerrarán las sesiones de ambas cuentas.',
                    ' kontua izango da webgunearen titular berria. Aurreko titularraren kontua eten egingo da eta baimen guztiak galduko ditu. Bi kontuetako saio guztiak itxiko dira.'
                ) . '</p>'
                . '<label><input type="checkbox" name="confirm" value="transfer" required>'
                . WebAdminUi::text('Confirmo el cambio de titular y la suspensión de la cuenta anterior.',
                    'Titularra aldatzea eta aurreko kontua etetea berresten dut.') . '</label>'
                . '<button class="webadminAction webadminAction--danger" type="submit">'
                . WebAdminUi::text('Confirmar traspaso de titularidad', 'Berretsi titular aldaketa') . '</button></form></details>';
        }
        if ($actions === '') {
            $actions = '<p>' . WebAdminUi::text('No tienes acciones disponibles para este editor.', 'Ezin duzu kontu honetan aldaketarik egin.') . '</p>';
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
            . WebAdminContextHelp::steps(WebAdminUi::text('¿Qué significa el estado de la cuenta?', 'Zer esan nahi du kontuaren egoerak?'), [
                WebAdminUi::text('Invitación pendiente. Aún tiene que abrir el enlace del correo y crear su contraseña.',
                    'Gonbidapena onartu gabe. Postaz jasotako esteka ireki eta pasahitza sortu behar du oraindik.'),
                WebAdminUi::text('Activo. Ya puede acceder al panel con sus permisos.', 'Aktiboa. Dagoeneko sar daiteke panelean, dituen baimenekin.'),
                WebAdminUi::text('Suspendido. No puede entrar hasta que se reactive su cuenta.', 'Etenda. Ezin da sartu kontua berriro gaitu arte.'),
            ]) . '</div>'
            . $this->backToUsers($basePath) . '</header>'
            . $feedback
            . '<dl><div><dt>' . WebAdminUi::text('Nombre', 'Izena') . '</dt><dd>' . $this->escape($displayName)
            . '</dd></div><div><dt>' . WebAdminUi::text('Correo', 'Helbide elektronikoa') . '</dt><dd>'
            . $this->escape($editor['email'])
            . '</dd></div><div><dt>' . WebAdminUi::text('Perfil', 'Profila') . '</dt><dd>' . $this->profileLabel($delegated)
            . '</dd></div><div><dt>' . WebAdminUi::text('Estado', 'Egoera') . '</dt><dd>'
            . $this->statusLabel($editor['status'])
            . '</dd></div></dl>'
            . $actions . '</article>',
            $shell
        );
    }

    private function invitationHelp(WebAdminShellContext $shell, bool $canChooseProfile, bool $canAssign): string
    {
        $steps = [WebAdminUi::text('Usa el correo de quien va a entrar. Puedes dejar el nombre vacío.',
            'Idatzi sartuko den pertsonaren helbide elektronikoa. Izena hutsik utz dezakezu.')];
        if ($canChooseProfile) {
            $steps[] = WebAdminUi::text('Elige «Editor» para trabajar en la web. Reserva «Administrador delegado» para quien deba invitar a otras personas.',
                'Webgunean lan egiteko, aukeratu «Editorea». Beste pertsona batzuk gonbidatu behar baditu, aukeratu «Administratzaile eskuordea».');
            $steps[] = WebAdminUi::text('Solo el titular del sitio y el equipo de mantenimiento pueden gestionar los accesos delegados.',
                'Webgunearen titularrak eta mantentze-taldeak bakarrik kudea ditzakete administratzaile eskuordeen kontuak.');
        }
        foreach ($shell->moduleNavigation() as $item) {
            if ($item->suffix() === '/schoolpress') {
                $steps[] = WebAdminUi::text('El acceso al panel ya permite revisar y publicar en el periódico escolar. Para eso basta con la invitación.',
                    'Panelera sartzeko gonbidapena nahikoa da eskolako egunkaria berrikusi eta argitaratzeko.');
            }
        }
        if ($canAssign) {
            $steps[] = WebAdminUi::text('Abre cada grupo y marca solo las tareas que va a realizar. Podrás cambiarlas más adelante.',
                'Ireki talde bakoitza eta markatu egingo dituen lanak bakarrik. Gero ere alda ditzakezu.');
            $steps[] = WebAdminUi::text('«Consultar editores» permite ver el listado. Solo los administradores pueden invitar a otras personas.',
                '«Ikusi editoreak» baimenarekin zerrenda ikus daiteke. Administratzaileek bakarrik gonbida ditzakete beste pertsona batzuk.');
        } else {
            $steps[] = WebAdminUi::text('Si necesita permisos adicionales, pídeselos al titular del sitio.',
                'Baimen gehiago behar baditu, eskatu webgunearen titularrari.');
        }
        $steps[] = WebAdminUi::text('Revisa el correo antes de enviar. La persona elegirá su propia contraseña.',
            'Egiaztatu helbidea gonbidapena bidali aurretik. Gonbidatuak berak aukeratuko du pasahitza.');
        return WebAdminContextHelp::steps(WebAdminUi::text('¿Qué permisos elijo?', 'Zer baimen aukeratu behar ditut?'), $steps);
    }

    public function editorDeletionBlocked(string $basePath, WebAdminShellContext $shell, bool $referenced): string
    {
        $title = WebAdminUi::text('No se ha eliminado la cuenta', 'Ez da kontua ezabatu');
        $reason = $referenced ? WebAdminUi::text(
            'Hay archivos o registros vinculados a esta cuenta. Se mantendrá suspendida para conservarlos.',
            'Kontu honi lotutako fitxategiak edo erregistroak daude. Horiek gordetzeko, kontuak etenda jarraituko du.'
        ) : WebAdminUi::text(
            'La confirmación ya no es válida. Abre de nuevo la ficha y comprueba el estado de la cuenta.',
            'Berrespena ez da baliozkoa. Ireki berriro fitxa eta egiaztatu kontuaren egoera.'
        );

        return $this->shellRenderer->render(
            $title,
            '<article><h1>' . $title . '</h1><p role="alert">' . $reason . '</p>'
                . $this->backToUsers($basePath) . '</article>',
            $shell
        );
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

        $title = WebAdminUi::text('Operaci&oacute;n completada', 'Eragiketa amaitu da');
        return $this->shellRenderer->render(
            $title,
            '<article aria-labelledby="webadmin-user-operation-title">'
            . '<h1 id="webadmin-user-operation-title">' . $title . '</h1>'
            . '<p role="status" aria-live="polite">' . WebAdminUi::text(
                'La operaci&oacute;n se ha completado correctamente.', 'Eragiketa behar bezala amaitu da.'
            ) . '</p>'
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
        return $delegated ? WebAdminUi::text('Administrador delegado', 'Administratzaile eskuordea') : WebAdminUi::text('Editor', 'Editorea');
    }

    private function manageLabel(bool $delegated): string
    {
        return $delegated ? WebAdminUi::text('Gestionar acceso', 'Kudeatu sarbidea') : WebAdminUi::text('Gestionar editor', 'Kudeatu editorea');
    }

    private function inviteLabel(bool $canChooseProfile): string
    {
        return $canChooseProfile ? WebAdminUi::text('Invitar al panel', 'Gonbidatu panelera') : WebAdminUi::text('Invitar editor', 'Gonbidatu editorea');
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
                'blog' => WebAdminUi::text('Blog', 'Bloga'),
                'commerce' => WebAdminUi::text('Comercio', 'Denda'),
                'calendar' => WebAdminUi::text('Calendario', 'Egutegia'),
                'forms' => WebAdminUi::text('Formularios', 'Inprimakiak'),
                'media' => WebAdminUi::text('Biblioteca de medios', 'Multimedia-liburutegia'),
                'users' => WebAdminUi::text('Editores', 'Editoreak'),
                default => WebAdminUi::text('Otros permisos', 'Beste baimen batzuk'),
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
            $checkboxes = '<p>' . WebAdminUi::text('No hay capacidades delegables disponibles.', 'Ez dago eskuordetu daitekeen baimenik.') . '</p>';
        }

        return '<fieldset><legend>' . ($additional ? WebAdminUi::text('Permisos adicionales', 'Baimen gehigarriak')
            : WebAdminUi::text('Permisos del editor', 'Editorearen baimenak')) . '</legend>'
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
            'invited' => WebAdminUi::text('Invitaci&oacute;n pendiente', 'Gonbidapena onartu gabe'),
            'active' => WebAdminUi::text('Activo', 'Aktiboa'),
            'suspended' => WebAdminUi::text('Suspendido', 'Etenda'),
            default => WebAdminUi::text('Estado no disponible', 'Egoera ez dago erabilgarri'),
        };
    }

    private function formError(bool $failed, string $id): string
    {
        if (!$failed) {
            return '';
        }

        return '<p id="' . $id . '" role="alert" aria-live="assertive">'
            . WebAdminUi::text('No se pudo completar la operaci&oacute;n. Revisa los datos e int&eacute;ntalo de nuevo.',
                'Ezin izan da eragiketa osatu. Egiaztatu datuak eta saiatu berriro.') . '</p>';
    }

    private function backToUsers(string $basePath): string
    {
        return '<a data-webadmin-dialog-close class="webadminAction webadminAction--secondary" href="'
            . $this->path($basePath, '/users')
            . '"><span aria-hidden="true">&larr;</span>' . WebAdminUi::text('Volver al listado', 'Itzuli zerrendara') . '</a>';
    }

    private function backToDashboard(string $basePath): string
    {
        return '<a class="webadminAction webadminAction--secondary" href="'
            . $this->path($basePath, '')
            . '"><span aria-hidden="true">&larr;</span>' . WebAdminUi::text('Volver al resumen', 'Laburpenera itzuli') . '</a>';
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
