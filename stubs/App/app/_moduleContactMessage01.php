<?php

declare(strict_types=1);

use App\Core\Forms\ContactMessageForm;

/**
 * Semilla opcional del proyecto. No registra rutas, abre sesiones ni envía correo al incluirla.
 * El proyecto facilita el transporte y fija remitente y destinatarios en el servidor.
 * $deliver recibe dos borradores de texto plano, el correo validado y el idioma.
 * Devuelve sent, unavailable (sin envío) o uncertain (entrega parcial o desconocida).
 * $validate recibe los campos y el idioma y devuelve nombres de campos incorrectos.
 */
return static function (
    string $id,
    string $origin,
    array $returnPaths,
    Closure $deliver,
    ?Closure $validate = null,
    bool $phone = false
): ContactMessageForm {
    $dispatch = static function (array $values, string $locale) use ($deliver): string {
        // El idioma procede de la lista cerrada de rutas del servidor.
        $file = __DIR__ . '/../config/languages/_email/moduleContactMessage01/' . $locale . '.json';
        if (!is_readable($file)) {
            return 'unavailable';
        }
        try {
            $copy = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'unavailable';
        }
        foreach (['notification', 'receipt', 'confirmation', 'name', 'email', 'phone', 'message'] as $key) {
            if (!is_string($copy[$key] ?? null) || trim($copy[$key]) === '' || preg_match('/[\r\n\x00]/', $copy[$key])) {
                return 'unavailable';
            }
        }
        $lines = [];
        foreach (['name', 'email', 'phone', 'message'] as $field) {
            if (isset($values[$field])) {
                $lines[] = $copy[$field] . "\n" . $values[$field];
            }
        }
        return $deliver([
            'notification' => ['subject' => $copy['notification'], 'text' => implode("\n\n", $lines)],
            'receipt' => ['subject' => $copy['receipt'], 'text' => $copy['confirmation']],
        ], $values['email'], $locale);
    };
    return new ContactMessageForm($id, $origin, $returnPaths, $dispatch, $validate, $phone);
};
