<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
final class AccountsAdminHtmlRenderer
{
    public function __construct(private readonly WebAdminShellRenderer $shell = new WebAdminShellRenderer()) {}
    public function index(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $items, int $total, int $page, int $perPage, string $search, string $status, array $input = [], string $message = ''): string
    {
        $base = $runtime->basePath();
        $track = $runtime->tracksActivation();
        $searchLabel = $track ? 'Buscar por alias, nombre o correo' : 'Buscar por nombre o correo';
        $html = $this->heading($base, 'Usuarios web') . '<p>Gestiona el acceso a las zonas privadas de la web. Estas cuentas son independientes de los usuarios que administran LiquidStack.</p>'
            . ($runtime->accounts->registrationMode() === 'invitation' ? '<p class="accountsAdmin-mode"><strong>Altas</strong> · Solo por invitación</p>' : '')
            . $this->feedback($message, false) . $this->invitation($runtime, $actor, $input)
            . '<form class="accountsAdmin-search" action="' . $this->e($base) . '" method="get"><label>' . $searchLabel . '<input type="search" name="q" maxlength="200" value="' . $this->e($search) . '"></label><label>Estado<select name="status">';
        foreach (['' => 'Todos', 'active' => 'Activo', 'pending' => 'Pendiente de activación', 'suspended' => 'Suspendido'] as $value => $label) $html .= '<option value="' . $value . '"' . ($value === $status ? ' selected' : '') . '>' . $label . '</option>';
        $html .= '</select></label><button class="webadminAction" type="submit">Buscar</button><a href="' . $this->e($base) . '">Limpiar filtros</a></form><p role="status">' . $total . ($total === 1 ? ' cuenta encontrada.' : ' cuentas encontradas.') . '</p>';
        if ($items === []) $html .= '<p>No hay cuentas para estos filtros.</p>';
        else {
            $html .= '<div class="accountsAdmin-tableScroll" role="region" aria-label="Cuentas web" tabindex="0"><table><thead><tr><th scope="col">Cuenta</th><th scope="col">Estado</th>'
                . ($track ? '<th scope="col">Activación y acceso</th>' : '')
                . '<th scope="col">Roles</th><th scope="col">Gestión</th></tr></thead><tbody>';
            foreach ($items as $item) {
                $name = $item['display_name'] === '' ? '' : '<strong>' . $this->e($item['display_name']) . '</strong><br>';
                $alias = $track && ($item['admin_alias'] ?? '') !== '' ? '<small>Alias · ' . $this->e($item['admin_alias']) . '</small>' : '';
                $html .= '<tr><td>' . $name . $this->e($item['email']) . $alias . '</td><td>' . $this->status($item['status']) . '</td>'
                    . ($track ? '<td>' . $this->activity($runtime, $item) . '</td>' : '')
                    . '<td>' . $this->e(implode(', ', $item['roles'])) . ($item['roles'] === [] ? 'Sin roles' : '') . '</td><td><a href="' . $this->e($base . '/user?' . http_build_query(['id' => $item['id']])) . '">Gestionar<span class="webadminShell-visuallyHidden"> ' . $this->e($item['email']) . '</span></a></td></tr>';
            }
            $html .= '</tbody></table></div>';
        }
        $html .= '<nav class="accountsAdmin-pagination" aria-label="Páginas de usuarios">';
        if ($page > 1) $html .= '<a href="' . $this->e($base . '?' . http_build_query(['q' => $search, 'status' => $status, 'page' => $page - 1])) . '">Anterior</a>';
        $html .= '<span>Página ' . $page . '</span>';
        if ($page * $perPage < $total) $html .= '<a href="' . $this->e($base . '?' . http_build_query(['q' => $search, 'status' => $status, 'page' => $page + 1])) . '">Siguiente</a>';
        return $this->document($runtime, $actor, 'Usuarios web', $html . '</nav>');
    }
    public function user(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $account, array $state, array $roles, array $input = [], string $message = '', bool $success = false, bool $canSuspend = false, bool $conflict = false): string
    {
        $base = $runtime->basePath(); $id = $account['id'];
        $version = (string)($input['version'] ?? $state['version']);
        $selected = $input['roles'] ?? $state['roles'];
        $direct = $input['permissions'] ?? $state['direct_permissions'];
        $name = $account['display_name'] === '' ? '' : '<dt>Nombre</dt><dd>' . $this->e($account['display_name']) . '</dd>';
        $html = $this->heading($base, 'Gestionar cuenta web') . '<dl class="accountsAdmin-account">' . $name . '<dt>Correo</dt><dd>' . $this->e($account['email']) . '</dd><dt>Estado</dt><dd>' . $this->status($account['status']) . '</dd></dl>' . $this->feedback($message, $success, $conflict ? $base . '/user?' . http_build_query(['id' => $id]) : null);
        if ($runtime->tracksActivation()) {
            $html .= '<section><h2>Activación y acceso</h2>' . $this->activity($runtime, $account, true)
                . '<p>El último acceso indica cuándo se inició sesión por última vez. La sesión puede haberse cerrado desde entonces.</p></section>'
                . '<form class="accountsAdmin-search" data-accounts-admin-form method="post" action="' . $this->e($base . '/users/alias') . '">'
                . $this->identity($actor, $id, $version) . $this->aliasInput($input['admin_alias'] ?? $account['admin_alias'] ?? '')
                . '<button type="submit" class="webadminAction">Guardar alias</button>' . $this->formFeedback() . '</form>';
        }
        if ($account['status'] === 'pending') $html .= $this->invitation($runtime, $actor, ['email' => $account['email']], true);
        $html .= '<form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/users/roles') . '" method="post">' . $this->identity($actor, $id, $version) . '<fieldset><legend>Roles de la cuenta</legend><p>Los roles reúnen accesos que se pueden reutilizar en diferentes cuentas.</p>';
        if ($roles === []) $html .= '<p>No hay roles disponibles. <a href="' . $this->e($base . '/roles') . '">Crear un rol</a>.</p>';
        foreach ($roles as $role) $html .= '<label class="accountsAdmin-check"><input type="checkbox" name="roles[]" value="' . $this->e($role['code']) . '"' . (in_array($role['code'], $selected, true) ? ' checked' : '') . '><span><strong>' . $this->e($role['label']) . '</strong><small>' . $this->e($role['code']) . '</small></span></label>';
        $html .= '</fieldset><button class="webadminAction webadminAction--primary" type="submit">Guardar roles</button>' . $this->formFeedback() . '</form>';
        $html .= '<section><h2>Accesos efectivos</h2><p>Son la suma de los roles y los accesos individuales. Quitar un rol no elimina un acceso individual que conceda lo mismo.</p>' . $this->permissionSummary($runtime->catalog, $state['effective_permissions']) . '</section>';
        $html .= '<form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/users/permissions') . '" method="post">' . $this->identity($actor, $id, $version) . '<fieldset><legend>Accesos individuales</legend><p>Se añaden a los roles. Usa esta opción para excepciones de una cuenta concreta.</p>' . $this->permissionChecklist($runtime->catalog, $direct) . '</fieldset><button class="webadminAction" type="submit">Guardar accesos individuales</button>' . $this->formFeedback() . '</form>';
        if ($canSuspend) {
            $suspended = $account['status'] === 'suspended';
            if ($account['status'] === 'pending' && $runtime->invitationLocales() !== []) {
                $html .= '<p>Al suspender esta cuenta también se anulará la invitación pendiente.</p>';
            }
            $html .= '<section><h2>' . ($suspended ? 'Reactivar cuenta' : 'Suspender cuenta') . '</h2><p>' . ($suspended ? 'La cuenta recuperará su estado de acceso. Si no tiene credencial local, seguirá pendiente de activación.' : 'La suspensión impide el acceso y cierra las sesiones de esta cuenta. Sus roles se conservan.') . '</p><form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . ($suspended ? '/users/resume' : '/users/suspend')) . '" method="post">' . $this->identity($actor, $id, $version) . '<button class="webadminAction" type="submit">' . ($suspended ? 'Reactivar cuenta' : 'Suspender cuenta') . '</button>' . $this->formFeedback() . '</form></section>';
        }
        return $this->document($runtime, $actor, 'Gestionar cuenta web', $html);
    }
    public function roles(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $roles, ?array $editing = null, array $input = [], string $message = '', bool $success = false, bool $conflict = false): string
    {
        $base = $runtime->basePath(); $stored = $editing ?? ['code' => '', 'label' => '', 'permissions' => [], 'revision' => 0, 'usage_count' => 0];
        $form = array_replace($stored, $input);
        $reloadCode = $stored['code'] !== '' ? $stored['code'] : (string)($input['code'] ?? '');
        $html = $this->heading($base, 'Roles y accesos') . '<p>Define qué zonas privadas puede usar cada rol. Estos roles no conceden acceso al panel de administración.</p>' . $this->feedback($message, $success, $conflict && $reloadCode !== '' ? $base . '/roles?' . http_build_query(['role' => $reloadCode]) : null) . '<div class="accountsAdmin-roleLayout"><section><h2>Roles disponibles</h2><a href="' . $this->e($base . '/roles') . '">Crear nuevo rol</a>';
        if ($roles === []) $html .= '<p>Todavía no hay roles.</p>';
        else {
            $html .= '<ul class="accountsAdmin-roleList">';
            foreach ($roles as $role) $html .= '<li><a href="' . $this->e($base . '/roles?' . http_build_query(['role' => $role['code']])) . '"><strong>' . $this->e($role['label']) . '</strong></a><small>' . $this->e($role['code']) . ' · ' . $role['usage_count'] . ' cuentas</small></li>';
            $html .= '</ul>';
        }
        $html .= '</section><section><h2>' . ($stored['revision'] > 0 ? 'Editar rol' : 'Nuevo rol') . '</h2><form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/roles/save') . '" method="post">' . $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('revision', (string)$form['revision']) . '<label>Código del rol<input name="code" required maxlength="64" pattern="[a-z][a-z0-9._\-]{0,63}" value="' . $this->e((string)$form['code']) . '"' . ($stored['revision'] > 0 ? ' readonly' : '') . '></label><p>Usa un código estable en minúsculas, por ejemplo socio o participante.</p><label>Nombre visible<input name="label" required maxlength="120" value="' . $this->e((string)$form['label']) . '"></label><fieldset><legend>Accesos del rol</legend>' . $this->permissionChecklist($runtime->catalog, $form['permissions']) . '</fieldset><button class="webadminAction webadminAction--primary" type="submit">Guardar rol</button>' . $this->formFeedback() . '</form>';
        if ($stored['revision'] > 0) {
            $html .= '<h3>Eliminar rol</h3>';
            if ($stored['usage_count'] > 0) $html .= '<p>Este rol está asignado a ' . $stored['usage_count'] . ' cuentas. Retíralo de esas cuentas antes de eliminarlo.</p>';
            else $html .= '<form class="accountsAdmin-form" data-accounts-admin-form action="' . $this->e($base . '/roles/delete') . '" method="post">' . $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('code', $stored['code']) . $this->hidden('revision', (string)$form['revision']) . '<label class="accountsAdmin-check"><input type="checkbox" name="confirm" value="delete" required><span>Confirmo que quiero eliminar este rol sin asignaciones.</span></label><button class="webadminAction" type="submit">Eliminar rol</button>' . $this->formFeedback() . '</form>';
        }
        return $this->document($runtime, $actor, 'Roles y accesos', $html . '</section></div>');
    }
    public function failure(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, int $status, string $message): string
    {
        return $this->document($runtime, $actor, 'Gestión de cuentas', $this->heading($runtime->basePath(), 'Gestión de cuentas') . '<p role="alert">' . $this->e($message) . '</p><p><a href="' . $this->e($runtime->basePath()) . '">Volver a las cuentas web</a></p>');
    }
    private function invitation(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, array $input, bool $resend = false): string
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
            ? 'La persona recibirá un enlace para elegir su contraseña.'
            : 'La persona recibirá un enlace para elegir su contraseña, aceptar las condiciones de uso y confirmar que ha leído la información de privacidad.';
        $detail = $resend ? 'El enlace anterior dejará de funcionar. Los permisos se conservarán.'
            : $instruction . '</p><p><strong>Acceso inicial</strong> · ' . $this->e(implode(', ', $grants));
        return '<section><h2>' . ($resend ? 'Invitación pendiente' : 'Invitar a la zona privada') . '</h2><p>' . $detail . '</p>'
            . '<form class="accountsAdmin-search" data-accounts-admin-form method="post" action="' . $this->e($runtime->basePath() . '/users/invite') . '">'
            . $this->hidden('csrf', $actor->csrfToken())
            . '<label>Correo electrónico<input type="email" name="email" required maxlength="254" autocomplete="off" value="' . $this->e($input['email'] ?? '') . '"' . ($resend ? ' readonly' : '') . '></label>'
            . (!$resend && $runtime->tracksActivation() ? $this->aliasInput($input['admin_alias'] ?? '') : '')
            . '<label>Idioma del correo<select name="locale" required>' . $options . '</select></label>'
            . '<button type="submit" class="webadminAction webadminAction--primary">' . ($resend ? 'Reenviar invitación' : 'Enviar invitación') . '</button>'
            . $this->formFeedback() . '</form></section>';
    }

    private function aliasInput(string $value): string
    {
        return '<label class="accountsAdmin-alias">Alias interno (opcional)'
            . '<small id="accounts-alias-hint">Solo para administración. Evita nombres de menores y datos sensibles.</small>'
            . '<input name="admin_alias" maxlength="120" autocomplete="off" aria-describedby="accounts-alias-hint" value="' . $this->e($value) . '"></label>';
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
        foreach ($codes as $code) $html .= '<li>' . $this->e($catalog->entries()[$code]['label'] ?? $code) . ' <code>' . $this->e($code) . '</code></li>';
        return $html . '</ul>';
    }
    private function permissionDetails(array $entry): string
    {
        $html = isset($entry['description']) && $entry['description'] !== '' ? '<p>' . $this->e($entry['description']) . '</p>' : '';
        foreach ($entry['paths'] ?? [] as $locale => $paths) {
            foreach (is_array($paths) ? $paths : [$paths] as $path) $html .= '<p><span>' . $this->e(strtoupper($locale)) . '</span> <code>' . $this->e($path) . '</code></p>';
        }
        return $html;
    }
    private function heading(string $base, string $title): string { return '<h1>' . $this->e($title) . '</h1><nav class="accountsAdmin-tabs" aria-label="Gestión de usuarios web"><a href="' . $this->e($base) . '">Usuarios web</a><a href="' . $this->e($base . '/roles') . '">Roles y accesos</a></nav>'; }
    private function document(AccountsAdminRuntime $runtime, AccountsAdminActor $actor, string $title, string $body): string { return $this->shell->render($title, '<div class="accountsAdmin">' . $body . '</div>', $runtime->access->shell($actor, $runtime->basePath())); }
    private function identity(AccountsAdminActor $actor, string $id, string $version): string { return $this->hidden('csrf', $actor->csrfToken()) . $this->hidden('id', $id) . $this->hidden('version', $version); }
    private function hidden(string $name, string $value): string { return '<input type="hidden" name="' . $this->e($name) . '" value="' . $this->e($value) . '">'; }
    private function status(string $value): string { return match ($value) { 'active' => 'Activo', 'pending' => 'Pendiente de activación', 'suspended' => 'Suspendido', default => 'Estado no disponible' }; }
    private function formFeedback(): string { return '<p data-accounts-admin-feedback role="status" tabindex="-1"></p>'; }
    private function feedback(string $message, bool $success, ?string $reload = null): string { return $message === '' ? '' : '<div class="accountsAdmin-feedback"><p role="' . ($success ? 'status' : 'alert') . '" tabindex="-1">' . $this->e($message) . '</p>' . ($reload !== null ? '<p><a href="' . $this->e($reload) . '">Cargar la versión guardada antes de continuar</a></p>' : '') . '</div>'; }
    private function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
