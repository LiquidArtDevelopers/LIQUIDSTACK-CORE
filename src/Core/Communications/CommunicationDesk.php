<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\Accounts\Http\Admin\{AccountsAdminActor,AccountsAdminDenied,AccountsAdminRuntime};
use App\Core\Http\{Request,Response};
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Http\{WebAdminHttpResponseFactory,WebAdminShellContext,WebAdminShellRenderer,WebAdminUi};
use DomainException;

final class CommunicationDesk
{
    public function __construct(private readonly AccountsAdminRuntime $runtime,
        private readonly ModuleRuntimeContext $context, private readonly WebAdminHttpResponseFactory $responses,
        private readonly string $path) {}

    private function json(array $data, int $status=200): Response
    {
        return $this->responses->plain($status,json_encode($data,JSON_THROW_ON_ERROR),['Content-Type'=>'application/json; charset=utf-8']);
    }

    public function handle(Request $request, AccountsAdminActor $actor, Communications $service, CampaignAudience $audience,
        CampaignQueue $queue, bool $settings): Response
    {
        $store = $queue->workspace();
        $user = $actor->publicId;
        $csrf = $actor->csrfToken();
        if ($request->method()==='POST') {
            try {
                $result = [];
                $this->runtime->activity->confirm($this->runtime->access,$actor,
                    function () use ($request,$actor,$service,$audience,$queue,$settings,$store,&$result): int {
                        $result = $this->change($request,$actor,$service,$audience,$queue,$settings,$store);
                        return 1;
                    });
                return $this->json($result);
            } catch (DomainException $e) {
                return $this->json(['error'=>$e->getMessage()], $e->getCode()===409 ? 409 : 422);
            }
        }
        if ($request->query('view')==='file') {
            $file = $store->file($user,(string)$request->query('id'));
            if (!$file) return $this->responses->plain(404,'');
            $disposition = $file['kind']==='image' ? 'inline' : 'attachment';
            return $this->responses->plain(200,$file['bytes'],['Content-Type'=>$file['mime'],
                'Content-Disposition'=>$disposition."; filename*=UTF-8''".rawurlencode($file['name'])]);
        }
        if ($request->query('view')==='activity') {
            return $this->json(CommunicationsView::activity([...$queue->recentEvents(), ...$this->runtime->activity->recent()]));
        }
        if ($request->query('view')==='record') {
            $detail = $queue->detail((int)$request->query('id'));
            if (!$detail) return $this->json([],404);
            foreach ($detail['recipients'] as &$recipient) {
                $recipient['info'] = CommunicationsView::reason($recipient['reason'] ?? '');
            }
            unset($recipient);
            $detail['reusable'] = true;
            try {
                $store->verifyFiles($user,array_column($detail['campaign']['files'] ?? [],'id'));
            } catch (DomainException) {
                $detail['reusable'] = false;
            }
            $detail['controls'] = CommunicationsView::controls(htmlspecialchars($this->path,ENT_QUOTES,'UTF-8'),$csrf,$detail);
            return $this->json($detail);
        }
        $shell = $this->runtime->access->shell($actor, $this->path);
        $context = new WebAdminShellContext($shell->basePath(), $shell->logoutCsrf(), $shell->activePath(),
            $shell->showUsersLink(), $shell->moduleNavigation(), $shell->inspectorHtml(), DeskView::assets(), $shell->brand);
        $sender = $settings ? $service->sender()->current() : null;
        $directory = $audience->directory();
        $directory['accounts'] = array_map(static fn(array $p): array => $p + ['name'=>$p['label']],$directory['people']);
        unset($directory['people']);
        foreach ($directory['categories'] as &$category) $category['name']=$category['label'];
        unset($category);
        $content = DeskView::render($this->path,$csrf,$directory,$store->entries('draft',$user),$store->entries('post'),
            $queue->history(100),$sender,$store->find('signature','','common'),$service->worker(),$service->language);
        $page = (new WebAdminShellRenderer())->render(WebAdminUi::text('Comunicaciones','Komunikazioak'),$content,$context);
        return $this->responses->html(200,$page,['Referrer-Policy'=>'same-origin'],allowEditorRequests:true);
    }

    private function change(Request $request, AccountsAdminActor $actor, Communications $service, CampaignAudience $audience,
        CampaignQueue $queue, bool $settings, CommunicationStore $store): array
    {
        $user = $actor->publicId;
        $post = $request->formParams();
        $action = $post['action'];
        if ($action==='save-post') return PrivatePost::submit($store,$user,$post,$audience->directory());
        if ($action==='delete-post') {
            if (($post['confirm'] ?? '')!=='1' || !preg_match('/\A[a-f0-9]{32}\z/',$post['id'] ?? '')
                || !preg_match('/\A[1-9][0-9]{0,9}\z/',$post['revision'] ?? '')) throw new DomainException('Confirma la retirada.');
            return $store->save('post',$user,['id'=>$post['id'],'revision'=>(int)$post['revision']+1],[],true);
        }
        if ($action==='upload') {
            $upload = $request->uploadedFile('file');
            if (!$upload) throw new DomainException('Selecciona el archivo.');
            return $store->upload($user, MailFiles::prepare($upload,$post['filename'] ?? '',$post['kind'] ?? ''));
        }
        if ($action==='save' || $action==='delete') return MessageDraft::submit($store,$user,$post);
        $payload = $post['payload'] ?? '';
        $test = ($post['test'] ?? '')==='1';
        if (($test || $action==='signature') && (!$settings || !$this->runtime->activity->managesSender($actor))) {
            throw new AccountsAdminDenied();
        }
        if ($action==='signature') {
            if (!preg_match('/\A[0-9]{1,10}\z/',$post['revision'] ?? '') || strlen($payload)>24000) {
                throw new DomainException('Comprueba la firma y su tamaño.');
            }
            $clean = MailRichText::clean($payload,$store->catalog($user));
            $enabled = ($post['enabled'] ?? '')==='1';
            if (count($clean['images'])>1 || ($enabled && trim($clean['text'])==='' && !$clean['images'])) {
                throw new DomainException('Escribe la firma. Puedes añadir un logotipo.');
            }
            return $store->save('signature',$user,['id'=>'common','revision'=>(int)$post['revision']+1,
                'enabled'=>$enabled,'html'=>$clean['html']],$clean['images']);
        }
        $sender = $service->senderEnabled ? Communications::identity($service->sender()->current()) : null;
        $campaign = RichDelivery::prepare($store,$user,$payload,$sender,$test);
        $recipients = $audience->recipients($campaign);
        $campaign = RichDelivery::validate($campaign,$recipients);
        $key = $this->context->environment()['LIQUIDSTACK_WEBADMIN_SECURITY_KEY'] ?? '';
        $csrf = $actor->csrfToken();
        $quota = $queue->quotaResumesAt();
        $wait = $campaign + ['allowWait'=>true];
        if ($action==='check-mail') {
            $signature = CampaignDraft::sign($key,$csrf,$quota ? $wait : $campaign,$recipients);
            $addresses = array_map(static fn(array $row): array => [$row['email'],$row['language']],$recipients);
            return compact('signature','quota','addresses','sender') + ['footer'=>$campaign['signatureHtml']];
        }
        $id = $post['id'] ?? '';
        $allowWait = CampaignDraft::matches($id,$key,$csrf,$wait,$recipients);
        if ($action!=='queue-mail' || ($post['confirm'] ?? '')!=='1'
            || (!$allowWait && !CampaignDraft::matches($id,$key,$csrf,$campaign,$recipients))) {
            throw new DomainException('Ha cambiado el mensaje o la audiencia. Vuelve a revisar antes de confirmar.',409);
        }
        return ['queued'=>$queue->enqueue($id,$user,$campaign,$recipients,$allowWait)];
    }
}
