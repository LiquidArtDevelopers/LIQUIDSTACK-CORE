<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\Accounts\Http\Admin\{AccountsAdminActor,AccountsAdminDenied,AccountsAdminRuntime};
use App\Core\Http\{Request,Response};
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Http\{WebAdminHttpResponseFactory,WebAdminPageAssets,WebAdminShellContext,WebAdminShellRenderer,WebAdminUi};
use InvalidArgumentException;
use Throwable;

final class CommunicationsController
{
    private readonly WebAdminHttpResponseFactory $responses;
    private readonly string $path;

    public function __construct(private readonly AccountsAdminRuntime $runtime, private readonly ModuleRuntimeContext $context)
    {
        $this->responses = new WebAdminHttpResponseFactory($runtime->webadmin);
        $this->path = $runtime->webadmin->basePath() . '/communications';
    }

    public function handle(Request $request): Response
    {
        $actor = $this->runtime->access->resolve($request);
        if ($actor instanceof Response) return $request->method() === 'HEAD' ? $actor->withoutBody() : $actor;
        if ($request->method() === 'HEAD') return $this->responses->html(200, '');
        if ($request->method() === 'POST' && !hash_equals($actor->csrfToken(), (string) $request->form('csrf', ''))) {
            return $this->responses->plain(403, WebAdminUi::text(
                'El formulario ha caducado. Vuelve a abrir Comunicados.',
                'Inprimakia iraungi egin da. Ireki berriro Jakinarazpenak atala.'
            ));
        }
        try {
            $service = new Communications($this->context);
            $audience = $service->audience($this->runtime);
            $queue = $service->queue();
            if ($request->method() === 'POST') return $this->post($request, $actor, $queue, $audience);
            $view = $request->query('view', 'history');
            if ($view === 'compose') {
                $draft = [];
                if ($request->query('reuse') !== null) {
                    $draft = $queue->detail((int) $request->query('reuse'))['campaign'] ?? null;
                    if (!$draft) return $this->responses->plain(404, WebAdminUi::text('Comunicado no disponible.', 'Jakinarazpena ez dago erabilgarri.'));
                }
                return $this->compose($actor, $audience, $draft);
            }
            if ($view === 'detail') {
                $detail = $queue->detail((int) $request->query('id'));
                if (!$detail) return $this->responses->plain(404, WebAdminUi::text('Comunicado no disponible.', 'Jakinarazpena ez dago erabilgarri.'));
                return $this->page($actor, compact('view','detail'));
            }
            if ($view !== 'history') return $this->responses->plain(404, WebAdminUi::text('Página no disponible.', 'Orrialdea ez dago erabilgarri.'));
            $history = [...$queue->history(100), ...$queue->recentEvents(), ...$this->runtime->activity->recent()];
            usort($history, static fn(array $a, array $b) => strcmp($b['createdAt'], $a['createdAt']));
            return $this->page($actor, compact('view','history'));
        } catch (AccountsAdminDenied) {
            return $this->responses->plain(403, WebAdminUi::text(
                'Vuelve a entrar para gestionar comunicados.',
                'Hasi saioa berriro jakinarazpenak kudeatzeko.'
            ));
        } catch (Throwable) {
            return $this->responses->plain(503, WebAdminUi::text(
                'No se ha podido completar la operación. Comprueba el historial de Comunicados antes de repetir un envío.',
                'Ezin izan da eragiketa burutu. Begiratu jakinarazpenen historia berriro bidali aurretik.'
            ));
        }
    }

    private function post(Request $request, AccountsAdminActor $actor, CampaignQueue $queue, CampaignAudience $audience): Response
    {
        $draft = CampaignDraft::from($request->formParams());
        $action = $request->form('action');
        if ($action === 'edit') return $this->compose($actor, $audience, $draft);
        try {
            CampaignDraft::validate($draft);
        } catch (InvalidArgumentException $e) {
            return $this->compose($actor, $audience, $draft, $e->getMessage());
        }
        $recipients = $audience->recipients($draft);
        if (!$recipients) {
            return $this->compose($actor, $audience, $draft, WebAdminUi::text(
                'La selección no contiene cuentas con acceso vigente. Revisa los destinatarios.',
                'Hautatutako kontuek ez dute sarbidea indarrean. Berrikusi hartzaileak.'
            ));
        }
        $key = $this->context->environment()['LIQUIDSTACK_WEBADMIN_SECURITY_KEY'] ?? '';
        $csrf = $actor->csrfToken();
        $error = '';
        if ($action === 'confirm') {
            $id = (string) $request->form('id', '');
            if ($request->form('confirm') !== '1') {
                $error = WebAdminUi::text('Confirma que has revisado los destinatarios y el contenido.', 'Berretsi hartzaileak eta edukia berrikusi dituzula.');
            } elseif (!CampaignDraft::matches($id, $key, $csrf, $draft, $recipients)) {
                $error = WebAdminUi::text(
                    'La revisión ha caducado o ha cambiado el contenido o la lista de destinatarios. Comprueba esta versión antes de confirmar.',
                    'Berrikuspena iraungi da edo edukia edo hartzaileen zerrenda aldatu da. Egiaztatu bertsio hau berretsi aurretik.'
                );
            } else {
                if (!$actor->publicId) throw new AccountsAdminDenied();
                $number = $this->runtime->activity->confirm($this->runtime->access, $actor,
                    static fn(): int => $queue->enqueue($id, $actor->publicId, $draft, $recipients));
                return $this->responses->redirect($this->path . '?view=detail&id=' . $number);
            }
        }
        $review = ['id'=>CampaignDraft::sign($key, $csrf, $draft, $recipients), 'recipients'=>$recipients];
        return $this->page($actor, ['view'=>'review'] + compact('draft','review','error'));
    }

    private function compose(AccountsAdminActor $actor, CampaignAudience $audience, array $draft, string $error = ''): Response
    {
        return $this->page($actor, ['view'=>'compose','directory'=>$audience->directory()] + compact('draft','error'));
    }

    private function page(AccountsAdminActor $actor, array $vm): Response
    {
        $shell = $this->runtime->access->shell($actor, $this->path);
        $assets = new WebAdminPageAssets(['/assets/modules/webadmin/webadmin-communications.css'],
            ['/assets/modules/webadmin/webadmin-communications.js']);
        $context = new WebAdminShellContext($shell->basePath(), $shell->logoutCsrf(), $shell->activePath(),
            $shell->showUsersLink(), $shell->moduleNavigation(), $shell->inspectorHtml(), $assets, $shell->brand);
        $html = CommunicationsView::render($this->path, $actor->csrfToken(), ['canCompose'=>true] + $vm);
        return $this->responses->html(200, (new WebAdminShellRenderer())->render(WebAdminUi::text('Comunicados', 'Jakinarazpenak'), $html, $context));
    }
}
