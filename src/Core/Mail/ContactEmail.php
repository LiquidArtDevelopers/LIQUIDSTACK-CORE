<?php

declare(strict_types=1);

namespace App\Core\Mail;

use SensitiveParameter;
use stdClass;
use function App\Core\Support\render;

/** Renders the project’s localized contact receipt or team notification. */
final class ContactEmail
{
    /**
     * @param array{nombre:string,telefono:string,correo:string,datetime:string,consulta:string} $details
     * @return array{html:string,text:string}
     */
    public static function create(
        string $template,
        string $locale,
        string $brand,
        string $domain,
        stdClass $copy,
        #[SensitiveParameter] string $recipient,
        #[SensitiveParameter] array $details
    ): array {
        $intro = "{$copy->saludo}, {$recipient}. {$copy->contexto} {$domain}.";
        $fields = [
            'nombre' => 'headerNombre',
            'telefono' => 'headerTelefono',
            'correo' => 'headerCorreo',
            'datetime' => 'headerDate',
        ];
        if (isset($copy->headerLang)) {
            $fields['lang'] = 'headerLang';
            $details['lang'] = $locale;
        }
        $fields['consulta'] = 'headerConsulta';

        $vars = [
            '{datosEncabezado}' => self::escape($copy->datosEncabezado),
            '{despedida}' => self::escape($copy->despedida),
            '{equipo}' => self::escape($copy->equipo),
            '{web}' => self::escape($domain),
        ];
        $rows = [];
        foreach ($fields as $field => $label) {
            $vars['{' . $label . '}'] = self::escape($copy->{$label});
            $vars['{' . $field . '}'] = nl2br(self::escape($details[$field]), false);
            $rows[] = $copy->{$label} . ' ' . $details[$field];
        }

        return [
            'html' => TransactionalEmail::render(
                $locale,
                $brand,
                $copy->title,
                $intro,
                '<p style="margin:0;font-size:15px;line-height:23px;">'
                    . self::escape($copy->explicacion) . '</p>'
                    . render($template, $vars)
            ),
            'text' => implode("\n\n", [
                $copy->title,
                $intro,
                $copy->explicacion,
                $copy->datosEncabezado . "\n" . implode("\n", $rows),
                "{$copy->despedida}\n{$copy->equipo} {$domain}",
            ]),
        ];
    }

    private static function escape(#[SensitiveParameter] string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
