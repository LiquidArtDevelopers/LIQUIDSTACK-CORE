<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\Accounts\AccountsCategories;
use App\Core\Http\Request;
use App\Core\WebAdmin\Http\WebAdminUi;
use InvalidArgumentException;
use SensitiveParameter;

/** The preview travels as form data. Confirmations bind it to a session and an exact audience. */
final class CampaignDraft
{
    public static function isDeskAction(mixed $action): bool
    {
        return in_array($action, ['save','delete','save-post','delete-post','upload','signature','check-mail','queue-mail'],true);
    }

    public static function accepts(Request $request): bool
    {
        if (!$request->isValid()) return false;
        if ($request->method()==='POST' && !$request->queryParams() && self::isDeskAction($request->form('action'))) {
            $input = $request->formParams();
            foreach ($input as $key=>$value) {
                if (!is_string($value) || !in_array($key,['csrf','action','payload','id','revision','kind','filename','confirm','test','enabled'],true)
                    || strlen($value)>($key==='payload'?524288:512)) return false;
            }
            if (!isset($input['csrf'])) return false;
            if ($input['action']==='upload') {
                return $request->isMultipartFormData() && $request->bodySize() <= MailFiles::LIMIT+65536
                    && array_keys($request->uploadedFiles()) === ['file'] && !isset($input['payload']);
            }
            return !$request->uploadedFiles() && $request->bodySize() <= 1600000
                && ($request->isMultipartFormData()
                    || strtolower(trim(explode(';',$request->header('content-type') ?? '')[0])) === 'application/x-www-form-urlencoded');
        }
        if ( $request->bodySize() > 160000 || $request->uploadedFiles() || $request->isMultipartFormData()) {
            return false;
        }
        if (in_array($request->method(), ['GET', 'HEAD'], true)) {
            if ($request->formParams() || $request->body() !== '') return false;
            foreach ($request->queryParams() as $key => $value) {
                if (!is_string($value) || !in_array($key, ['view','id','reuse','queued','saved'], true) || strlen($value) > ($key === 'id' ? 32 : 24)) return false;
            }
            return true;
        }
        if ($request->method() !== 'POST' || $request->queryParams()
            || strtolower(trim(explode(';', $request->header('content-type') ?? '')[0])) !== 'application/x-www-form-urlencoded') {
            return false;
        }
        $input = $request->formParams();
        if (in_array($input['action'] ?? '', ['pause','resume','cancel','retry'], true)) {
            return !array_diff(array_keys($input), ['action','id','csrf','revision','confirm'])
                && is_string($input['csrf'] ?? null) && is_string($input['id'] ?? null)
                && preg_match('/\A[1-9]\d{0,16}\z/', $input['id']) === 1
                && is_string($input['revision'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $input['revision']) === 1
                && (!isset($input['confirm']) || $input['confirm'] === '1');
        }
        if (in_array($input['action'] ?? '', ['saveSender', 'resetSender'], true)) {
            $allowed = $input['action'] === 'saveSender'
                ? ['action','id','csrf','name','from','reply','signature','host','port','encryption','username','password']
                : ['action','id','csrf','confirm'];
            foreach ($input as $key => $value) {
                if (!is_string($value) || strlen($value) > 4096 || !in_array($key, $allowed, true)) return false;
            }
            return isset($input['id'], $input['csrf']);
        }
        if (!in_array($input['action'] ?? '', ['edit', 'review', 'confirm'], true)) return false;
        foreach ($input as $key => $value) {
            if (in_array($key, ['people', 'categories'], true)) {
                if (!is_array($value) || !array_is_list($value) || count($value) > ($key === 'people' ? 400 : 100)) return false;
                foreach ($value as $item) {
                    if ($key === 'people'
                        ? (!is_string($item) || !preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $item))
                        : !AccountsCategories::validKey($item)) return false;
                }
            } elseif (!is_string($value) || !in_array($key, ['csrf','action','id','scope','subject','body','confirm'], true)) {
                return false;
            }
        }
        return true;
    }

    public static function from(array $input): array
    {
        $scope = $input['scope'] ?? 'selection';
        $categories = $scope === 'all' ? [] : array_values(array_unique($input['categories'] ?? []));
        $people = $scope === 'all' ? [] : array_values(array_unique($input['people'] ?? []));
        sort($categories, SORT_STRING);
        sort($people, SORT_STRING);
        $subject = trim($input['subject'] ?? '');
        $body = trim(str_replace(["\r\n", "\r"], "\n", $input['body'] ?? ''));
        return compact('subject', 'body', 'scope', 'categories', 'people');
    }

    public static function validate(array $draft): void
    {
        if (!in_array($draft['scope'], ['all', 'selection'], true)
            || ($draft['scope'] === 'selection' && !$draft['categories'] && !$draft['people'])) {
            throw new InvalidArgumentException(WebAdminUi::text(
                'Elige al menos una categoría o una cuenta.',
                'Hautatu gutxienez kategoria bat edo kontu bat.'
            ));
        }
        if (!preg_match('/\A[^\p{C}\r\n]{1,150}\z/u', $draft['subject']) || strlen($draft['subject']) > 255) {
            throw new InvalidArgumentException(WebAdminUi::text(
                'Escribe un asunto más breve, en una sola línea.',
                'Idatzi gai laburrago bat, lerro bakarrean.'
            ));
        }
        if ($draft['body'] === '' || !mb_check_encoding($draft['body'], 'UTF-8') || mb_strlen($draft['body'], 'UTF-8') > 10000
            || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $draft['body'])) {
            throw new InvalidArgumentException(WebAdminUi::text(
                'Escribe un mensaje de hasta 10.000 caracteres.',
                'Idatzi gehienez 10.000 karaktereko mezu bat.'
            ));
        }
    }

    public static function sign(
        #[SensitiveParameter] string $key,
        #[SensitiveParameter] string $csrf,
        array $draft, array $recipients, ?string $challenge = null
    ): string {
        if ($key === '' || $csrf === '') throw new \RuntimeException('Missing signing material.');
        $challenge ??= time() . '.' . bin2hex(random_bytes(16));
        $data = json_encode(['communications/v1', $csrf, $challenge, $draft, $recipients], JSON_THROW_ON_ERROR);
        return $challenge . '.' . hash_hmac('sha256', $data, $key);
    }

    public static function matches(string $id, #[SensitiveParameter] string $key, #[SensitiveParameter] string $csrf,
        array $draft, array $recipients): bool
    {
        if (!preg_match('/\A([0-9]{10})\.([a-f0-9]{32})\.[a-f0-9]{64}\z/', $id, $parts)) return false;
        if ((int) $parts[1] > time() || (int) $parts[1] < time() - 1800) return false;
        return hash_equals(self::sign($key, $csrf, $draft, $recipients, $parts[1] . '.' . $parts[2]), $id);
    }
}
