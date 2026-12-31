<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Mail\WebAdminMailMessage;
use DomainException;
use SensitiveParameter;

/** Freeze safe HTML, language variants, signature and checksums, never upload paths or SMTP secrets. */
final class RichDelivery
{
    public static function prepare(CommunicationStore $store, string $actor, #[SensitiveParameter] string $payload,
        ?array $sender, bool $test): array
    {
        $catalog = $store->catalog($actor);
        $draft = MessageDraft::read($payload, $catalog);
        $data = $draft['data'];
        $signature = $store->find('signature', '', 'common');
        $signatureHtml = ($signature['enabled'] ?? false) ? $signature['html'] : '';
        $images = MailRichText::clean($signatureHtml,$catalog)['images'];
        $used = array_merge(array_column($draft['files'],'id'),$images);
        $store->verifyFiles($actor,$used);
        $assets = array_intersect_key($catalog,array_flip($used));
        ksort($assets);
        $files = array_values($assets);
        $campaign = [
            'versions'=>$data['versions'], 'audience'=>$data['audience'], 'attachments'=>$data['attachments'],
            'signatureHtml'=>$signatureHtml, 'assets'=>$assets, 'files'=>$files, 'test'=>$test,
            'scope'=>'selection', 'people'=>[], 'categories'=>[],
        ];
        if ($sender !== null) $campaign['sender'] = $sender;
        return $campaign;
    }

    public static function validate(array $campaign, #[SensitiveParameter] array $recipients): array
    {
        if (!$recipients || count($recipients)>250 || ($campaign['test'] && count($recipients)>2)) {
            throw new DomainException($campaign['test'] ? 'Selecciona uno o dos destinatarios para la prueba.' :
                'Selecciona entre 1 y 250 destinatarios.');
        }
        $assets = $campaign['assets'];
        $signature = MailRichText::forMail($campaign['signatureHtml'],$assets,true);
        $summary = [];
        foreach (array_unique(array_column($recipients,'language')) as $language) {
            $version = $campaign['versions'][$language];
            $body = MailRichText::forMail($version['html'],$assets);
            $subject = trim($version['subject']);
            if ($subject === '' || strlen($subject)>255 || trim($body['text']) === '') {
                throw new DomainException("Revisa el asunto y el mensaje en $language.");
            }
            $ids = array_unique([...$body['images'], ...$signature['images'], ...$campaign['attachments']]);
            if (array_sum(array_column(array_intersect_key($assets, array_flip($ids)), 'size')) > 10 * 1024 * 1024) {
                throw new DomainException('El mensaje con la firma no puede superar 10 MiB.');
            }
            $summary += ['subject'=>$subject,'body'=>$body['text']];
        }
        return $campaign + $summary;
    }

    public static function message(CommunicationStore $store, #[SensitiveParameter] array $campaign,
        #[SensitiveParameter] array $recipient, string $name): WebAdminMailMessage
    {
        $lang = $recipient['language'];
        $version = $campaign['versions'][$lang];
        $assets = $campaign['assets'];
        $body = MailRichText::forMail($version['html'],$assets);
        $signature = MailRichText::forMail($campaign['signatureHtml'],$assets,true);
        $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        if ($signature['html'] === '') {
            $signature['text'] = $campaign['sender']['signature'] ?? '';
            $signature['html'] = nl2br($escape($signature['text']),false);
        }
        $subject = trim($version['subject']);
        $html = '<!doctype html><html lang="'.$lang.'"><meta charset="utf-8"><body>'
            .'<div style="max-width:640px;margin:auto;padding:24px;color:#182c31;font:16px/1.6 Arial,sans-serif">'
            .'<p style="font-weight:bold">'.$escape($name).'</p><h1 style="font-size:24px">'.$escape($subject).'</h1>'
            .$body['html'].($signature['html'] === '' ? '' : '<hr>'.$signature['html']).'</div></body></html>';
        $attachments = [];
        foreach (array_unique([...$body['images'], ...$signature['images'], ...$campaign['attachments']]) as $id) {
            $file = $store->archived($id,$assets[$id]['checksum']);
            $attachments[] = ['name'=>$file['name'],'mime'=>$file['mime'],'bytes'=>$file['bytes'],
                'cid'=>$file['kind']==='image' ? $id.'@inline' : ''];
        }
        return new WebAdminMailMessage($recipient['email'],null,$subject,trim($body['text']."\n\n".$signature['text']),$html,
            ($campaign['sender']['reply'] ?? '') ?: null,$attachments);
    }
}
