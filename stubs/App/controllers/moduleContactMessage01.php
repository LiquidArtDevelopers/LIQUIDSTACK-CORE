<?php

declare(strict_types=1);

/**
 * Título de 1–6 palabras, etiquetas de 1–5, consentimiento de 3–20,
 * acción de 1–5 y mensajes de estado o error de 2–25 palabras.
 * El proyecto o App\Core\Forms\ContactMessageForm prepara el estado.
 * El POST nativo funciona sin JS. El consumidor registra su propia ruta.
 * Con async, el endpoint devuelve JSON {status, errors, csrf} sin valores privados.
 * Con phone=true, admite un teléfono opcional de 7 a 15 cifras.
 */
function controller_moduleContactMessage01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $id = $params['id'] ?? "moduleContactMessage01-{$pad}";
    $preview = ($params['preview'] ?? false) === true;
    $async = !$preview && ($params['async'] ?? false) === true;
    $locale = $params['locale'] ?? null;
    $action = $params['action'] ?? null;
    $state = $preview ? [] : ($params['state'] ?? null);
    $localPath = static fn (mixed $url): bool => is_string($url)
        && preg_match('~^/[a-zA-Z0-9_][a-zA-Z0-9_/-]*$~D', $url) === 1;
    if (!is_string($id) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $id)) {
        return '';
    }
    if (!$preview && (
        !is_string($locale) || !preg_match('/^[a-z]{2}(?:-[a-zA-Z]{2})?$/D', $locale)
        || !$localPath($action) || !is_array($state)
        || !is_string($state['csrf'] ?? null) || $state['csrf'] === ''
    )) {
        return '';
    }

    $keys = [
        'form' => "moduleContactMessage01_{$pad}_form",
        'name' => "moduleContactMessage01_{$pad}_name",
        'email' => "moduleContactMessage01_{$pad}_email",
        'phone' => "moduleContactMessage01_{$pad}_phone",
        'message' => "moduleContactMessage01_{$pad}_message",
        'privacy_before' => "moduleContactMessage01_{$pad}_privacy_before",
        'privacy' => "moduleContactMessage01_{$pad}_privacy",
        'privacy_after' => "moduleContactMessage01_{$pad}_privacy_after",
        'submit' => "moduleContactMessage01_{$pad}_submit",
        'sending' => "moduleContactMessage01_{$pad}_sending",
        'sent' => "moduleContactMessage01_{$pad}_sent",
        'invalid' => "moduleContactMessage01_{$pad}_invalid",
        'limited' => "moduleContactMessage01_{$pad}_limited",
        'expired' => "moduleContactMessage01_{$pad}_expired",
        'unavailable' => "moduleContactMessage01_{$pad}_unavailable",
        'uncertain' => "moduleContactMessage01_{$pad}_uncertain",
        'error_name' => "moduleContactMessage01_{$pad}_error_name",
        'error_email' => "moduleContactMessage01_{$pad}_error_email",
        'error_phone' => "moduleContactMessage01_{$pad}_error_phone",
        'error_message' => "moduleContactMessage01_{$pad}_error_message",
        'error_privacy' => "moduleContactMessage01_{$pad}_error_privacy",
    ];
    $catalog = is_array($params['catalog'] ?? null) ? $params['catalog'] : null;
    $entry = static fn (string $key): mixed => $catalog === null
        ? ($GLOBALS[$key] ?? null) : ($catalog[$key] ?? null);
    $privacy = $entry($keys['privacy'])->href ?? null;
    if (!$localPath($privacy)) {
        return '';
    }
    $escape = static fn (mixed $text): string => htmlspecialchars(
        is_string($text) ? $text : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'
    );
    $levels = resolve_header_levels($params, '{header-primary}', 3);
    $inline = filter_var($_ENV['DEV_MODE'] ?? getenv('DEV_MODE'), FILTER_VALIDATE_BOOLEAN);
    $vars = [
        '{id}' => $id,
        '{level}' => (string) max(2, $levels['base']),
        '{inline-group}' => $inline ? ' data-inline-group' : '',
        // El modo de prueba conserva la validación del navegador sin transporte HTTP.
        '{submission}' => $preview
            ? 'method="dialog" data-contact-preview'
            : 'method="post" action="' . $action . '"' . ($async ? ' data-contact-async' : ''),
        '{credentials}' => $preview ? '' : render('App/templates/_moduleContactMessage01Post.html', [
            '{locale}' => $locale,
            '{csrf}' => $escape($state['csrf']),
        ]),
        '{privacy-href}' => $escape(resolve_localized_href($privacy, [
            'include_lang' => false, 'absolute' => false,
        ])),
        '{status}' => '',
    ];
    foreach ($keys as $field => $key) {
        $vars['{' . $field . '-dl}'] = $key;
        $vars['{' . $field . '}'] = $escape($entry($key)->text ?? '');
    }
    $suffix = trim($vars['{privacy_after}']);
    $vars['{privacy_after}'] = $suffix;
    $vars['{separator}'] = preg_match('/^[\p{L}\p{N}]/u', $suffix) ? ' ' : '';
    $status = $state['status'] ?? '';
    // El editor permite revisar mensajes ocultos desde el título y cada etiqueta.
    $allMessages = $async || $preview || $inline;
    foreach (['sending', 'sent', 'invalid', 'limited', 'expired', 'unavailable', 'uncertain'] as $name) {
        if (!$allMessages && $status !== $name) {
            continue;
        }
        $role = in_array($name, ['sending', 'sent'], true) ? 'status' : 'alert';
        $vars['{status}'] .= '<p role="' . $role . '" tabindex="-1" data-contact-status="' . $name . '"'
            . ($status === $name ? '' : ' hidden')
            . ($preview && $name === 'sent' ? ' data-contact-preview-status' : '')
            . ' data-lang-format="text" data-lang="' . $keys[$name] . '">'
            . $vars['{' . $name . '}'] . '</p>';
    }

    $errors = is_array($state['errors'] ?? null) ? $state['errors'] : [];
    foreach (['name', 'email', 'phone', 'message', 'privacy'] as $field) {
        $errorId = $id . '-' . $field . '-error';
        $error = in_array($field, $errors, true);
        $vars['{' . $field . '-value}'] = $escape($state['values'][$field] ?? '');
        $vars['{' . $field . '-aria}'] = $error
            ? ' aria-invalid="true" aria-describedby="' . $errorId . '"' : '';
        $vars['{' . $field . '-error}'] = $error || $allMessages
            ? '<p id="' . $errorId . '" data-contact-error="' . $field . '"' . ($error ? '' : ' hidden')
                . ' data-lang-format="text" data-lang="'
                . $keys['error_' . $field] . '">' . $vars['{error_' . $field . '}'] . '</p>'
            : '';
    }
    $vars['{phone-field}'] = ($params['phone'] ?? false) === true
        ? render('App/templates/_moduleContactMessage01Phone.html', $vars) : '';
    return render('App/templates/_moduleContactMessage01.html', $vars);
}
