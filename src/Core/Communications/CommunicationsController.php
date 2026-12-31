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
    private bool $canConfigure = false;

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
            $this->canConfigure = $service->senderEnabled && $this->runtime->activity->managesSender($actor);
            $view = $request->query('view', 'desk');
            if (($request->method()==='POST' && CampaignDraft::isDeskAction($request->form('action')))
                || ($request->method()==='GET' && in_array($view,['desk','record','file','activity'],true))) {
                if (!$actor->publicId) throw new AccountsAdminDenied();
                return (new CommunicationDesk($this->runtime,$this->context,$this->responses,$this->path))
                    ->handle($request,$actor,$service,$audience,$queue,$this->canConfigure);
            }
            $editingSender = $request->method() === 'POST'
                ? in_array($request->form('action'), ['saveSender','resetSender'], true)
                : $request->query('view') === 'sender';
            if ($request->method() === 'POST' && in_array($request->form('action'), ['pause','resume','cancel','retry'], true)) {
                return $this->control($actor, $request, $queue, $service);
            }
            if ($editingSender) {
                if (!$this->canConfigure) throw new AccountsAdminDenied();
                return $this->settings($actor, $request, $queue, $service);
            }
            if ($request->method() === 'POST') return $this->post($request, $actor, $queue, $audience, $service);
            $view = $request->query('view', 'history');
            if ($view === 'compose') {
                $draft = [];
                $changes = [];
                if ($request->query('reuse') !== null) {
                    $id = (int) $request->query('reuse');
                    $draft = $queue->detail($id)['campaign'] ?? null;
                    if (!$draft) return $this->responses->plain(404, WebAdminUi::text('Comunicado no disponible.', 'Jakinarazpena ez dago erabilgarri.'));
                    $sender = $service->senderEnabled ? Communications::identity($service->sender()->current()) : null;
                    $changes = $queue->reuseChanges($id, $audience->recipients($draft), $sender);
                }
                return $this->compose($actor, $audience, $draft, changes: $changes);
            }
            if ($view === 'detail') {
                $detail = $queue->detail((int) $request->query('id'));
                if (!$detail) return $this->responses->plain(404, WebAdminUi::text('Comunicado no disponible.', 'Jakinarazpena ez dago erabilgarri.'));
                return $this->page($actor, compact('view','detail') + ['quota'=>$queue->quotaResumesAt()]);
            }
            if ($view !== 'history') return $this->responses->plain(404, WebAdminUi::text('Página no disponible.', 'Orrialdea ez dago erabilgarri.'));
            $history = [...$queue->history(100), ...$queue->recentEvents(), ...$this->runtime->activity->recent()];
            usort($history, static fn(array $a, array $b) => strcmp($b['createdAt'], $a['createdAt']));
            return $this->page($actor, compact('view','history') + ['worker'=>$service->worker(), 'quota'=>$queue->quotaResumesAt()]);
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

    private function control(AccountsAdminActor $actor, Request $request, CampaignQueue $queue, Communications $service): Response
    {
        $id = (int) $request->form('id');
        $action = $request->form('action');
        try {
            $this->runtime->activity->confirm($this->runtime->access, $actor, function () use ($id, $action, $queue, $service, $request): int {
                if (in_array($action, ['retry','cancel'], true) && $request->form('confirm') !== '1') {
                    throw new \DomainException(WebAdminUi::text('Confirma la acción.', 'Berretsi eragiketa.'));
                }
                if ($action === 'retry') {
                    $reviewed = $queue->detail($id)['campaign']['sender'] ?? null;
                    $current = $service->senderEnabled ? Communications::identity($service->sender()->current()) : null;
                    if ($reviewed !== $current) throw new \DomainException(WebAdminUi::text(
                        'Ha cambiado el remitente. Reutiliza el comunicado y revisa de nuevo sus destinatarios.',
                        'Bidaltzailea aldatu da. Berrerabili jakinarazpena eta berrikusi hartzaileak.'
                    ));
                }
                $queue->control($id, $action, $request->form('revision'));
                return $id;
            });
            if ($request->header('accept')==='application/json') return $this->json(['saved'=>true]);
            return $this->responses->redirect($this->path . '?view=detail&id=' . $id);
        } catch (\DomainException $e) {
            if ($request->header('accept')==='application/json') return $this->json(['error'=>$e->getMessage()],422);
            $detail = $queue->detail($id);
            if (!$detail) return $this->responses->plain(404, WebAdminUi::text('Comunicado no disponible.', 'Jakinarazpena ez dago erabilgarri.'));
            return $this->page($actor, ['view'=>'detail', 'detail'=>$detail,'error'=>$e->getMessage(), 'quota'=>$queue->quotaResumesAt()]);
        }
    }

    private function settings(AccountsAdminActor $actor, Request $request, CampaignQueue $queue, Communications $service): Response
    {
        $sender = $service->sender();
        $error = '';
        if ($request->method() === 'POST') {
            try {
                $this->runtime->activity->confirm($this->runtime->access, $actor, function () use ($actor, $sender, $request, $queue): int {
                    if (!$this->runtime->activity->managesSender($actor)) throw new AccountsAdminDenied();
                    $queue->changeSender(static function () use ($sender, $request): void {
                        if ($request->form('action') === 'resetSender') {
                            if ($request->form('confirm') !== '1') throw new \DomainException(WebAdminUi::text(
                                'Confirma que quieres restaurar la cuenta del panel.', 'Berretsi paneleko kontua berrezarri nahi duzula.'
                            ));
                            $sender->reset((string) $request->form('id'));
                        } else {
                            $sender->save($request->formParams());
                        }
                    });
                    return 1;
                });
                if ($request->header('accept')==='application/json') {
                    return $this->json(['form'=>SenderView::render($this->path,$actor->csrfToken(),$sender->current())]);
                }
                return $this->responses->redirect($this->path . '?view=sender&saved=1');
            } catch (\DomainException $e) {
                $error = $e->getMessage();
                if ($request->header('accept')==='application/json') return $this->json(['error'=>$error],422);
            }
        }
        return $this->page($actor, [
            'view'=>'sender', 'sender'=>$sender->current(), 'error'=>$error,
            'notice'=>$request->query('saved') === '1' ? WebAdminUi::text('Cuenta guardada.', 'Kontua gorde da.') : '',
        ]);
    }

    private function post(Request $request, AccountsAdminActor $actor, CampaignQueue $queue, CampaignAudience $audience, Communications $service): Response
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
        if ($service->senderEnabled) $draft['sender'] = Communications::identity($service->sender()->current());
        $csrf = $actor->csrfToken();
        $error = '';
        // Bind acceptance of the wait to this exact preview. Nothing is trusted from an extra form flag.
        $waitDraft = $draft + ['allowWait'=>true];
        if ($action === 'confirm') {
            $id = (string) $request->form('id', '');
            $allowWait = CampaignDraft::matches($id, $key, $csrf, $waitDraft, $recipients);
            if ($request->form('confirm') !== '1') {
                $error = WebAdminUi::text('Confirma que has revisado los destinatarios y el contenido.', 'Berretsi hartzaileak eta edukia berrikusi dituzula.');
            } elseif (!$allowWait && !CampaignDraft::matches($id, $key, $csrf, $draft, $recipients)) {
                $error = WebAdminUi::text(
                    'La revisión ha caducado o ha cambiado el contenido, el remitente o la lista de destinatarios. Comprueba esta versión antes de confirmar.',
                    'Berrikuspena iraungi da edo edukia, bidaltzailea edo hartzaileen zerrenda aldatu da. Egiaztatu bertsio hau berretsi aurretik.'
                );
            } else {
                if (!$actor->publicId) throw new AccountsAdminDenied();
                try {
                    $number = $this->runtime->activity->confirm($this->runtime->access, $actor,
                        static function () use ($id, $actor, $draft, $recipients, $queue, $service, $allowWait): int {
                            if ($service->senderEnabled && $draft['sender'] !== Communications::identity($service->sender()->current())) {
                                throw new AccountsAdminDenied();
                            }
                            return $queue->enqueue($id, $actor->publicId, $draft, $recipients, $allowWait);
                        });
                    return $this->responses->redirect($this->path . '?view=detail&id=' . $number);
                } catch (\DomainException $e) {
                    $error = $e->getMessage();
                }
            }
        }
        $quota = $queue->quotaResumesAt();
        $review = ['id'=>CampaignDraft::sign($key, $csrf, $quota ? $waitDraft : $draft, $recipients),
            'recipients'=>$recipients, 'quota'=>$quota];
        return $this->page($actor, ['view'=>'review'] + compact('draft','review','error'));
    }

    private function compose(AccountsAdminActor $actor, CampaignAudience $audience, array $draft, string $error = '', array $changes = []): Response
    {
        return $this->page($actor, ['view'=>'compose','directory'=>$audience->directory()] + compact('draft','error','changes'));
    }

    private function json(array $data, int $status=200): Response
    {
        return $this->responses->plain($status,json_encode($data,JSON_THROW_ON_ERROR),['Content-Type'=>'application/json; charset=utf-8']);
    }

    private function page(AccountsAdminActor $actor, array $vm): Response
    {
        $shell = $this->runtime->access->shell($actor, $this->path);
        $assets = new WebAdminPageAssets(['/assets/modules/webadmin/webadmin-communications.css'],
            ['/assets/modules/webadmin/webadmin-communications.js']);
        $context = new WebAdminShellContext($shell->basePath(), $shell->logoutCsrf(), $shell->activePath(),
            $shell->showUsersLink(), $shell->moduleNavigation(), $shell->inspectorHtml(), $assets, $shell->brand);
        $html = CommunicationsView::render($this->path, $actor->csrfToken(), ['canCompose'=>true, 'canConfigure'=>$this->canConfigure] + $vm);
        // A native form with no-referrer produces Origin: null, rejected by Accounts.
        $page = (new WebAdminShellRenderer())->render(WebAdminUi::text('Comunicados', 'Jakinarazpenak'), $html, $context);
        return $this->responses->html(200, $page, ['Referrer-Policy' => 'same-origin'],
            allowEditorRequests: ($vm['view'] ?? '') === 'detail');
    }
}
