<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Security\EmailAddress;
use DomainException;
use JsonException;
use SensitiveParameter;

/** One shape for autosave, explicit save, review, enqueue and reuse. */
final class MessageDraft
{
    private const ID = '/\A[a-f0-9]{32}\z/';

    public static function submit(CommunicationStore $store, string $actor, #[SensitiveParameter] array $post): array
    {
        $action = $post['action'] ?? null;
        $id = $post['id'] ?? null;
        $revision = $post['revision'] ?? null;
        if (!in_array($action, ['save','delete'], true)
            || !is_string($id) || !preg_match(self::ID, $id)
            || !is_string($revision) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $revision)) {
            throw new DomainException('Revisa la operación y la versión del borrador.');
        }
        $current = (int)$revision;
        if ($action === 'delete') {
            return $store->save('draft',$actor,['id'=>$id,'revision'=>$current+1,'removed'=>true],[],true);
        }
        $entry = self::read($post['payload'] ?? '', $store->catalog($actor));
        $entry['id'] = $id;
        $entry['revision'] = $current+1;
        return $store->save('draft',$actor,$entry,array_column($entry['files'],'id'));
    }

    public static function read(#[SensitiveParameter] string $raw, array $catalog): array
    {
        if (!is_string($raw) || strlen($raw) > 524288) {
            throw new DomainException('Revisa el tamaño del borrador.');
        }
        try {
            $payload = json_decode($raw, false, 12, JSON_THROW_ON_ERROR);
            if (!is_object($payload) || !is_object($payload->audience ?? null)
                || strlen(json_encode($payload->audience, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 65536
                || !is_object($payload->versions ?? null) || !is_array($payload->attachments ?? null)
                || !in_array($payload->step ?? null, [0,1,2], true) || !in_array($payload->lang ?? null, ['eu','es'], true)) {
                throw new DomainException('Revisa los datos del borrador.');
            }
        } catch (JsonException) {
            throw new DomainException('No se pudo interpretar el borrador.');
        }
        $selection = self::audience($payload->audience);
        $origin = self::line($payload->origin ?? null);
        foreach ($payload->attachments as $fileId) {
            if (!is_string($fileId) || !preg_match(self::ID, $fileId)) {
                throw new DomainException('Revisa los archivos adjuntos.');
            }
        }
        $input = ['attachments'=>$payload->attachments];
        foreach (['eu','es'] as $lang) {
            $version = $payload->versions->$lang ?? null;
            $input['subject_'.$lang] = self::line($version->subject ?? null);
            $input['html_'.$lang] = $version->html ?? null;
            if (!is_string($input['html_'.$lang])) throw new DomainException('Revisa el texto del borrador.');
        }
        // El contrato del editor de correo ya reconstruye el HTML y valida las imágenes privadas,
        // los adjuntos, el número de elementos y el peso por idioma. No se resuelven destinatarios.
        $draft = MailDraft::read($input, $catalog);
        $versions = [];
        foreach (['eu','es'] as $lang) {
            $versions[$lang] = ['subject'=>$draft['subject_'.$lang], 'html'=>$draft['html_'.$lang]];
        }
        $files = [];
        foreach ($draft['files_eu'] + $draft['files_es'] as $fileId=>$file) {
            $files[] = ['id'=>$fileId, 'name'=>$file['name'], 'size'=>$file['size'], 'kind'=>$file['kind']];
        }
        $data = [
            'audience'=>$selection, 'versions'=>$versions, 'attachments'=>$draft['attachments'],
            'step'=>$payload->step, 'lang'=>$payload->lang, 'origin'=>$origin,
        ];
        return compact('data','files');
    }

    private static function audience(#[SensitiveParameter] object $input): array
    {
        $invalid = new DomainException('Revisa las cuentas y las direcciones seleccionadas.');
        $mode = $input->mode ?? null;
        $match = $input->match ?? 'any';
        $language = $input->language ?? 'eu';
        if (!in_array($mode,[0,1,2,3],true) || !in_array($match,['any','every'],true)
            || !in_array($language,['eu','es'],true)) throw $invalid;
        $scope = compact('mode','match','language');
        foreach (['tags','manual','additions','excluded'] as $key) {
            $list = $input->$key ?? [];
            if (!is_array($list) || count($list)>5000) throw $invalid;
            foreach ($list as $item) {
                if (!is_string($item) || preg_match('/[\p{C}]/u',$item) || strlen($item)>254) throw $invalid;
            }
            $scope[$key] = array_values(array_unique($list));
        }
        $entries = $input->external ?? [];
        if (!is_array($entries) || count($entries)>250) throw $invalid;
        $external = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || count($entry)!==2 || !is_string($entry[0])
                || !in_array($entry[1],['eu','es'],true)) throw $invalid;
            try {
                $email = EmailAddress::fromString(strtolower($entry[0]))->value();
            } catch (\InvalidArgumentException) {
                throw $invalid;
            }
            if (isset($external[$email]) || !str_contains(explode('@',$email)[1] ?? '', '.')) throw $invalid;
            $external[$email] = [$email,$entry[1]];
        }
        $scope['external'] = array_values($external);
        if (!empty($input->missing)) $scope['missing'] = max(1,min(5000,(int)$input->missing));
        return $scope;
    }

    private static function line(#[SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || mb_strlen($value,'UTF-8') > 150 || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value)) {
            throw new DomainException('El asunto y el título de origen admiten hasta 150 caracteres en una línea.');
        }
        return $value;
    }
}
