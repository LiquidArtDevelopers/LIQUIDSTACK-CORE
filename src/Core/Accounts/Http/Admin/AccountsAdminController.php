<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\Accounts\AccountsService;
use App\Core\Accounts\Domain\{InvalidProfile,ProfileConflict};
use App\Core\Accounts\Domain\{AccountRole,AdmissionConflict,InvalidAdminAlias,MailDeliveryFailed,RateLimitExceeded,RoleConflict,InvalidRole};
use App\Core\Accounts\Http\AccountsHttpResponseFactory;
use App\Core\Http\{Request,Response};
use App\Core\WebAdmin\Http\WebAdminHttpResponseFactory;
use App\Core\WebAdmin\Security\ConstantTime;
use Throwable;
final class AccountsAdminController
{
    private readonly WebAdminHttpResponseFactory $responses;
    public function __construct(private readonly AccountsAdminRuntime $runtime, private readonly AccountsAdminRequestPolicy $policy = new AccountsAdminRequestPolicy(), private readonly AccountsAdminHtmlRenderer $renderer = new AccountsAdminHtmlRenderer()) { $this->responses = new WebAdminHttpResponseFactory($runtime->webadmin); }
    public function handle(string $operation, Request $request): Response
    {
        if (!$this->policy->accepts($operation, $request)) return $this->responses->plain(400, 'Bad request');
        $actor = $this->runtime->access->resolve($request);
        if ($actor instanceof Response) return $request->method() === 'HEAD' ? $actor->withoutBody() : $actor;
        if ($operation === 'invite' && !$this->runtime->invitationLocales()) return $this->responses->plain(404, 'Not found');
        if ($operation === 'alias' && !$this->runtime->tracksActivation()) return $this->responses->plain(404, 'Not found');
        if ((in_array($operation, ['categories','catalog'], true) || $request->query('category', '') !== '') && !$this->runtime->categories) return $this->responses->plain(404, 'Not found');
        if ($operation === 'invite' && !$this->runtime->tracksActivation() && $request->form('admin_alias') !== null) return $this->responses->plain(400, 'Bad request');
        if ($request->method() === 'HEAD') {
            try {
                $missing = $operation === 'user' && $this->runtime->roles->account((string)$request->query('id')) === null
                    || $operation === 'roles' && $request->query('role') !== null && $this->runtime->roles->role((string)$request->query('role')) === null;
                return $this->html($missing ? 404 : 200, '');
            } catch (Throwable) { return $this->html(503, ''); }
        }
        if ($request->method() === 'GET') return $this->read($operation, $request, $actor);
        $input = $request->formParams();
        if (!ConstantTime::equals($actor->csrfToken(), (string)$request->form('csrf', ''))) return $this->failure($operation, $request, $actor, 403, WebAdminUi::text(
            'El formulario ha caducado. Revisa los datos y vuelve a enviarlo.',
            'Inprimakia iraungi da. Egiaztatu datuak eta bidali berriro.'
        ), $input);
        $capabilities = in_array($operation, ['suspend', 'resume', 'deleteAccount'], true) ? [AccountsAdminAccess::MANAGE, AccountsAdminAccess::SUSPEND] : [AccountsAdminAccess::MANAGE];
        if (array_filter($capabilities, fn(string $cap): bool => !$this->runtime->access->can($actor, $cap)) !== []) return $this->failure($operation, $request, $actor, 403, WebAdminUi::text(
            'No tienes permiso para esta operación.',
            'Ez duzu eragiketa hau egiteko baimenik.'
        ), $input);
        $guard = fn() => $this->runtime->access->authorizeMutation($actor, $capabilities);
        try {
            switch ($operation) {
                case 'invite':
                    $email = AccountsService::canonicalEmail($input['email'] ?? '');
                    if ($email === null || !in_array($input['locale'] ?? null, $this->runtime->invitationLocales(), true)) {
                        return $this->failure($operation, $request, $actor, 422, WebAdminUi::text(
                            'Revisa la dirección de correo y el idioma de la invitación.',
                            'Egiaztatu helbide elektronikoa eta gonbidapenaren hizkuntza.'
                        ), $input);
                    }
                    $service = ($this->runtime->invitationService)();
                    $id = $service->invite($email, $input['locale'], $this->runtime->catalog->invitationPermissions(), $guard, $input['admin_alias'] ?? '');
                    $redirect = $this->userPath($id) . '&invited=1';
                    break;
                case 'alias':
                    $this->runtime->roles->setAdminAlias($input['id'], $input['admin_alias'], (int)$input['version'], $guard);
                    $redirect = $this->userPath($input['id']) . '&alias_saved=1';
                    break;
                case 'catalog':
                    $this->runtime->categories->edit($input['category'], $input['label'], (int)$input['revision'], $input['versions'] ?? [],
                        $input['checked'] ?? [], isset($input['remove']), $guard);
                    $redirect = $this->runtime->basePath();
                    break;
                case 'categories':
                    $locale = $input['mail_locale'] ?? null;
                    if ($locale !== null && $locale !== '' && !in_array($locale, $this->runtime->accounts->locales(), true)) throw new InvalidProfile();
                    $this->runtime->categories->replace($input['id'], $input['categories'] ?? [], $input['new_category'], (int)$input['revision'], $guard, $locale);
                    $redirect = $this->userPath($input['id']) . '&categories_saved=1';
                    break;
                case 'assign':
                    $this->runtime->roles->assignRoles((string)$input['id'], $input['roles'] ?? [], (int)$input['version'], $guard);
                    $redirect = $this->userPath((string)$input['id'], true); break;
                case 'direct':
                    $this->runtime->roles->setDirectPermissions((string)$input['id'], $input['permissions'] ?? [], (int)$input['version'], $guard);
                    $redirect = $this->userPath((string)$input['id'], true); break;
                case 'suspend': case 'resume':
                    $method = $operation === 'suspend' ? 'suspendAccount' : 'resumeAccount';
                    $this->runtime->roles->{$method}((string)$input['id'], (int)$input['version'], $guard);
                    $redirect = $this->userPath((string)$input['id'], true); break;
                case 'deleteAccount':
                    $email = AccountsService::canonicalEmail($input['confirm_email'] ?? '');
                    if (($input['confirm'] ?? null) !== 'delete' || $email === null) {
                        return $this->failure($operation, $request, $actor, 422, WebAdminUi::text(
                            'Escribe el correo de la cuenta y confirma la eliminación definitiva.',
                            'Idatzi kontuaren helbide elektronikoa eta berretsi kontua behin betiko ezabatu nahi duzula.'
                        ), $input);
                    }
                    $account = $this->runtime->roles->account($input['id']);
                    if ($account === null || $account['status'] !== 'suspended' || $account['auth_version'] !== (int)$input['version']) {
                        throw new RoleConflict();
                    }
                    if ($email !== $account['email']) {
                        return $this->failure($operation, $request, $actor, 422, WebAdminUi::text(
                            'El correo no coincide con el de la cuenta que quieres eliminar.',
                            'Helbidea ez dator bat ezabatu nahi duzun kontuarenarekin.'
                        ), $input);
                    }
                    $this->runtime->roles->deleteAccount($input['id'], (int)$input['version'], $email, $guard);
                    $redirect = $this->runtime->basePath() . '?deleted=1';
                    break;
                case 'saveRole':
                    $role = (int)$input['revision'] === 0
                        ? $this->runtime->roles->createRole((string)$input['code'], (string)($input['label'] ?? ''), $input['permissions'] ?? [], $guard)
                        : $this->runtime->roles->updateRole((string)$input['code'], (int)$input['revision'], (string)($input['label'] ?? ''), $input['permissions'] ?? [], $guard);
                    $redirect = $this->runtime->basePath() . '/roles?' . http_build_query(['role' => $role->code(), 'saved' => '1']); break;
                case 'deleteRole':
                    if (($input['confirm'] ?? null) !== 'delete') return $this->failure($operation, $request, $actor, 422, WebAdminUi::text(
                        'Confirma que quieres eliminar el rol.',
                        'Berretsi rola ezabatu nahi duzula.'
                    ), $input);
                    $this->runtime->roles->deleteRole((string)$input['code'], (int)$input['revision'], $guard);
                    $redirect = $this->runtime->basePath() . '/roles?deleted=1'; break;
                default: return $this->responses->plain(404, 'Not found');
            }
            return $this->policy->wantsJson($request) ? (new AccountsHttpResponseFactory())->json(200, ['ok' => true, 'redirect_url' => $redirect]) : $this->responses->redirect($redirect);
        } catch (Throwable $error) {
            if ($error instanceof AccountsAdminDenied) {
                $message = WebAdminUi::text('La autorización ha cambiado. No se han guardado los cambios.', 'Baimena aldatu da. Aldaketak ez dira gorde.');
                return $this->policy->wantsJson($request)
                    ? (new AccountsHttpResponseFactory())->json(403, ['ok' => false, 'message' => $message])
                    : $this->html(403, $this->renderer->failure($this->runtime, $actor, 403, $message));
            }
            [$status, $message] = match (true) {
                $error instanceof AdmissionConflict => [409, WebAdminUi::text(
                    'Esa cuenta ya está activa o suspendida. Solo se puede reenviar una invitación pendiente.',
                    'Kontua aktibo edo etenda dago dagoeneko. Zain dauden gonbidapenak bakarrik bidal daitezke berriro.'
                )],
                $error instanceof InvalidAdminAlias => [422, WebAdminUi::text(
                    'Revisa el alias interno. Admite hasta 120 caracteres en una línea, sin etiquetas HTML.',
                    'Egiaztatu barneko ezizena. Gehienez 120 karaktere idatzi lerro bakarrean, HTML etiketarik gabe.'
                )],
                $error instanceof ProfileConflict => [409, WebAdminUi::text(
                    'Otra persona ha cambiado las categorías. Revisa la versión guardada antes de continuar.',
                    'Beste norbaitek kategoriak aldatu ditu. Jarraitu aurretik, berrikusi gordetako bertsioa.'
                )],
                $error instanceof InvalidProfile => [422, WebAdminUi::text(
                    'Usa nombres distintos de hasta 60 caracteres en una línea. Cada cuenta admite hasta 32 categorías.',
                    'Erabili izen desberdinak, gehienez 60 karakterekoak eta lerro bakarrean. Kontu bakoitzak 32 kategoria izan ditzake gehienez.'
                )],
                $error instanceof RateLimitExceeded => [429, WebAdminUi::text(
                    'Se han enviado demasiadas invitaciones a esta dirección. Vuelve a intentarlo más tarde.',
                    'Gonbidapen gehiegi bidali dira helbide honetara. Saiatu berriro geroago.'
                )],
                $error instanceof MailDeliveryFailed => [503, WebAdminUi::text(
                    'El envío ha fallado. La cuenta sigue pendiente y el enlace no es válido. Puedes reenviar la invitación.',
                    'Ezin izan da mezua bidali. Kontua zain dago oraindik eta esteka baliogabea da. Gonbidapena berriro bidal dezakezu.'
                )],
                $operation === 'deleteAccount' && $error instanceof RoleConflict => [409, WebAdminUi::text(
                    'La cuenta ha cambiado o está en uso. Revisa su estado antes de continuar. Solo se puede eliminar una cuenta suspendida.',
                    'Kontua aldatu da edo erabiltzen ari da. Egiaztatu egoera jarraitu aurretik. Etendako kontuak bakarrik ezaba daitezke.'
                )],
                $error instanceof RoleConflict => [409, WebAdminUi::text(
                    'El registro ha cambiado o está en uso. Conserva tus cambios y carga la versión guardada antes de continuar.',
                    'Erregistroa aldatu da edo erabiltzen ari da. Gorde zure aldaketak eta kargatu gordetako bertsioa jarraitu aurretik.'
                )],
                $error instanceof InvalidRole => [422, WebAdminUi::text(
                    'Revisa el código, el nombre y los accesos seleccionados. Sólo se permiten los accesos declarados para esta web.',
                    'Egiaztatu kodea, izena eta hautatutako sarbideak. Webgune honetarako zehaztutako sarbideak bakarrik erabil daitezke.'
                )],
                default => [503, WebAdminUi::text(
                    'No se ha podido completar la operación. No se han confirmado los cambios.',
                    'Ezin izan da eragiketa amaitu. Aldaketak ez dira berretsi.'
                )],
            };
            return $this->failure($operation, $request, $actor, $status, $message, $input);
        }
    }
    private function read(string $operation, Request $request, AccountsAdminActor $actor): Response
    {
        try {
            if ($operation === 'index') {
                $search = (string)$request->query('q', ''); $status = (string)$request->query('status', '');
                $category = (string)$request->query('category', '');
                $page = $this->runtime->roles->listAccounts($search, $status, (int)$request->query('page', '1'), 30, $category);
                $directory = $this->runtime->categories?->directory(array_column($page->items(), 'id'));
                return $this->html(200, $this->renderer->index($this->runtime, $actor, $page->items(), $page->total(), $page->page(), $page->perPage(), $search, $status, deleted: $request->query('deleted') === '1', directory: $directory, category: $category));
            }
            if ($operation === 'user') {
                if ($request->query('invited') === '1' && $this->runtime->invitationLocales() !== []) {
                    $account = $this->runtime->roles->account((string)$request->query('id'));
                    if ($account !== null && $account['status'] === 'pending') {
                        return $this->html(200, $this->renderer->invited($this->runtime, $actor, $account));
                    }
                }
                $message = match (true) {
                    $request->query('categories_saved') === '1' && $this->runtime->categories !== null => WebAdminUi::text('Categorías guardadas.', 'Kategoriak gorde dira.'),
                    $request->query('alias_saved') === '1' && $this->runtime->tracksActivation() => WebAdminUi::text('Alias interno guardado.', 'Barneko ezizena gorde da.'),
                    $request->query('saved') === '1' => WebAdminUi::text(
                        'Cambios guardados. Las sesiones de la cuenta se han actualizado.',
                        'Aldaketak gorde dira. Kontuaren saioak eguneratu dira.'
                    ),
                    default => '',
                };
                return $this->userResponse(200, $actor, (string)$request->query('id'), [], $message, $message !== '');
            }
            $editing = $request->query('role') === null ? null : $this->runtime->roles->role((string)$request->query('role'));
            if ($request->query('role') !== null && $editing === null) return $this->html(404, $this->renderer->failure($this->runtime, $actor, 404, WebAdminUi::text('El rol ya no está disponible.', 'Rola ez dago jada erabilgarri.')));
            $message = $request->query('saved') === '1' ? WebAdminUi::text('Rol guardado.', 'Rola gorde da.') : ($request->query('deleted') === '1' ? WebAdminUi::text('Rol eliminado.', 'Rola ezabatu da.') : '');
            return $this->html(200, $this->renderer->roles($this->runtime, $actor, $this->roles(), $editing === null ? null : $this->role($editing), message: $message, success: $message !== ''));
        } catch (Throwable) { return $this->html(503, $this->renderer->failure($this->runtime, $actor, 503, WebAdminUi::text(
            'La gestión de cuentas no está disponible temporalmente.',
            'Kontuen kudeaketa ez dago erabilgarri une honetan.'
        ))); }
    }
    private function failure(string $operation, Request $request, AccountsAdminActor $actor, int $status, string $message, array $input): Response
    {
        $roleOperation = in_array($operation, ['saveRole', 'deleteRole'], true);
        $reload = $roleOperation ? $this->runtime->basePath() . '/roles?' . http_build_query(['role' => (string)($input['code'] ?? '')]) : $this->userPath((string)($input['id'] ?? ''));
        if ($operation === 'invite' || $operation === 'catalog') $reload = $this->runtime->basePath();
        if ($this->policy->wantsJson($request)) return (new AccountsHttpResponseFactory())->json($status, ['ok' => false, 'message' => $message, 'csrf_token' => $actor->csrfToken(), 'reload_url' => $status === 409 ? $reload : null]);
        try {
            if ($operation === 'catalog') return $this->html($status, $this->renderer->failure($this->runtime, $actor, $status, $message));
            if ($operation === 'invite') {
                $page = $this->runtime->roles->listAccounts('', '', 1, 30);
                $directory = $this->runtime->categories?->directory(array_column($page->items(), 'id'));
                return $this->html($status, $this->renderer->index($this->runtime, $actor, $page->items(), $page->total(), 1, 30, '', '', $input, $message, directory: $directory));
            }
            if (!$roleOperation) return $this->userResponse($status, $actor, (string)($input['id'] ?? ''), $input, $message, false, $status === 409);
            $editing = (int)($input['revision'] ?? 0) > 0 ? $this->runtime->roles->role((string)($input['code'] ?? '')) : null;
            return $this->html($status, $this->renderer->roles($this->runtime, $actor, $this->roles(), $editing === null ? null : $this->role($editing), $input, $message, false, $status === 409));
        } catch (Throwable) { return $this->html($status, $this->renderer->failure($this->runtime, $actor, $status, $message)); }
    }
    private function userResponse(int $status, AccountsAdminActor $actor, string $id, array $input = [], string $message = '', bool $success = false, bool $conflict = false): Response
    {
        $account = $this->runtime->roles->account($id);
        if ($account === null) return $this->html(404, $this->renderer->failure($this->runtime, $actor, 404, WebAdminUi::text('La cuenta ya no está disponible.', 'Kontua ez dago jada erabilgarri.')));
        $state = $this->runtime->roles->accountRoles($id);
        $view = ['version' => $state->authVersion(), 'roles' => $state->roles(), 'direct_permissions' => $state->directPermissions(), 'effective_permissions' => $state->effectivePermissions()];
        $view['categories'] = $this->runtime->categories?->directory([$id]);
        return $this->html($status, $this->renderer->user($this->runtime, $actor, $account, $view, $this->roles(), $input, $message, $success, $this->runtime->access->can($actor, AccountsAdminAccess::SUSPEND), $conflict));
    }
    private function roles(): array { return array_map($this->role(...), $this->runtime->roles->roles()); }
    private function html(int $status, string $body): Response
    {
        return $this->responses->html($status, $body, [
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
            'Referrer-Policy' => 'same-origin',
        ]);
    }
    private function role(AccountRole $role): array { return ['code' => $role->code(), 'label' => $role->label(), 'permissions' => $role->permissions(), 'revision' => $role->revision(), 'usage_count' => $role->usageCount()]; }
    private function userPath(string $id, bool $saved = false): string { return $this->runtime->basePath() . '/user?' . http_build_query(['id' => $id] + ($saved ? ['saved' => '1'] : [])); }
}
