<?php

declare(strict_types=1);

namespace App\Core\Forms;

use App\Core\Http\Request;
use App\Core\Http\Response;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Soporte opcional de moduleContactMessage01. El consumidor registra GET y POST,
 * inicia la sesión y decide qué hacer con un mensaje válido.
 */
final class ContactMessageForm
{
    private const LIMITS = ['name' => 100, 'email' => 254, 'phone' => 30, 'message' => 2000];
    private const HTTP_STATUS = [
        'sent' => 200, 'expired' => 409, 'invalid' => 422, 'limited' => 429,
        'uncertain' => 502, 'unavailable' => 503,
    ];
    private const HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    /**
     * @param array<string,string> $returnPaths Rutas locales por idioma, sin consulta ni fragmento.
     * @param Closure(array<string,string>,string):string $deliver Devuelve sent, uncertain o unavailable.
     * @param null|Closure(array<string,string>,string):list<string> $validate Reglas adicionales por campo.
     */
    public function __construct(
        private readonly string $id,
        private readonly string $origin,
        private readonly array $returnPaths,
        private readonly Closure $deliver,
        private readonly ?Closure $validate = null,
        private readonly bool $phone = false,
        private readonly int $maxAttempts = 3,
        private readonly int $windowSeconds = 600
    ) {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $id)
            || !filter_var($origin, FILTER_VALIDATE_URL)
            || !preg_match('~^https?://[^/?#@\s]+$~D', $origin)
            || !$returnPaths || $maxAttempts < 1 || $windowSeconds < 1) {
            throw new InvalidArgumentException('Invalid contact form configuration.');
        }
        foreach ($returnPaths as $locale => $path) {
            if (!is_string($locale) || !preg_match('/^[a-z]{2}(?:-[a-zA-Z]{2})?$/D', $locale)
                || !is_string($path) || !preg_match('~^/(?:[a-zA-Z0-9_][a-zA-Z0-9_/-]*)?$~D', $path)) {
                throw new InvalidArgumentException('Invalid contact return route.');
            }
        }
    }

    /** @return array{csrf:string,status:string,errors:list<string>,values:array<string,string>} */
    public function open(#[\SensitiveParameter] array &$session, string $locale, ?string $receipt = null): array
    {
        if (!isset($this->returnPaths[$locale])) {
            throw new InvalidArgumentException('Unknown contact locale.');
        }
        $state = &$session['liquidstack_contact'][$this->id];
        $state ??= [];
        $this->prune($state);
        $flash = [];
        if ($receipt !== null && preg_match('/^[a-f0-9]{32}$/D', $receipt)
            && ($state['receipts'][$receipt]['locale'] ?? null) === $locale) {
            $flash = $state['receipts'][$receipt];
            unset($state['receipts'][$receipt]);
        }
        return [
            'csrf' => $this->token($state, $locale),
            'status' => $flash['status'] ?? '',
            'errors' => $flash['errors'] ?? [],
            'values' => $flash['values'] ?? [],
        ];
    }

    private function prune(array &$state): void
    {
        $now = time();
        foreach (['tokens', 'receipts'] as $group) {
            $state[$group] = array_filter($state[$group] ?? [], static fn (array $row): bool => $row['until'] > $now);
        }
        $since = $now - $this->windowSeconds;
        $state['attempts'] = array_filter($state['attempts'] ?? [], static fn (int $at): bool => $at > $since);
    }

    private function token(array &$state, string $locale): string
    {
        $csrf = bin2hex(random_bytes(32));
        $state['tokens'] = array_slice($state['tokens'], -7, null, true);
        $state['tokens'][$csrf] = ['locale' => $locale, 'until' => time() + 1800];
        return $csrf;
    }

    /** POST nativo con redirección o respuesta JSON para el cliente de CORE. */
    public function submit(#[\SensitiveParameter] Request $request, #[\SensitiveParameter] array &$session): Response
    {
        $json = strtolower(trim($request->header('Accept', '') ?? '')) === 'application/json';
        $locale = $request->form('locale');
        $type = strtolower(trim(explode(';', $request->header('Content-Type', '') ?? '')[0]));
        $allowed = ['locale', 'csrf', 'company_website', 'name', 'email', 'message', 'privacy'];
        if ($this->phone) {
            $allowed[] = 'phone';
        }
        if (!$request->isValid() || $request->method() !== 'POST' || $request->bodySize() > 32768
            || $request->uploadedFiles() || $request->isMultipartFormData()
            || $type !== 'application/x-www-form-urlencoded'
            || !is_string($locale) || !isset($this->returnPaths[$locale])
            || array_diff(array_keys($request->formParams()), $allowed)
            || $request->form('company_website', '') !== ''
            || !in_array($request->header('Sec-Fetch-Site'), [null, 'same-origin', 'none'], true)
            || !in_array($request->header('Origin'), [null, $this->origin], true)) {
            return $json ? $this->json('bad_request', [], null) : new Response(400, '', self::HEADERS);
        }

        $state = &$session['liquidstack_contact'][$this->id];
        $state ??= [];
        $this->prune($state);
        $csrf = $request->form('csrf');
        $errors = $values = [];
        $status = 'expired';
        $submission = is_string($csrf) && preg_match('/^[a-f0-9]{64}$/D', $csrf) ? hash('sha256', $csrf) : null;
        if ($submission !== null && ($state['tokens'][$csrf]['locale'] ?? null) === $locale) {
            unset($state['tokens'][$csrf]);
            ['errors' => $errors, 'values' => $values] = self::fields($request->formParams(), $this->phone);
            $status = $this->process($state, $locale, $values, $errors);
            if ($status === 'sent') {
                $values = [];
            }
        }
        if ($json) {
            $retry = $status === 'limited' ? max(1, min($state['attempts']) + $this->windowSeconds - time()) : null;
            return $this->json($status, $errors, $this->token($state, $locale), $retry);
        }
        // El segundo clic antes del GET recupera la misma redirección, sin duplicar la entrega.
        if ($status === 'expired' && $submission !== null) {
            foreach ($state['receipts'] as $receipt => $row) {
                if ($row['locale'] === $locale && $row['submission'] === $submission) {
                    return $this->redirect($locale, $receipt);
                }
            }
            $submission = null;
        }
        $receipt = bin2hex(random_bytes(16));
        $state['receipts'] = array_slice($state['receipts'], -7, null, true);
        $state['receipts'][$receipt] = compact('locale', 'status', 'errors', 'values', 'submission') + ['until' => time() + 60];
        return $this->redirect($locale, $receipt);
    }

    private function redirect(string $locale, string $receipt): Response
    {
        return new Response(303, '', self::HEADERS + [
            'Location' => $this->returnPaths[$locale] . '?receipt=' . $receipt . '#' . $this->id,
        ]);
    }

    private function json(string $status, array $errors, ?string $csrf, ?int $retry = null): Response
    {
        $headers = self::HEADERS + ['Content-Type' => 'application/json; charset=utf-8', 'X-Content-Type-Options' => 'nosniff'];
        if ($retry !== null) {
            $headers['Retry-After'] = (string) $retry;
        }
        return new Response(self::HTTP_STATUS[$status] ?? 400, json_encode(
            compact('status', 'errors', 'csrf'), JSON_THROW_ON_ERROR
        ), $headers);
    }

    /** @return array{errors:list<string>,values:array<string,string>} */
    public static function fields(#[\SensitiveParameter] array $input, bool $phone = false): array
    {
        $errors = $values = [];
        foreach (self::LIMITS as $field => $limit) {
            $raw = $input[$field] ?? '';
            if ($field === 'phone' && (!$phone || (is_string($raw) && trim($raw, ' ') === ''))) {
                continue;
            }
            $value = is_string($raw) ? str_replace(["\r\n", "\r"], "\n", $raw) : '';
            if (preg_match('/[^\p{Z}\p{C}]/u', $value) !== 1
                || preg_match('/^.{1,' . $limit . '}$/usD', $value) !== 1
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
                || ($field !== 'message' && preg_match('/[\r\n\t]/', $value))) {
                $errors[] = $field;
                continue;
            }
            $values[$field] = trim($value);
            if (($field === 'email' && !filter_var($values[$field], FILTER_VALIDATE_EMAIL))
                || ($field === 'phone' && !preg_match('/^\+?[ (]*[0-9](?:[ .()-]*[0-9]){6,14}[ )]*$/D', $values[$field]))) {
                $errors[] = $field;
            }
        }
        if (($input['privacy'] ?? null) !== '1') {
            $errors[] = 'privacy';
        }
        return compact('errors', 'values');
    }

    private function process(array &$state, string $locale, #[\SensitiveParameter] array $values, array &$errors): string
    {
        if ($errors) {
            return 'invalid';
        }
        if (count($state['attempts']) >= $this->maxAttempts) {
            return 'limited';
        }
        if ($this->validate !== null) {
            try {
                $extra = ($this->validate)($values, $locale);
                if (!is_array($extra) || !array_is_list($extra)) {
                    return 'unavailable';
                }
                foreach ($extra as $field) {
                    if (!is_string($field) || (!isset(self::LIMITS[$field]) && $field !== 'privacy')
                        || ($field === 'phone' && !$this->phone)) {
                        return 'unavailable';
                    }
                }
                if ($extra) {
                    $errors = array_values(array_unique($extra));
                    return 'invalid';
                }
            } catch (Throwable) {
                return 'unavailable';
            }
        }
        $state['attempts'][] = time();
        try {
            $status = ($this->deliver)($values, $locale);
            return in_array($status, ['sent', 'unavailable'], true) ? $status : 'uncertain';
        } catch (Throwable) {
            // Una excepción del transporte no permite asegurar que el mensaje no saliera.
            return 'uncertain';
        }
    }
}
