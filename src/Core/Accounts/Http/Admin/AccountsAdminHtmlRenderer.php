<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
final class AccountsAdminHtmlRenderer
{
    public function __construct(private readonly WebAdminShellRenderer $shell = new WebAdminShellRenderer()) {}
    public function index(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $items, int $total, int $page, int $perPage, string $search, string $status, array $input = [], string $message = '', bool $deleted = false, ?array $directory = null, string $category = ''): string
    {
        $base = $runtime->basePath();
        $track = $runtime->tracksActivation();
        $searchLabel = $track ? WebAdminUi::text(
            'Buscar por alias, nombre o correo',
            'Bilatu ezizenaren, izenaren edo helbide elektronikoaren arabera'
        ) : WebAdminUi::text(
            'Buscar por nombre o correo',
            'Bilatu izenaren edo helbide elektronikoaren arabera'
        );
        $invite = $this->invitation($runtime, $actor, $input, message: $message);
        $filtered = $search !== '' || $status !== '' || $category !== '';
        $labels = $directory['labels'] ?? [];
        if ($category !== '' && !isset($labels[$category])) $labels[$category] = WebAdminUi::text('Categoría sin cuentas', 'Konturik gabeko kategoria');
        $html = $this->heading($base, WebAdminUi::text('Usuarios web', 'Webguneko erabiltzaileak'))
            . ($deleted ? $this->feedback(WebAdminUi::text('Cuenta web eliminada.', 'Webguneko kontua ezabatu da.'), true) : '')
            . '<div class="accountsAdmin-layout' . ($invite === '' ? ' accountsAdmin-layout--single' : '') . '">'
            . $invite . '<section class="accountsAdmin-directory" aria-labelledby="accounts-list">'
            . '<div class="accountsAdmin-bar"><h2 id="accounts-list" tabindex="-1">' . WebAdminUi::text('Cuentas', 'Kontuak') . '</h2>'
            . (isset($directory['catalog_revision']) ? $this->catalog($runtime, $actor, $directory, $items) : '')
            . '<span class="accountsAdmin-count" role="status">' . $total
            . ($total === 1 ? WebAdminUi::text(' cuenta encontrada', ' kontu aurkitu da') : WebAdminUi::text(' cuentas encontradas', ' kontu aurkitu dira'))
            . '</span></div>'
            . '<form class="accountsAdmin-search' . ($labels ? ' accountsAdmin-byCategory' : '') . '" action="' . $this->e($base) . '" method="get" role="search">'
            . '<label><span class="webadminShell-visuallyHidden">' . $searchLabel
            . '</span><input type="search" name="q" maxlength="200" placeholder="'
            . ($track ? WebAdminUi::text('Alias, nombre o correo', 'Ezizena, izena edo helbide elektronikoa') : WebAdminUi::text('Nombre o correo', 'Izena edo helbide elektronikoa'))
            . '" value="' . $this->e($search) . '"></label>'
            . '<label><span class="webadminShell-visuallyHidden">' . WebAdminUi::text('Estado', 'Egoera') . '</span><select name="status">';
        foreach (['' => WebAdminUi::text('Todos los estados', 'Egoera guztiak'), 'active' => WebAdminUi::text('Activo', 'Aktibo'), 'pending' => WebAdminUi::text('Pendiente de activación', 'Aktibatzeko zain'), 'suspended' => WebAdminUi::text('Suspendido', 'Etenda')] as $value => $label) {
            $html .= '<option value="' . $value . '"' . ($value === $status ? ' selected' : '') . '>' . $label . '</option>';
        }
        $html .= '</select></label>';
        if ($labels) {
            $html .= '<label><span class="webadminShell-visuallyHidden">' . WebAdminUi::text('Categoría de distribución', 'Banaketa-kategoria') . '</span>'
                . '<select name="category"><option value="">' . WebAdminUi::text('Todas las categorías', 'Kategoria guztiak') . '</option>';
            foreach ($labels as $key => $label) {
                $html .= '<option value="' . $this->e($key) . '"' . ($key === $category ? ' selected' : '') . '>' . $this->e($label) . '</option>';
            }
            $html .= '</select></label>';
        }
        $html .= '<button class="webadminAction" type="submit">' . $this->icon('search') . WebAdminUi::text('Buscar', 'Bilatu') . '</button></form>';
        if ($filtered) $html .= '<a class="accountsAdmin-textLink" href="' . $this->e($base) . '">'
            . WebAdminUi::text('Limpiar filtros', 'Iragazkiak garbitu') . '</a>';
        if ($items === []) {
            $html .= '<p class="accountsAdmin-empty">'
                . ($filtered ? WebAdminUi::text(
                    'No hay cuentas para estos filtros.',
                    'Ez dago iragazki hauekin bat datorren konturik.'
                ) : WebAdminUi::text('No hay cuentas todavía.', 'Oraindik ez dago konturik.'))
                . '</p>';
        } else {
            $html .= '<div class="accountsAdmin-tableScroll" role="region" aria-label="'
                . WebAdminUi::text('Cuentas web', 'Webguneko kontuak') . '" tabindex="0"><table><thead><tr><th scope="col">'
                . WebAdminUi::text('Cuenta', 'Kontua') . '</th><th scope="col">' . WebAdminUi::text('Estado', 'Egoera') . '</th>'
                . ($track ? '<th scope="col">' . WebAdminUi::text('Activación y acceso', 'Aktibazioa eta sarbidea')
                . '</th>' : '<th scope="col">' . WebAdminUi::text('Roles', 'Rolak') . '</th>')
                . '<th scope="col"><span class="webadminShell-visuallyHidden">' . WebAdminUi::text('Gestión', 'Kudeaketa') . '</span></th></tr></thead><tbody>';
            foreach ($items as $item) {
                $alias = $track ? ($item['admin_alias'] ?? '') : '';
                $name = $item['display_name'] ?: $alias;
                $url = $this->e($base . '/user?' . http_build_query(['id' => $item['id']]));
                $assigned = $directory['accounts'][$item['id']]['selected'] ?? [];
                $groups = implode(' · ', array_intersect_key($labels, array_flip($assigned)));
                $html .= '<tr><td class="accountsAdmin-person">'
                    . ($name !== '' ? '<strong>' . $this->e($name) . '</strong>' : '')
                    . '<span>' . $this->e($item['email']) . '</span>'
                    . ($alias !== '' && $name !== $alias ? '<small>' . WebAdminUi::text('Alias · ', 'Ezizena · ') . $this->e($alias) . '</small>' : '')
                    . ($track && $item['roles'] ? '<small>' . WebAdminUi::text('Roles · ', 'Rolak · ') . $this->e(implode(', ', $item['roles'])) . '</small>' : '')
                    . ($directory === null ? '' : '<a class="accountsAdmin-categoryLink" data-group-account="' . $this->e($item['id']) . '" href="' . $url . '#accounts-categories">'
                        . '<span class="webadminShell-visuallyHidden">' . WebAdminUi::text('Editar categorías de ', 'Kategoriak editatu · ')
                        . $this->e($item['email']) . ' </span>'
                        . ($groups === '' ? WebAdminUi::text('Añadir categoría', 'Kategoria gehitu') : $this->e($groups)) . '</a>')
                    . '</td><td>' . $this->badge($item['status']) . '</td><td>'
                    . ($track ? $this->activity($runtime, $item) : $this->e(implode(', ', $item['roles']) ?: WebAdminUi::text('Sin roles', 'Rolik gabe')))
                    . '</td><td><a class="accountsAdmin-manage" href="' . $url . '">' . WebAdminUi::text('Gestionar', 'Kudeatu')
                    . '<span class="webadminShell-visuallyHidden"> ' . $this->e($item['email']) . '</span>' . $this->icon('next')
                    . '</a></td></tr>';
            }
            $html .= '</tbody></table></div>';
        }
        if ($page > 1 || $page * $perPage < $total) {
            $html .= '<nav class="accountsAdmin-pagination" aria-label="' . WebAdminUi::text('Páginas de usuarios', 'Erabiltzaileen orriak') . '">';
            foreach ([-1 => WebAdminUi::text('Anterior', 'Aurrekoa'), 0 => WebAdminUi::text('Página ' . $page, $page
                . '. orria'), 1 => WebAdminUi::text('Siguiente', 'Hurrengoa')] as $step => $label) {
                if ($step === 0) $html .= '<span>' . $label . '</span>';
                elseif ($step === -1 ? $page > 1 : $page * $perPage < $total) {
                    $html .= '<a href="' . $this->e($base . '?' . http_build_query(['q' => $search, 'status' => $status, 'page' => $page + $step, 'category' => $category ?: null])) . '">' . $label . '</a>';
                }
            }
            $html .= '</nav>';
        }
        return $this->document($runtime, $actor, WebAdminUi::text('Usuarios web', 'Webguneko erabiltzaileak'), $html . '</section></div>');
    }

    public function invited(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $account): string
    {
        $base = $runtime->basePath();
        $html = $this->heading($base, WebAdminUi::text('Usuarios web', 'Webguneko erabiltzaileak'))
            . '<section class="accountsAdmin-receipt" aria-labelledby="accounts-sent">'
            . '<span class="accountsAdmin-seal">' . $this->icon('done') . '</span>'
            . '<h2 id="accounts-sent">' . WebAdminUi::text('Invitación enviada', 'Gonbidapena bidali da') . '</h2>'
            . '<p>' . WebAdminUi::text('Se ha enviado un enlace de activación a', 'Aktibazio-esteka helbide honetara bidali da')
            . '<br><strong>' . $this->e($account['email']) . '</strong></p>'
            . '<p>'
            . WebAdminUi::text(
                'Si ya tenía otra invitación, solo funciona el último enlace.',
                'Aurretik beste gonbidapen bat bazegoen, azken estekak bakarrik funtzionatuko du.'
            )
            . '</p>'
            . '<div class="webadminActionGroup">'
            . '<a class="webadminAction webadminAction--primary" href="' . $this->e($base) . '#accounts-invite">' . $this->icon('add')
            . WebAdminUi::text('Invitar a otra persona', 'Beste pertsona bat gonbidatu') . '</a>'
            . '<a class="webadminAction" href="' . $this->e($base) . '#accounts-list">'
            . WebAdminUi::text('Ver todas las cuentas', 'Kontu guztiak ikusi') . '</a></div>'
            . '<a class="accountsAdmin-textLink" href="' . $this->e($base . '/user?' . http_build_query(['id' => $account['id']])) . '">'
            . WebAdminUi::text('Gestionar esta cuenta', 'Kontu hau kudeatu') . $this->icon('next') . '</a></section>';
        return $this->document($runtime, $actor, WebAdminUi::text('Invitación enviada', 'Gonbidapena bidali da'), $html);
    }
    public function user(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $account, array $state, array $roles, array $input = [], string $message = '', bool $success = false, bool $canSuspend = false, bool $conflict = false): string
    {
        $base = $runtime->basePath(); $id = $account['id'];
        $version = (string)($input['version'] ?? $state['version']);
        $selected = $input['roles'] ?? $state['roles'];
        $direct = $input['permissions'] ?? $state['direct_permissions'];
        $alias = $account['admin_alias'] ?? '';
        $html = $this->heading($base, WebAdminUi::text('Gestionar cuenta web', 'Webguneko kontua kudeatu'))
            . '<div class="accountsAdmin-detail">'
            . '<a class="accountsAdmin-textLink" href="' . $this->e($base) . '#accounts-list">' . $this->icon('back')
            . WebAdminUi::text('Volver a las cuentas', 'Kontuetara itzuli') . '</a>'
            . $this->feedback($message, $success, $conflict ? $base . '/user?' . http_build_query(['id' => $id]) : null)
            . '<section class="accountsAdmin-summary"><div class="accountsAdmin-bar"><h2>' . $this->e($account['display_name'] ?: $account['email']) . '</h2>'
            . $this->badge($account['status']) . '</div>'
            . ($account['display_name'] ? '<p>' . $this->e($account['email']) . '</p>' : '');
        if ($runtime->tracksActivation()) {
            $html .= '<details class="accountsAdmin-aliasEdit"' . (isset($input['admin_alias']) ? ' open' : '') . '>'
                . '<summary>' . $this->icon('edit') . ($alias !== '' ? WebAdminUi::text('Alias interno · ', 'Barneko ezizena · ')
                . $this->e($alias)
                . WebAdminUi::text(' · Editar', ' · Editatu') : WebAdminUi::text('Añadir alias interno', 'Barneko ezizena gehitu'))
                . '</summary>'
                . '<form class="accountsAdmin-fields" data-accounts-admin-form method="post" action="' . $this->e($base . '/users/alias') . '">'
                . $this->identity($actor, $id, $version) . $this->aliasInput($input['admin_alias'] ?? $alias)
                . '<button type="submit" class="webadminAction">' . WebAdminUi::text('Guardar alias', 'Ezizena gorde') . '</button>'
                . $this->formFeedback() . '</form></details>'
                . '<h3>' . WebAdminUi::text('Activación y acceso', 'Aktibazioa eta sarbidea') . '</h3>' . $this->activity($runtime, $account, true)
                . '<p class="accountsAdmin-hint">'
                . WebAdminUi::text(
                    'El último acceso indica cuándo se inició sesión. La sesión puede haberse cerrado desde entonces.',
                    'Azken sarbideak saioa noiz hasi zen adierazten du. Baliteke ordutik saioa itxi izana.'
                )
                . '</p>';
        }
        $html .= '<h3>' . WebAdminUi::text('Accesos efectivos', 'Indarrean dauden sarbideak') . '</h3>'
            . $this->permissionSummary($runtime->catalog, $state['effective_permissions']) . '</section>';
        if (isset($state['categories'])) $html .= $this->categories($base, $actor, $id, $state['categories'], $input, $runtime->accounts->locales());
        if ($account['status'] === 'pending') $html .= $this->invitation($runtime, $actor, ['email' => $account['email']], true);
        $html .= '<details class="accountsAdmin-fold"' . (isset($input['roles']) ? ' open' : '') . '><summary>' . $this->icon('users')
            . WebAdminUi::text('Roles de la cuenta', 'Kontuaren rolak') . '</summary>';
        $html .= '<form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/users/roles')
            . '" method="post">' . $this->identity($actor, $id, $version) . '<fieldset><legend class="webadminShell-visuallyHidden">'
            . WebAdminUi::text('Roles de la cuenta', 'Kontuaren rolak') . '</legend><p>'
            . WebAdminUi::text(
                'Los roles reúnen accesos que se pueden reutilizar en diferentes cuentas.',
                'Rolek hainbat kontutan berrerabil daitezkeen sarbideak biltzen dituzte.'
            )
            . '</p>';
        if ($roles === []) $html .= '<p>' . WebAdminUi::text('No hay roles disponibles. ', 'Ez dago rolik erabilgarri. ') . '<a href="'
            . $this->e($base . '/roles') . '">' . WebAdminUi::text('Crear un rol', 'Rola sortu') . '</a>.</p>';
        foreach ($roles as $role) $html .= '<label class="accountsAdmin-check"><input type="checkbox" name="roles[]" value="' . $this->e($role['code']) . '"' . (in_array($role['code'], $selected, true) ? ' checked' : '') . '><span><strong>' . $this->e($role['label']) . '</strong><small>' . $this->e($role['code']) . '</small></span></label>';
        $html .= '</fieldset><button class="webadminAction webadminAction--primary" type="submit">'
            . WebAdminUi::text('Guardar roles', 'Rolak gorde') . '</button>' . $this->formFeedback() . '</form>';
        $html .= '</details><details class="accountsAdmin-fold"' . (isset($input['permissions']) ? ' open' : '') . '><summary>'
            . $this->icon('key') . WebAdminUi::text('Accesos individuales', 'Banakako sarbideak') . '</summary>';
        $html .= '<form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/users/permissions')
            . '" method="post">' . $this->identity($actor, $id, $version) . '<fieldset><legend class="webadminShell-visuallyHidden">'
            . WebAdminUi::text('Accesos individuales', 'Banakako sarbideak') . '</legend><p>'
            . WebAdminUi::text(
                'Se añaden a los roles. Usa esta opción para excepciones de una cuenta concreta.',
                'Rolei gehitzen zaizkie. Erabili aukera hau kontu jakin batean salbuespenak egiteko.'
            )
            . '</p>' . $this->permissionChecklist($runtime->catalog, $direct) . '</fieldset><button class="webadminAction" type="submit">'
            . WebAdminUi::text('Guardar accesos individuales', 'Banakako sarbideak gorde') . '</button>' . $this->formFeedback()
            . '</form>';
        $html .= '</details>';
        if ($canSuspend) {
            $suspended = $account['status'] === 'suspended';
            $html .= '<details class="accountsAdmin-fold' . ($suspended ? '' : ' accountsAdmin-risk') . '"><summary>'
                . ($suspended ? WebAdminUi::text('Reactivar cuenta', 'Kontua berraktibatu') : WebAdminUi::text('Suspender cuenta', 'Kontua eten')) . '</summary>';
            if ($account['status'] === 'pending' && $runtime->invitationLocales() !== []) {
                $html .= '<p>'
                    . WebAdminUi::text(
                        'Al suspender esta cuenta también se anulará la invitación pendiente.',
                        'Kontua etetean, zain dagoen gonbidapena ere baliogabetuko da.'
                    )
                    . '</p>';
            }
            $html .= '<section><p>'
                . ($suspended ? WebAdminUi::text(
                    'La cuenta recuperará su estado de acceso. Si no tiene credencial local, seguirá pendiente de activación.',
                    'Kontuak lehengo sarbide-egoera berreskuratuko du. Tokiko pasahitzik ez badu, aktibatzeko zain jarraituko du.'
                ) : WebAdminUi::text(
                    'La suspensión impide el acceso y cierra las sesiones de esta cuenta. Sus roles se conservan.',
                    'Kontua etetean, sarbidea blokeatu eta kontuaren saioak itxiko dira. Rolak mantenduko dira.'
                ))
                . '</p><form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base
                . ($suspended ? '/users/resume' : '/users/suspend')) . '" method="post">' . $this->identity($actor, $id, $version)
                . '<button class="webadminAction ' . ($suspended ? 'webadminAction--primary' : 'webadminAction--danger')
                . '" type="submit">'
                . ($suspended ? WebAdminUi::text('Reactivar cuenta', 'Kontua berraktibatu') : WebAdminUi::text('Suspender cuenta', 'Kontua eten'))
                . '</button>' . $this->formFeedback() . '</form></section></details>';
            if ($suspended) {
                $html .= '<details class="accountsAdmin-fold accountsAdmin-risk"' . (isset($input['confirm_email']) ? ' open' : '') . '>'
                    . '<summary>' . WebAdminUi::text('Eliminar cuenta', 'Kontua ezabatu') . '</summary>'
                    . '<form class="accountsAdmin-form" data-accounts-admin-form method="post" autocomplete="off" action="' . $this->e($base . '/users/delete') . '">'
                    . $this->identity($actor, $id, $version)
                    . '<p id="accounts-delete-warning"><strong>'
                    . WebAdminUi::text('Esta acción no se puede deshacer.', 'Ekintza hau ezin da desegin.') . '</strong>'
                    . WebAdminUi::text(
                        ' Se borrarán la cuenta, sus datos y su historial de acceso. Perderá todos sus roles y permisos. Las demás cuentas conservarán los suyos.',
                        ' Kontua, haren datuak eta sarbideen historia ezabatuko dira. Kontuak rol eta baimen guztiak galduko ditu. Beste kontuek berenak mantenduko dituzte.'
                    )
                    . '</p>'
                    . '<label><span>' . WebAdminUi::text('Para confirmar, escribe ', 'Berresteko, idatzi helbide hau ') . '<strong>'
                    . $this->e($account['email']) . '</strong></span>'
                    . '<input type="text" name="confirm_email" inputmode="email" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="254" aria-describedby="accounts-delete-warning" required></label>'
                    . '<label class="accountsAdmin-check"><input type="checkbox" name="confirm" value="delete" autocomplete="off" required><span>'
                    . WebAdminUi::text(
                        'Confirmo que quiero eliminar esta cuenta y su historial.',
                        'Kontu hau eta haren historia ezabatu nahi ditudala berresten dut.'
                    )
                    . '</span></label>'
                    . '<button class="webadminAction webadminAction--danger" type="submit">'
                    . WebAdminUi::text('Eliminar cuenta definitivamente', 'Kontua behin betiko ezabatu') . '</button>'
                    . $this->formFeedback() . '</form></details>';
            }
        }
        return $this->document($runtime, $actor, WebAdminUi::text('Gestionar cuenta web', 'Webguneko kontua kudeatu'), $html . '</div>');
    }
    public function roles(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $roles, ?array $editing = null, array $input = [], string $message = '', bool $success = false, bool $conflict = false): string
    {
        $base = $runtime->basePath(); $stored = $editing ?? ['code' => '', 'label' => '', 'permissions' => [], 'revision' => 0, 'usage_count' => 0];
        $form = array_replace($stored, $input);
        $reloadCode = $stored['code'] !== '' ? $stored['code'] : (string)($input['code'] ?? '');
        $html = $this->heading($base, WebAdminUi::text('Roles y accesos', 'Rolak eta sarbideak')) . '<p>'
            . WebAdminUi::text(
                'Define qué zonas privadas puede usar cada rol. Estos roles no conceden acceso al panel de administración.',
                'Zehaztu rol bakoitzak zer eremu pribatu erabil ditzakeen. Rol hauek ez dute administrazio-panelerako sarbiderik ematen.'
            )
            . '</p>' . $this->feedback($message, $success, $conflict && $reloadCode !== '' ? $base . '/roles?'
            . http_build_query(['role' => $reloadCode]) : null) . '<div class="accountsAdmin-roleLayout"><section><h2>'
            . WebAdminUi::text('Roles disponibles', 'Rol erabilgarriak') . '</h2><a class="webadminAction" href="' . $this->e($base
            . '/roles') . '">' . WebAdminUi::text('Crear nuevo rol', 'Rol berria sortu') . '</a>';
        if ($roles === []) $html .= '<p>' . WebAdminUi::text('Todavía no hay roles.', 'Oraindik ez dago rolik.') . '</p>';
        else {
            $html .= '<ul class="accountsAdmin-roleList">';
            foreach ($roles as $role) $html .= '<li><a href="' . $this->e($base . '/roles?' . http_build_query(['role' => $role['code']]))
                . '"' . ($editing !== null && $editing['code'] === $role['code'] ? ' aria-current="true"' : '') . '><strong>'
                . $this->e($role['label']) . '</strong></a><small>' . $this->e($role['code']) . ' · ' . $role['usage_count']
                . WebAdminUi::text(' cuentas', ' kontu') . '</small></li>';
            $html .= '</ul>';
        }
        $html .= '</section><section><h2>'
            . ($stored['revision'] > 0 ? WebAdminUi::text('Editar rol', 'Rola editatu') : WebAdminUi::text('Nuevo rol', 'Rol berria'))
            . '</h2><form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/roles/save')
            . '" method="post">' . $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('revision', (string)$form['revision'])
            . '<label>' . WebAdminUi::text('Código del rol', 'Rolaren kodea')
            . '<input name="code" required maxlength="64" pattern="[a-z][a-z0-9._\-]{0,63}" value="' . $this->e((string)$form['code']) . '"'
            . ($stored['revision'] > 0 ? ' readonly' : '') . '></label><p>'
            . WebAdminUi::text(
                'Usa un código estable en minúsculas, por ejemplo socio o participante.',
                'Erabili letra xehez idatzitako kode egonkor bat, adibidez socio edo participante.'
            )
            . '</p><label>' . WebAdminUi::text('Nombre visible', 'Bistaratuko den izena')
            . '<input name="label" required maxlength="120" value="' . $this->e((string)$form['label']) . '"></label><fieldset><legend>'
            . WebAdminUi::text('Accesos del rol', 'Rolaren sarbideak') . '</legend>'
            . $this->permissionChecklist($runtime->catalog, $form['permissions'])
            . '</fieldset><button class="webadminAction webadminAction--primary" type="submit">'
            . WebAdminUi::text('Guardar rol', 'Rola gorde') . '</button>' . $this->formFeedback() . '</form>';
        if ($stored['revision'] > 0) {
            $html .= '<details class="accountsAdmin-fold accountsAdmin-risk"><summary>' . WebAdminUi::text('Eliminar rol', 'Rola ezabatu') . '</summary>';
            if ($stored['usage_count'] > 0) $html .= '<p>' . WebAdminUi::text('Este rol está asignado a ', 'Rol hau ')
                . $stored['usage_count']
                . WebAdminUi::text(
                    ' cuentas. Retíralo de esas cuentas antes de eliminarlo.',
                    ' konturi esleituta dago. Kendu kontu horietatik ezabatu aurretik.'
                )
                . '</p>';
            else $html .= '<form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/roles/delete')
                . '" method="post">' . $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('code', $stored['code'])
                . $this->hidden('revision', (string)$form['revision'])
                . '<label class="accountsAdmin-check"><input type="checkbox" name="confirm" value="delete" required><span>'
                . WebAdminUi::text(
                    'Confirmo que quiero eliminar este rol sin asignaciones.',
                    'Esleitu gabeko rol hau ezabatu nahi dudala berresten dut.'
                )
                . '</span></label><button class="webadminAction" type="submit">' . WebAdminUi::text('Eliminar rol', 'Rola ezabatu')
                . '</button>' . $this->formFeedback() . '</form>';
        }
        if ($stored['revision'] > 0) $html .= '</details>';
        return $this->document($runtime, $actor, WebAdminUi::text('Roles y accesos', 'Rolak eta sarbideak'), $html . '</section></div>');
    }
    public function failure(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, int $status, string $message): string
    {
        return $this->document($runtime, $actor, WebAdminUi::text('Gestión de cuentas', 'Kontuen kudeaketa'), $this->heading($runtime->basePath(), WebAdminUi::text('Gestión de cuentas', 'Kontuen kudeaketa'))
            . '<p role="alert">' . $this->e($message) . '</p><p><a href="' . $this->e($runtime->basePath()) . '">'
            . WebAdminUi::text('Volver a las cuentas web', 'Webguneko kontuetara itzuli') . '</a></p>');
    }
    private function invitation(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $input, bool $resend = false, string $message = ''): string
    {
        $locales = $runtime->invitationLocales();
        if (!$locales) return '';
        $options = '';
        foreach ($locales as $locale) {
            $label = match ($locale) { 'eu' => 'Euskara', 'es' => WebAdminUi::text('Castellano', 'Gaztelania'), default => strtoupper($locale) };
            $options .= '<option value="' . $this->e($locale) . '"' . (($input['locale'] ?? null) === $locale ? ' selected' : '') . '>' . $this->e($label) . '</option>';
        }
        $grants = array_map(fn(string $code): string => $runtime->catalog->entries()[$code]['label'], $runtime->catalog->invitationPermissions());
        $instruction = $runtime->accounts->acceptanceVersion() === null
            ? WebAdminUi::text('Recibirá un enlace para crear su contraseña.', 'Pasahitza sortzeko esteka jasoko du.')
            : WebAdminUi::text(
                'Recibirá un enlace para crear su contraseña y aceptar las condiciones de uso y privacidad.',
                'Pasahitza sortzeko eta erabilera-baldintzak eta pribatutasun-politika onartzeko esteka jasoko du.'
            );
        $html = $resend
            ? '<details class="accountsAdmin-fold"><summary>' . $this->icon('mail')
                . WebAdminUi::text('Reenviar invitación', 'Gonbidapena berriro bidali') . '</summary>'
                . '<p>'
                . WebAdminUi::text(
                    'El enlace anterior dejará de funcionar. Los permisos se conservarán.',
                    'Aurreko estekak ez du gehiago funtzionatuko. Baimenak mantenduko dira.'
                )
                . '</p>'
            : '<section class="accountsAdmin-invite" aria-labelledby="accounts-new">'
                . '<h2 id="accounts-new">' . $this->icon('add') . WebAdminUi::text('Nueva invitación', 'Gonbidapen berria') . '</h2>'
                . ($runtime->accounts->registrationMode() === 'invitation' ? '<span class="webadminShell-visuallyHidden">'
                . WebAdminUi::text('Solo por invitación', 'Gonbidapen bidez soilik') . '</span>' : '')
                . '<p>' . $instruction . '</p>' . $this->feedback($message, false);
        $html .= '<form class="accountsAdmin-fields" autocomplete="off" data-accounts-admin-form method="post" action="' . $this->e($runtime->basePath() . '/users/invite') . '">'
            . $this->hidden('csrf', $actor->csrfToken());
        $html .= $resend ? $this->hidden('email', $input['email'])
            : '<label>' . WebAdminUi::text('Correo electrónico', 'Helbide elektronikoa')
                . '<input id="accounts-invite" type="email" name="email" required maxlength="254" autocomplete="off" placeholder="'
                . WebAdminUi::text('nombre@ejemplo.com', 'izena@adibidea.eus') . '" value="'
                . $this->e($input['email'] ?? '') . '"></label>'
                . ($runtime->tracksActivation() ? $this->aliasInput($input['admin_alias'] ?? '') : '');
        $html .= '<label>' . WebAdminUi::text('Idioma del correo', 'Mezuaren hizkuntza') . '<select name="locale" required>' . $options . '</select></label>';
        if (!$resend && $grants) {
            $html .= '<div class="accountsAdmin-grants"><strong>' . WebAdminUi::text('Acceso inicial', 'Hasierako sarbidea')
                . '</strong><span>' . $this->icon('key') . $this->e(implode(', ', $grants)) . '</span></div>';
        }
        return $html . '<button type="submit" class="webadminAction webadminAction--primary">' . $this->icon('mail')
            . ($resend ? WebAdminUi::text('Reenviar invitación', 'Gonbidapena berriro bidali') : WebAdminUi::text('Enviar invitación', 'Gonbidapena bidali'))
            . '</button>'
            . $this->formFeedback() . '</form>' . ($resend ? '</details>' : '</section>');
    }

    private function aliasInput(string $value): string
    {
        return '<label class="accountsAdmin-alias">' . WebAdminUi::text('Alias interno (opcional)', 'Barneko ezizena (aukerakoa)')
            . '<input name="admin_alias" maxlength="120" autocomplete="off" aria-describedby="accounts-alias-hint" value="' . $this->e($value) . '"></label>'
            . '<small id="accounts-alias-hint">'
            . WebAdminUi::text(
                'Solo para administración. Evita nombres de menores y datos sensibles.',
                'Administraziorako soilik. Ez erabili adingabeen izenik edo datu sentikorrik.'
            )
            . '</small>';
    }

    private function activity(AccountsAdminRuntime $runtime, array $account, bool $detail = false): string
    {
        $html = '<ul class="accountsAdmin-activity">';
        if ($detail) $html .= $this->milestone(WebAdminUi::text('Alta de la cuenta', 'Kontuaren alta'), $account['created_at'] ?? null);
        if ($runtime->accounts->acceptanceVersion() !== null || isset($account['accepted_at'])) {
            $html .= $this->milestone(
                WebAdminUi::text('Condiciones y privacidad', 'Baldintzak eta pribatutasuna'), $account['accepted_at'] ?? null,
                $detail && isset($account['accepted_version']) ? WebAdminUi::text('Versión ', 'Bertsioa ') . $account['accepted_version'] : '',
                $account['status'] === 'pending' ? WebAdminUi::text('Pendiente de aceptación', 'Onartzeko zain') : WebAdminUi::text('Sin aceptación registrada', 'Ez dago onarpenik erregistratuta')
            );
        }
        $html .= $this->milestone(WebAdminUi::text('Contraseña establecida', 'Pasahitza ezarrita'), $account['password_set_at'] ?? null, '', WebAdminUi::text('Sin establecer', 'Ezarri gabe'));
        $html .= $this->milestone(WebAdminUi::text('Último acceso', 'Azken sarbidea'), $account['last_login_at'] ?? null, '', WebAdminUi::text('Sin acceso registrado', 'Ez dago sarbiderik erregistratuta'));
        return $html . '</ul>';
    }

    private function milestone(string $label, ?int $timestamp, string $note = '', string $missing = ''): string
    {
        $value = $timestamp === null ? $this->e($missing ?: WebAdminUi::text('Sin fecha', 'Datarik gabe')) : '<time datetime="'
            . gmdate('Y-m-d\TH:i:s\Z', $timestamp) . '">' . gmdate(WebAdminUi::text('d/m/Y H:i', 'Y/m/d H:i'), $timestamp) . ' UTC</time>';
        $mark = $timestamp === null ? '<span aria-hidden="true">–</span>' : '<span aria-hidden="true" class="accountsAdmin-complete">✓</span>';
        return '<li>' . $mark . '<span>' . $this->e($label) . '</span><small>' . $value
            . ($note === '' ? '' : ' · ' . $this->e($note)) . '</small></li>';
    }

    private function permissionChecklist(AccountsAccessCatalog $catalog, array $selected): string
    {
        if ($catalog->entries() === []) return '<p>'
            . WebAdminUi::text('No hay accesos declarados para esta instalación.', 'Ez dago sarbiderik zehaztuta instalazio honetan.')
            . '</p>';
        $html = '';
        foreach ($catalog->entries() as $code => $entry) $html .= '<div class="accountsAdmin-permission"><label class="accountsAdmin-check"><input type="checkbox" name="permissions[]" value="' . $this->e($code) . '"' . (in_array($code, $selected, true) ? ' checked' : '') . '><span><strong>' . $this->e($entry['label']) . '</strong><small>' . $this->e($code) . '</small></span></label>' . $this->permissionDetails($entry) . '</div>';
        foreach (array_diff($selected, $catalog->codes()) as $unknown) $html .= '<p>'
            . WebAdminUi::text('Acceso no declarado en el catálogo actual: ', 'Uneko katalogoan ez dagoen sarbidea · ') . '<code>'
            . $this->e($unknown) . '</code>'
            . WebAdminUi::text(
                '. Al guardar se conservarán sólo los accesos seleccionados disponibles.',
                '. Gordetzean aukeratutako sarbide erabilgarriak bakarrik mantenduko dira.'
            )
            . '</p>';
        return $html;
    }
    private function permissionSummary(AccountsAccessCatalog $catalog, array $codes): string
    {
        if ($codes === []) return '<p>'
            . WebAdminUi::text('Esta cuenta no tiene accesos a zonas privadas.', 'Kontu honek ez du eremu pribatuetarako sarbiderik.')
            . '</p>';
        $html = '<ul>';
        foreach ($codes as $code) $html .= '<li>' . $this->e($catalog->entries()[$code]['label'] ?? $code) . '</li>';
        return $html . '</ul>';
    }
    private function permissionDetails(array $entry): string
    {
        $html = isset($entry['description']) && $entry['description'] !== '' ? '<p>' . $this->e($entry['description']) . '</p>' : '';
        if (empty($entry['paths'])) return $html;
        $html .= '<details class="accountsAdmin-routes"><summary>' . WebAdminUi::text('Ver páginas incluidas', 'Barneko orriak ikusi') . '</summary>';
        foreach ($entry['paths'] as $locale => $paths) {
            foreach (is_array($paths) ? $paths : [$paths] as $path) $html .= '<p><span>' . $this->e(strtoupper($locale)) . '</span> <code>' . $this->e($path) . '</code></p>';
        }
        return $html . '</details>';
    }
    private function mailLanguage(array $languages, string $locale): string
    {
        $html = '<label>' . WebAdminUi::text('Idioma de los comunicados', 'Jakinarazpenen hizkuntza')
            . '<select name="mail_locale"><option value="">' . WebAdminUi::text('Predeterminado', 'Lehenetsia') . '</option>';
        foreach ($languages as $code) {
            $name = ['es' => 'Castellano', 'eu' => 'Euskara'][$code] ?? strtoupper($code);
            $html .= '<option value="' . $this->e($code) . '"' . ($locale === $code ? ' selected' : '') . '>' . $this->e($name) . '</option>';
        }
        return $html . '</select></label>';
    }

    private function catalog(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $directory, array $items): string
    {
        $t = WebAdminUi::text(...);
        $info = [];
        foreach ($items as $item) {
            $info[$item['id']] = $directory['accounts'][$item['id']] + ['name' => ($item['admin_alias'] ?? '') ?: ($item['display_name'] ?: $item['email'])];
        }
        $title = $t('Categorías', 'Kategoriak');
        $csrf = $this->hidden('csrf', $actor->csrfToken());
        $cancel = '<button type="button" class="webadminAction" data-group-back>' . $t('Volver', 'Itzuli') . '</button>';
        $save = '<button type="submit" class="webadminAction webadminAction--primary">' . $t('Guardar', 'Gorde') . '</button>';
        $base = $this->e($runtime->basePath());
        return '<button hidden type="button" class="webadminAction" data-groups-open>' . $title . ' · ' . count($directory['labels']) . '</button>'
            . '<dialog class="accountsAdmin-groups" aria-labelledby="accounts-groups-title" data-people="' . $this->e(json_encode($info, JSON_THROW_ON_ERROR))
            . '" data-labels="' . $this->e(json_encode($directory['labels'], JSON_THROW_ON_ERROR)) . '">'
            . '<div class="accountsAdmin-bar"><h2 id="accounts-groups-title">' . $title . '</h2><button type="button" class="webadminAction" data-group-close aria-label="'
            . $t('Cerrar', 'Itxi') . '">×</button></div><div data-group-list><div class="accountsAdmin-bar">'
            . '<input type="search" aria-label="' . $title . '" placeholder="' . $t('Buscar categoría', 'Bilatu kategoria') . '">'
            . '<button type="button" class="webadminAction webadminAction--primary" data-create>+ ' . $t('Nueva categoría', 'Kategoria berria')
            . '</button></div><div class="accountsAdmin-groupRows"></div><div class="accountsAdmin-bar">'
            . '<button type="button" class="webadminAction" data-prev>' . $t('Anterior', 'Aurrekoa') . '</button><output aria-live="polite"></output>'
            . '<button type="button" class="webadminAction" data-next>' . $t('Siguiente', 'Hurrengoa') . '</button></div></div>'
            . '<form hidden class="accountsAdmin-form" data-accounts-admin-form data-group-save method="post" action="' . $base . '/users/catalog">'
            . $csrf . $this->hidden('revision', (string)$directory['catalog_revision']) . $this->hidden('category', '')
            . '<label>' . $t('Nombre de la categoría', 'Kategoriaren izena') . '<input name="label" required maxlength="60"></label>'
            . '<fieldset><legend>' . $t('Cuentas de esta página', 'Orri honetako kontuak') . '</legend><div class="accountsAdmin-groupItems"></div></fieldset>'
            . '<details><summary>' . $t('Eliminar categoría', 'Ezabatu kategoria') . '</summary><label class="accountsAdmin-check">'
            . '<input type="checkbox" name="confirm" value="delete">' . $t('Eliminar de todas las cuentas al guardar. Se perderán las entregas del grupo.', 'Gordetzean kontu guztietatik kendu. Taldeko bidalketak galduko dira.') . '</label></details>'
            . $this->formFeedback() . '<div class="accountsAdmin-bar">' . $cancel . $save . '</div></form>'
            . '<form hidden class="accountsAdmin-form" data-accounts-admin-form data-group-save method="post" action="' . $base . '/users/categories">'
            . $csrf . $this->hidden('revision', '') . $this->hidden('id', '') . $this->hidden('new_category', '')
            . $this->mailLanguage($runtime->accounts->locales(), '') . '<div class="accountsAdmin-groupItems"></div>'
            . $this->formFeedback() . '<div class="accountsAdmin-bar">' . $cancel . $save . '</div></form></dialog>';
    }

    private function categories(string $base, AccountsAdminActor $actor, string $id, array $directory, array $input, array $languages): string
    {
        $current = $directory['accounts'][$id];
        $editing = isset($input['new_category']);
        $selected = $editing ? ($input['categories'] ?? []) : $current['selected'];
        $revision = $editing ? $input['revision'] : $current['revision'];
        $html = '<section class="accountsAdmin-summary" id="accounts-categories" tabindex="-1" aria-labelledby="accounts-category-title">'
            . '<h2 id="accounts-category-title">' . WebAdminUi::text('Categorías de distribución', 'Banaketa-kategoriak') . '</h2>'
            . '<p>'
            . WebAdminUi::text(
                'Son internas y sirven para agrupar cuentas. Los permisos se gestionan por separado.',
                'Kontuak taldekatzeko barneko kategoriak dira. Baimenak bereiz kudeatzen dira.'
            )
            . '</p>'
            . '<form class="accountsAdmin-form" data-accounts-admin-form method="post" action="' . $this->e($base . '/users/categories') . '">'
            . $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('id', $id) . $this->hidden('revision', (string)$revision);
        $html .= $this->mailLanguage($languages, $input['mail_locale'] ?? $current['locale'] ?? '');
        if ($directory['labels']) {
            $html .= '<fieldset><legend>' . WebAdminUi::text('Categorías de esta cuenta', 'Kontu honen kategoriak')
                . '</legend><div class="accountsAdmin-categoryList">';
            foreach ($directory['labels'] as $key => $label) {
                $html .= '<label class="accountsAdmin-check"><input type="checkbox" name="categories[]" value="' . $this->e($key) . '"'
                    . (in_array($key, $selected, true) ? ' checked' : '') . '><span>' . $this->e($label) . '</span></label>';
            }
            $html .= '</div></fieldset>';
        }
        return $html . '<label>' . WebAdminUi::text('Nueva categoría (opcional)', 'Kategoria berria (aukerakoa)')
            . '<input name="new_category" maxlength="60" autocomplete="off"'
            . ' aria-describedby="accounts-category-help" value="' . $this->e($input['new_category'] ?? '') . '"></label>'
            . '<small id="accounts-category-help">'
            . WebAdminUi::text(
                'Al guardar se asignará a esta cuenta y podrás elegirla en otras. Evita nombres y datos personales.',
                'Gordetzean kontu honi esleituko zaio, eta beste kontu batzuetan ere aukeratu ahal izango duzu. Ez erabili izenik edo datu pertsonalik.'
            )
            . '</small>'
            . '<button class="webadminAction webadminAction--primary" type="submit">' . WebAdminUi::text('Guardar categorías', 'Kategoriak gorde') . '</button>'
            . $this->formFeedback() . '</form></section>';
    }

    private function icon(string $name): string
    {
        $path = match ($name) {
            'users' => 'M15 20v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2 M12.5 7.5a3.5 3.5 0 1 1-7 0 3.5 3.5 0 0 1 7 0 M16 4.5a3.5 3.5 0 0 1 0 6.5 M17.5 14.5A4 4 0 0 1 21 18.5V20',
            'add' => 'M15 20v-1a5 5 0 0 0-5-5H7a5 5 0 0 0-5 5v1 M12.5 7.5a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M18.5 6v7 M15 9.5h7',
            'key' => 'M13 5a5.5 5.5 0 1 1 2.4 9.3L13 16.7H10v3H7v2H3v-4l8.4-8.4A5.5 5.5 0 0 1 13 5 M17 8h.1',
            'mail' => 'M4 5h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2 M3 7l9 6 9-6',
            'edit' => 'M15 5l4 4 M4 16L17 3a1.5 1.5 0 0 1 2 0l2 2a1.5 1.5 0 0 1 0 2L8 20l-5 1Z',
            'done' => 'M4 12l5 5L20 6',
            'next' => 'M9 5l7 7-7 7',
            'back' => 'M19 12H5m6-6-6 6 6 6',
            'search' => 'M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0 M15 15l6 6',
        };
        return '<svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round"><path d="' . $path . '"/></svg>';
    }

    private function heading(string $base, string $title): string
    {
        $roles = $title === WebAdminUi::text('Roles y accesos', 'Rolak eta sarbideak');
        return '<header class="accountsAdmin-header"><h1>' . $this->e($title) . '</h1>'
            . '<nav class="accountsAdmin-tabs" aria-label="'
            . WebAdminUi::text('Gestión de usuarios web', 'Webguneko erabiltzaileen kudeaketa') . '"><a href="' . $this->e($base) . '"'
            . ($roles ? '' : ' aria-current="page"') . '>' . $this->icon('users') . WebAdminUi::text('Usuarios web', 'Webguneko erabiltzaileak') . '</a>'
            . '<a href="' . $this->e($base . '/roles') . '"' . ($roles ? ' aria-current="page"' : '') . '>'
            . $this->icon('key') . WebAdminUi::text('Roles y accesos', 'Rolak eta sarbideak') . '</a></nav></header>';
    }

    private function badge(string $status): string
    {
        $short = $status === 'pending' ? WebAdminUi::text('Pendiente', 'Zain') . '<span class="webadminShell-visuallyHidden">'
            . WebAdminUi::text(' de activación', ' (aktibatu gabe)') . '</span>' : $this->status($status);
        return '<span class="accountsAdmin-badge" data-status="' . $this->e($status) . '">' . $short . '</span>';
    }

    private function document(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, string $title, string $body): string { return $this->shell->render($title, '<div class="accountsAdmin">' . $body . '</div>', $runtime->access->shell($actor, $runtime->basePath())); }
    private function identity(AccountsAdminActor $actor, string $id, string $version): string { return $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('id', $id) . $this->hidden('version', $version); }
    private function hidden(string $name, string $value): string { return '<input type="hidden" name="' . $this->e($name) . '" value="' . $this->e($value) . '">'; }
    private function status(string $value): string { return match ($value) { 'active' => WebAdminUi::text('Activo', 'Aktibo'), 'pending' => WebAdminUi::text('Pendiente de activación', 'Aktibatzeko zain'), 'suspended' => WebAdminUi::text('Suspendido', 'Etenda'), default => WebAdminUi::text('Estado no disponible', 'Egoera ez dago erabilgarri') }; }
    private function formFeedback(): string { return '<p data-accounts-admin-feedback role="status" tabindex="-1"></p>'; }
    private function feedback(string $message, bool $success, ?string $reload = null): string { return $message === '' ? '' : '<div class="accountsAdmin-feedback"><p role="'
        . ($success ? 'status' : 'alert') . '" tabindex="-1">' . $this->e($message) . '</p>' . ($reload !== null ? '<p><a href="'
        . $this->e($reload) . '">'
        . WebAdminUi::text('Cargar la versión guardada antes de continuar', 'Jarraitu aurretik gordetako bertsioa kargatu')
        . '</a></p>' : '') . '</div>'; }
    private function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
