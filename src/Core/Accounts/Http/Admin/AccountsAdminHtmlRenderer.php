<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
final class AccountsAdminHtmlRenderer
{
    public function __construct(private readonly WebAdminShellRenderer $shell = new WebAdminShellRenderer()) {}
    public function index(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $items, int $total, int $page, int $perPage, string $search, string $status, array $input = [], string $message = '', bool $deleted = false, ?array $directory = null, string $category = ''): string
    {
        $base = $runtime->basePath();
        $track = $runtime->tracksActivation();
        $searchLabel = $track ? 'Buscar por alias, nombre o correo' : 'Buscar por nombre o correo';
        $invite = $this->invitation($runtime, $actor, $input, message: $message);
        $filtered = $search !== '' || $status !== '' || $category !== '';
        $labels = $directory['labels'] ?? [];
        if ($category !== '' && !isset($labels[$category])) $labels[$category] = 'Categoría sin cuentas';
        $html = $this->heading($base, 'Usuarios web')
            . ($deleted ? $this->feedback('Cuenta web eliminada.', true) : '')
            . '<div class="accountsAdmin-layout' . ($invite === '' ? ' accountsAdmin-layout--single' : '') . '">'
            . $invite . '<section class="accountsAdmin-directory" aria-labelledby="accounts-list">'
            . '<div class="accountsAdmin-bar"><h2 id="accounts-list" tabindex="-1">Cuentas</h2>'
            . '<span class="accountsAdmin-count" role="status">' . $total . ($total === 1 ? ' cuenta encontrada' : ' cuentas encontradas') . '</span></div>'
            . '<form class="accountsAdmin-search' . ($labels ? ' accountsAdmin-byCategory' : '') . '" action="' . $this->e($base) . '" method="get" role="search">'
            . '<label><span class="webadminShell-visuallyHidden">' . $searchLabel . '</span><input type="search" name="q" maxlength="200" placeholder="' . ($track ? 'Alias, nombre o correo' : 'Nombre o correo') . '" value="' . $this->e($search) . '"></label>'
            . '<label><span class="webadminShell-visuallyHidden">Estado</span><select name="status">';
        foreach (['' => 'Todos los estados', 'active' => 'Activo', 'pending' => 'Pendiente de activación', 'suspended' => 'Suspendido'] as $value => $label) {
            $html .= '<option value="' . $value . '"' . ($value === $status ? ' selected' : '') . '>' . $label . '</option>';
        }
        $html .= '</select></label>';
        if ($labels) {
            $html .= '<label><span class="webadminShell-visuallyHidden">Categoría de distribución</span>'
                . '<select name="category"><option value="">Todas las categorías</option>';
            foreach ($labels as $key => $label) {
                $html .= '<option value="' . $this->e($key) . '"' . ($key === $category ? ' selected' : '') . '>' . $this->e($label) . '</option>';
            }
            $html .= '</select></label>';
        }
        $html .= '<button class="webadminAction" type="submit">' . $this->icon('search') . 'Buscar</button></form>';
        if ($filtered) $html .= '<a class="accountsAdmin-textLink" href="' . $this->e($base) . '">Limpiar filtros</a>';
        if ($items === []) {
            $html .= '<p class="accountsAdmin-empty">' . ($filtered ? 'No hay cuentas para estos filtros.' : 'No hay cuentas todavía.') . '</p>';
        } else {
            $html .= '<div class="accountsAdmin-tableScroll" role="region" aria-label="Cuentas web" tabindex="0"><table><thead><tr><th scope="col">Cuenta</th><th scope="col">Estado</th>'
                . ($track ? '<th scope="col">Activación y acceso</th>' : '<th scope="col">Roles</th>')
                . '<th scope="col"><span class="webadminShell-visuallyHidden">Gestión</span></th></tr></thead><tbody>';
            foreach ($items as $item) {
                $alias = $track ? ($item['admin_alias'] ?? '') : '';
                $name = $item['display_name'] ?: $alias;
                $url = $this->e($base . '/user?' . http_build_query(['id' => $item['id']]));
                $assigned = $directory['accounts'][$item['id']]['selected'] ?? [];
                $groups = implode(' · ', array_intersect_key($labels, array_flip($assigned)));
                $html .= '<tr><td class="accountsAdmin-person">'
                    . ($name !== '' ? '<strong>' . $this->e($name) . '</strong>' : '')
                    . '<span>' . $this->e($item['email']) . '</span>'
                    . ($alias !== '' && $name !== $alias ? '<small>Alias · ' . $this->e($alias) . '</small>' : '')
                    . ($track && $item['roles'] ? '<small>Roles · ' . $this->e(implode(', ', $item['roles'])) . '</small>' : '')
                    . ($directory === null ? '' : '<a class="accountsAdmin-categoryLink" href="' . $url . '#accounts-categories">'
                        . '<span class="webadminShell-visuallyHidden">Editar categorías de ' . $this->e($item['email']) . ' </span>'
                        . ($groups === '' ? 'Añadir categoría' : $this->e($groups)) . '</a>')
                    . '</td><td>' . $this->badge($item['status']) . '</td><td>'
                    . ($track ? $this->activity($runtime, $item) : $this->e(implode(', ', $item['roles']) ?: 'Sin roles'))
                    . '</td><td><a class="accountsAdmin-manage" href="' . $url . '">Gestionar<span class="webadminShell-visuallyHidden"> ' . $this->e($item['email']) . '</span>' . $this->icon('next') . '</a></td></tr>';
            }
            $html .= '</tbody></table></div>';
        }
        if ($page > 1 || $page * $perPage < $total) {
            $html .= '<nav class="accountsAdmin-pagination" aria-label="Páginas de usuarios">';
            foreach ([-1 => 'Anterior', 0 => 'Página ' . $page, 1 => 'Siguiente'] as $step => $label) {
                if ($step === 0) $html .= '<span>' . $label . '</span>';
                elseif ($step === -1 ? $page > 1 : $page * $perPage < $total) {
                    $html .= '<a href="' . $this->e($base . '?' . http_build_query(['q' => $search, 'status' => $status, 'page' => $page + $step, 'category' => $category ?: null])) . '">' . $label . '</a>';
                }
            }
            $html .= '</nav>';
        }
        return $this->document($runtime, $actor, 'Usuarios web', $html . '</section></div>');
    }

    public function invited(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $account): string
    {
        $base = $runtime->basePath();
        $html = $this->heading($base, 'Usuarios web')
            . '<section class="accountsAdmin-receipt" aria-labelledby="accounts-sent">'
            . '<span class="accountsAdmin-seal">' . $this->icon('done') . '</span>'
            . '<h2 id="accounts-sent">Invitación enviada</h2>'
            . '<p>Se ha enviado un enlace de activación a<br><strong>' . $this->e($account['email']) . '</strong></p>'
            . '<p>Si ya tenía otra invitación, solo funciona el último enlace.</p>'
            . '<div class="webadminActionGroup">'
            . '<a class="webadminAction webadminAction--primary" href="' . $this->e($base) . '#accounts-invite">' . $this->icon('add') . 'Invitar a otra persona</a>'
            . '<a class="webadminAction" href="' . $this->e($base) . '#accounts-list">Ver todas las cuentas</a></div>'
            . '<a class="accountsAdmin-textLink" href="' . $this->e($base . '/user?' . http_build_query(['id' => $account['id']])) . '">Gestionar esta cuenta' . $this->icon('next') . '</a></section>';
        return $this->document($runtime, $actor, 'Invitación enviada', $html);
    }
    public function user(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $account, array $state, array $roles, array $input = [], string $message = '', bool $success = false, bool $canSuspend = false, bool $conflict = false): string
    {
        $base = $runtime->basePath(); $id = $account['id'];
        $version = (string)($input['version'] ?? $state['version']);
        $selected = $input['roles'] ?? $state['roles'];
        $direct = $input['permissions'] ?? $state['direct_permissions'];
        $alias = $account['admin_alias'] ?? '';
        $html = $this->heading($base, 'Gestionar cuenta web')
            . '<div class="accountsAdmin-detail">'
            . '<a class="accountsAdmin-textLink" href="' . $this->e($base) . '#accounts-list">' . $this->icon('back') . 'Volver a las cuentas</a>'
            . $this->feedback($message, $success, $conflict ? $base . '/user?' . http_build_query(['id' => $id]) : null)
            . '<section class="accountsAdmin-summary"><div class="accountsAdmin-bar"><h2>' . $this->e($account['display_name'] ?: $account['email']) . '</h2>'
            . $this->badge($account['status']) . '</div>'
            . ($account['display_name'] ? '<p>' . $this->e($account['email']) . '</p>' : '');
        if ($runtime->tracksActivation()) {
            $html .= '<details class="accountsAdmin-aliasEdit"' . (isset($input['admin_alias']) ? ' open' : '') . '>'
                . '<summary>' . $this->icon('edit') . ($alias !== '' ? 'Alias interno · ' . $this->e($alias) . ' · Editar' : 'Añadir alias interno') . '</summary>'
                . '<form class="accountsAdmin-fields" data-accounts-admin-form method="post" action="' . $this->e($base . '/users/alias') . '">'
                . $this->identity($actor, $id, $version) . $this->aliasInput($input['admin_alias'] ?? $alias)
                . '<button type="submit" class="webadminAction">Guardar alias</button>' . $this->formFeedback() . '</form></details>'
                . '<h3>Activación y acceso</h3>' . $this->activity($runtime, $account, true)
                . '<p class="accountsAdmin-hint">El último acceso indica cuándo se inició sesión. La sesión puede haberse cerrado desde entonces.</p>';
        }
        $html .= '<h3>Accesos efectivos</h3>' . $this->permissionSummary($runtime->catalog, $state['effective_permissions']) . '</section>';
        if (isset($state['categories'])) $html .= $this->categories($base, $actor, $id, $state['categories'], $input);
        if ($account['status'] === 'pending') $html .= $this->invitation($runtime, $actor, ['email' => $account['email']], true);
        $html .= '<details class="accountsAdmin-fold"' . (isset($input['roles']) ? ' open' : '') . '><summary>' . $this->icon('users') . 'Roles de la cuenta</summary>';
        $html .= '<form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/users/roles') . '" method="post">' . $this->identity($actor, $id, $version) . '<fieldset><legend class="webadminShell-visuallyHidden">Roles de la cuenta</legend><p>Los roles reúnen accesos que se pueden reutilizar en diferentes cuentas.</p>';
        if ($roles === []) $html .= '<p>No hay roles disponibles. <a href="' . $this->e($base . '/roles') . '">Crear un rol</a>.</p>';
        foreach ($roles as $role) $html .= '<label class="accountsAdmin-check"><input type="checkbox" name="roles[]" value="' . $this->e($role['code']) . '"' . (in_array($role['code'], $selected, true) ? ' checked' : '') . '><span><strong>' . $this->e($role['label']) . '</strong><small>' . $this->e($role['code']) . '</small></span></label>';
        $html .= '</fieldset><button class="webadminAction webadminAction--primary" type="submit">Guardar roles</button>' . $this->formFeedback() . '</form>';
        $html .= '</details><details class="accountsAdmin-fold"' . (isset($input['permissions']) ? ' open' : '') . '><summary>' . $this->icon('key') . 'Accesos individuales</summary>';
        $html .= '<form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/users/permissions') . '" method="post">' . $this->identity($actor, $id, $version) . '<fieldset><legend class="webadminShell-visuallyHidden">Accesos individuales</legend><p>Se añaden a los roles. Usa esta opción para excepciones de una cuenta concreta.</p>' . $this->permissionChecklist($runtime->catalog, $direct) . '</fieldset><button class="webadminAction" type="submit">Guardar accesos individuales</button>' . $this->formFeedback() . '</form>';
        $html .= '</details>';
        if ($canSuspend) {
            $suspended = $account['status'] === 'suspended';
            $html .= '<details class="accountsAdmin-fold' . ($suspended ? '' : ' accountsAdmin-risk') . '"><summary>'
                . ($suspended ? 'Reactivar cuenta' : 'Suspender cuenta') . '</summary>';
            if ($account['status'] === 'pending' && $runtime->invitationLocales() !== []) {
                $html .= '<p>Al suspender esta cuenta también se anulará la invitación pendiente.</p>';
            }
            $html .= '<section><p>' . ($suspended ? 'La cuenta recuperará su estado de acceso. Si no tiene credencial local, seguirá pendiente de activación.' : 'La suspensión impide el acceso y cierra las sesiones de esta cuenta. Sus roles se conservan.') . '</p><form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . ($suspended ? '/users/resume' : '/users/suspend')) . '" method="post">' . $this->identity($actor, $id, $version) . '<button class="webadminAction ' . ($suspended ? 'webadminAction--primary' : 'webadminAction--danger') . '" type="submit">' . ($suspended ? 'Reactivar cuenta' : 'Suspender cuenta') . '</button>' . $this->formFeedback() . '</form></section></details>';
            if ($suspended) {
                $html .= '<details class="accountsAdmin-fold accountsAdmin-risk"' . (isset($input['confirm_email']) ? ' open' : '') . '>'
                    . '<summary>Eliminar cuenta</summary>'
                    . '<form class="accountsAdmin-form" data-accounts-admin-form method="post" autocomplete="off" action="' . $this->e($base . '/users/delete') . '">'
                    . $this->identity($actor, $id, $version)
                    . '<p id="accounts-delete-warning"><strong>Esta acción no se puede deshacer.</strong> Se borrarán la cuenta, sus datos y su historial de acceso. Perderá todos sus roles y permisos. Las demás cuentas conservarán los suyos.</p>'
                    . '<label><span>Para confirmar, escribe <strong>' . $this->e($account['email']) . '</strong></span>'
                    . '<input type="text" name="confirm_email" inputmode="email" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="254" aria-describedby="accounts-delete-warning" required></label>'
                    . '<label class="accountsAdmin-check"><input type="checkbox" name="confirm" value="delete" autocomplete="off" required><span>Confirmo que quiero eliminar esta cuenta y su historial.</span></label>'
                    . '<button class="webadminAction webadminAction--danger" type="submit">Eliminar cuenta definitivamente</button>'
                    . $this->formFeedback() . '</form></details>';
            }
        }
        return $this->document($runtime, $actor, 'Gestionar cuenta web', $html . '</div>');
    }
    public function roles(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $roles, ?array $editing = null, array $input = [], string $message = '', bool $success = false, bool $conflict = false): string
    {
        $base = $runtime->basePath(); $stored = $editing ?? ['code' => '', 'label' => '', 'permissions' => [], 'revision' => 0, 'usage_count' => 0];
        $form = array_replace($stored, $input);
        $reloadCode = $stored['code'] !== '' ? $stored['code'] : (string)($input['code'] ?? '');
        $html = $this->heading($base, 'Roles y accesos') . '<p>Define qué zonas privadas puede usar cada rol. Estos roles no conceden acceso al panel de administración.</p>' . $this->feedback($message, $success, $conflict && $reloadCode !== '' ? $base . '/roles?' . http_build_query(['role' => $reloadCode]) : null) . '<div class="accountsAdmin-roleLayout"><section><h2>Roles disponibles</h2><a class="webadminAction" href="' . $this->e($base . '/roles') . '">Crear nuevo rol</a>';
        if ($roles === []) $html .= '<p>Todavía no hay roles.</p>';
        else {
            $html .= '<ul class="accountsAdmin-roleList">';
            foreach ($roles as $role) $html .= '<li><a href="' . $this->e($base . '/roles?' . http_build_query(['role' => $role['code']])) . '"' . ($editing !== null && $editing['code'] === $role['code'] ? ' aria-current="true"' : '') . '><strong>' . $this->e($role['label']) . '</strong></a><small>' . $this->e($role['code']) . ' · ' . $role['usage_count'] . ' cuentas</small></li>';
            $html .= '</ul>';
        }
        $html .= '</section><section><h2>' . ($stored['revision'] > 0 ? 'Editar rol' : 'Nuevo rol') . '</h2><form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/roles/save') . '" method="post">' . $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('revision', (string)$form['revision']) . '<label>Código del rol<input name="code" required maxlength="64" pattern="[a-z][a-z0-9._\-]{0,63}" value="' . $this->e((string)$form['code']) . '"' . ($stored['revision'] > 0 ? ' readonly' : '') . '></label><p>Usa un código estable en minúsculas, por ejemplo socio o participante.</p><label>Nombre visible<input name="label" required maxlength="120" value="' . $this->e((string)$form['label']) . '"></label><fieldset><legend>Accesos del rol</legend>' . $this->permissionChecklist($runtime->catalog, $form['permissions']) . '</fieldset><button class="webadminAction webadminAction--primary" type="submit">Guardar rol</button>' . $this->formFeedback() . '</form>';
        if ($stored['revision'] > 0) {
            $html .= '<details class="accountsAdmin-fold accountsAdmin-risk"><summary>Eliminar rol</summary>';
            if ($stored['usage_count'] > 0) $html .= '<p>Este rol está asignado a ' . $stored['usage_count'] . ' cuentas. Retíralo de esas cuentas antes de eliminarlo.</p>';
            else $html .= '<form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/roles/delete') . '" method="post">' . $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('code', $stored['code']) . $this->hidden('revision', (string)$form['revision']) . '<label class="accountsAdmin-check"><input type="checkbox" name="confirm" value="delete" required><span>Confirmo que quiero eliminar este rol sin asignaciones.</span></label><button class="webadminAction" type="submit">Eliminar rol</button>' . $this->formFeedback() . '</form>';
        }
        if ($stored['revision'] > 0) $html .= '</details>';
        return $this->document($runtime, $actor, 'Roles y accesos', $html . '</section></div>');
    }
    public function failure(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, int $status, string $message): string
    {
        return $this->document($runtime, $actor, 'Gestión de cuentas', $this->heading($runtime->basePath(), 'Gestión de cuentas') . '<p role="alert">' . $this->e($message) . '</p><p><a href="' . $this->e($runtime->basePath()) . '">Volver a las cuentas web</a></p>');
    }
    private function invitation(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $input, bool $resend = false, string $message = ''): string
    {
        $locales = $runtime->invitationLocales();
        if (!$locales) return '';
        $options = '';
        foreach ($locales as $locale) {
            $label = match ($locale) { 'eu' => 'Euskara', 'es' => 'Castellano', default => strtoupper($locale) };
            $options .= '<option value="' . $this->e($locale) . '"' . (($input['locale'] ?? null) === $locale ? ' selected' : '') . '>' . $this->e($label) . '</option>';
        }
        $grants = array_map(fn(string $code): string => $runtime->catalog->entries()[$code]['label'], $runtime->catalog->invitationPermissions());
        $instruction = $runtime->accounts->acceptanceVersion() === null
            ? 'Recibirá un enlace para crear su contraseña.'
            : 'Recibirá un enlace para crear su contraseña y aceptar las condiciones de uso y privacidad.';
        $html = $resend
            ? '<details class="accountsAdmin-fold"><summary>' . $this->icon('mail') . 'Reenviar invitación</summary>'
                . '<p>El enlace anterior dejará de funcionar. Los permisos se conservarán.</p>'
            : '<section class="accountsAdmin-invite" aria-labelledby="accounts-new">'
                . '<h2 id="accounts-new">' . $this->icon('add') . 'Nueva invitación</h2>'
                . ($runtime->accounts->registrationMode() === 'invitation' ? '<span class="webadminShell-visuallyHidden">Solo por invitación</span>' : '')
                . '<p>' . $instruction . '</p>' . $this->feedback($message, false);
        $html .= '<form class="accountsAdmin-fields" autocomplete="off" data-accounts-admin-form method="post" action="' . $this->e($runtime->basePath() . '/users/invite') . '">'
            . $this->hidden('csrf', $actor->csrfToken());
        $html .= $resend ? $this->hidden('email', $input['email'])
            : '<label>Correo electrónico<input id="accounts-invite" type="email" name="email" required maxlength="254" autocomplete="off" placeholder="nombre@ejemplo.com" value="' . $this->e($input['email'] ?? '') . '"></label>'
                . ($runtime->tracksActivation() ? $this->aliasInput($input['admin_alias'] ?? '') : '');
        $html .= '<label>Idioma del correo<select name="locale" required>' . $options . '</select></label>';
        if (!$resend && $grants) {
            $html .= '<div class="accountsAdmin-grants"><strong>Acceso inicial</strong><span>' . $this->icon('key') . $this->e(implode(', ', $grants)) . '</span></div>';
        }
        return $html . '<button type="submit" class="webadminAction webadminAction--primary">' . $this->icon('mail')
            . ($resend ? 'Reenviar invitación' : 'Enviar invitación') . '</button>'
            . $this->formFeedback() . '</form>' . ($resend ? '</details>' : '</section>');
    }

    private function aliasInput(string $value): string
    {
        return '<label class="accountsAdmin-alias">Alias interno (opcional)'
            . '<input name="admin_alias" maxlength="120" autocomplete="off" aria-describedby="accounts-alias-hint" value="' . $this->e($value) . '"></label>'
            . '<small id="accounts-alias-hint">Solo para administración. Evita nombres de menores y datos sensibles.</small>';
    }

    private function activity(AccountsAdminRuntime $runtime, array $account, bool $detail = false): string
    {
        $html = '<ul class="accountsAdmin-activity">';
        if ($detail) $html .= $this->milestone('Alta de la cuenta', $account['created_at'] ?? null);
        if ($runtime->accounts->acceptanceVersion() !== null || isset($account['accepted_at'])) {
            $html .= $this->milestone(
                'Condiciones y privacidad', $account['accepted_at'] ?? null,
                $detail && isset($account['accepted_version']) ? 'Versión ' . $account['accepted_version'] : '',
                $account['status'] === 'pending' ? 'Pendiente de aceptación' : 'Sin aceptación registrada'
            );
        }
        $html .= $this->milestone('Contraseña establecida', $account['password_set_at'] ?? null, '', 'Sin establecer');
        $html .= $this->milestone('Último acceso', $account['last_login_at'] ?? null, '', 'Sin acceso registrado');
        return $html . '</ul>';
    }

    private function milestone(string $label, ?int $timestamp, string $note = '', string $missing = 'Sin fecha'): string
    {
        $value = $timestamp === null ? $this->e($missing) : '<time datetime="' . gmdate('Y-m-d\TH:i:s\Z', $timestamp) . '">' . gmdate('d/m/Y H:i', $timestamp) . ' UTC</time>';
        $mark = $timestamp === null ? '<span aria-hidden="true">–</span>' : '<span aria-hidden="true" class="accountsAdmin-complete">✓</span>';
        return '<li>' . $mark . '<span>' . $this->e($label) . '</span><small>' . $value
            . ($note === '' ? '' : ' · ' . $this->e($note)) . '</small></li>';
    }

    private function permissionChecklist(AccountsAccessCatalog $catalog, array $selected): string
    {
        if ($catalog->entries() === []) return '<p>No hay accesos declarados para esta instalación.</p>';
        $html = '';
        foreach ($catalog->entries() as $code => $entry) $html .= '<div class="accountsAdmin-permission"><label class="accountsAdmin-check"><input type="checkbox" name="permissions[]" value="' . $this->e($code) . '"' . (in_array($code, $selected, true) ? ' checked' : '') . '><span><strong>' . $this->e($entry['label']) . '</strong><small>' . $this->e($code) . '</small></span></label>' . $this->permissionDetails($entry) . '</div>';
        foreach (array_diff($selected, $catalog->codes()) as $unknown) $html .= '<p>Acceso no declarado en el catálogo actual: <code>' . $this->e($unknown) . '</code>. Al guardar se conservarán sólo los accesos seleccionados disponibles.</p>';
        return $html;
    }
    private function permissionSummary(AccountsAccessCatalog $catalog, array $codes): string
    {
        if ($codes === []) return '<p>Esta cuenta no tiene accesos a zonas privadas.</p>';
        $html = '<ul>';
        foreach ($codes as $code) $html .= '<li>' . $this->e($catalog->entries()[$code]['label'] ?? $code) . '</li>';
        return $html . '</ul>';
    }
    private function permissionDetails(array $entry): string
    {
        $html = isset($entry['description']) && $entry['description'] !== '' ? '<p>' . $this->e($entry['description']) . '</p>' : '';
        if (empty($entry['paths'])) return $html;
        $html .= '<details class="accountsAdmin-routes"><summary>Ver páginas incluidas</summary>';
        foreach ($entry['paths'] as $locale => $paths) {
            foreach (is_array($paths) ? $paths : [$paths] as $path) $html .= '<p><span>' . $this->e(strtoupper($locale)) . '</span> <code>' . $this->e($path) . '</code></p>';
        }
        return $html . '</details>';
    }
    private function categories(string $base, AccountsAdminActor $actor, string $id, array $directory, array $input): string
    {
        $current = $directory['accounts'][$id];
        $editing = isset($input['new_category']);
        $selected = $editing ? ($input['categories'] ?? []) : $current['selected'];
        $revision = $editing ? $input['revision'] : $current['revision'];
        $html = '<section class="accountsAdmin-summary" id="accounts-categories" tabindex="-1" aria-labelledby="accounts-category-title">'
            . '<h2 id="accounts-category-title">Categorías de distribución</h2>'
            . '<p>Son internas y sirven para agrupar cuentas. Los permisos se gestionan por separado.</p>'
            . '<form class="accountsAdmin-form" data-accounts-admin-form method="post" action="' . $this->e($base . '/users/categories') . '">'
            . $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('id', $id) . $this->hidden('revision', (string)$revision);
        if ($directory['labels']) {
            $html .= '<fieldset><legend>Categorías de esta cuenta</legend><div class="accountsAdmin-categoryList">';
            foreach ($directory['labels'] as $key => $label) {
                $html .= '<label class="accountsAdmin-check"><input type="checkbox" name="categories[]" value="' . $this->e($key) . '"'
                    . (in_array($key, $selected, true) ? ' checked' : '') . '><span>' . $this->e($label) . '</span></label>';
            }
            $html .= '</div></fieldset>';
        }
        return $html . '<label>Nueva categoría (opcional)<input name="new_category" maxlength="60" autocomplete="off"'
            . ' aria-describedby="accounts-category-help" value="' . $this->e($input['new_category'] ?? '') . '"></label>'
            . '<small id="accounts-category-help">Al guardar se asignará a esta cuenta y podrás elegirla en otras. Evita nombres y datos personales.</small>'
            . '<button class="webadminAction webadminAction--primary" type="submit">Guardar categorías</button>'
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
        $roles = $title === 'Roles y accesos';
        return '<header class="accountsAdmin-header"><h1>' . $this->e($title) . '</h1>'
            . '<nav class="accountsAdmin-tabs" aria-label="Gestión de usuarios web"><a href="' . $this->e($base) . '"'
            . ($roles ? '' : ' aria-current="page"') . '>' . $this->icon('users') . 'Usuarios web</a>'
            . '<a href="' . $this->e($base . '/roles') . '"' . ($roles ? ' aria-current="page"' : '') . '>'
            . $this->icon('key') . 'Roles y accesos</a></nav></header>';
    }

    private function badge(string $status): string
    {
        $short = $status === 'pending' ? 'Pendiente<span class="webadminShell-visuallyHidden"> de activación</span>' : $this->status($status);
        return '<span class="accountsAdmin-badge" data-status="' . $this->e($status) . '">' . $short . '</span>';
    }

    private function document(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, string $title, string $body): string { return $this->shell->render($title, '<div class="accountsAdmin">' . $body . '</div>', $runtime->access->shell($actor, $runtime->basePath())); }
    private function identity(AccountsAdminActor $actor, string $id, string $version): string { return $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('id', $id) . $this->hidden('version', $version); }
    private function hidden(string $name, string $value): string { return '<input type="hidden" name="' . $this->e($name) . '" value="' . $this->e($value) . '">'; }
    private function status(string $value): string { return match ($value) { 'active' => 'Activo', 'pending' => 'Pendiente de activación', 'suspended' => 'Suspendido', default => 'Estado no disponible' }; }
    private function formFeedback(): string { return '<p data-accounts-admin-feedback role="status" tabindex="-1"></p>'; }
    private function feedback(string $message, bool $success, ?string $reload = null): string { return $message === '' ? '' : '<div class="accountsAdmin-feedback"><p role="' . ($success ? 'status' : 'alert') . '" tabindex="-1">' . $this->e($message) . '</p>' . ($reload !== null ? '<p><a href="' . $this->e($reload) . '">Cargar la versión guardada antes de continuar</a></p>' : '') . '</div>'; }
    private function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
