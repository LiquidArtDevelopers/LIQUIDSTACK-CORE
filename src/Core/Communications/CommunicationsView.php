<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Http\WebAdminContextHelp;
use DateTimeImmutable;
use DateTimeZone;

/** WebAdmin supplies the shell, authorisation, directory and signed review. */
final class CommunicationsView
{
    private const TYPES = [
        'campaign' => 'Comunicado',
        'invitation' => 'Invitación al panel',
        'recovery' => 'Contraseña del panel',
        'account_invitation' => 'Invitación de usuario web',
        'account_recovery' => 'Contraseña de usuario web',
        'contact' => 'Formulario de contacto',
        'receipt' => 'Acuse de recibo',
        'incident' => 'Incidencia',
    ];
    private const STATES = [
        'pending' => 'En cola', 'sending' => 'En curso', 'sent' => 'Aceptado',
        'completed' => 'Completado', 'partial' => 'Parcial', 'failed' => 'Fallido',
        'skipped' => 'Omitido', 'uncertain' => 'Por comprobar',
    ];
    private const REASONS = [
        'ineligible' => 'La cuenta ya no cumple los requisitos.',
        'address_changed' => 'El correo cambió después de la revisión.',
        'invalid_recipient' => 'Dirección no válida.',
        'lookup_failed' => 'No se pudo verificar la cuenta.',
        'compose_failed' => 'No se pudo preparar el mensaje.',
        'transport_failed' => 'El servidor no aceptó el mensaje.',
        'interrupted' => 'El envío se interrumpió.',
        'transport_unknown' => 'No se pudo confirmar la aceptación.',
    ];

    public static function render(string $path, string $csrf, array $vm): string
    {
        $path = self::e($path);
        $view = $vm['view'] ?? 'history';
        $canCompose = $vm['canCompose'] ?? false;
        $draft = $vm['draft'] ?? [];
        $html = '<section class="waComms" aria-labelledby="waComms-title">';
        if ($view !== 'history') {
            $html .= '<a class="waComms-back" href="' . $path . '">' . self::icon('back') . 'Volver al historial</a>';
        }
        foreach (['error' => 'alert', 'notice' => 'status'] as $key => $role) {
            if (($vm[$key] ?? '') !== '') {
                $html .= '<p class="waComms-note" role="' . $role . '">' . self::e($vm[$key]) . '</p>';
            }
        }
        $html .= match (true) {
            $view === 'compose' && $canCompose => self::compose($path, $csrf, $vm['directory'] ?? [], $draft),
            $view === 'review' && $canCompose => self::review($path, $csrf, $draft, $vm['review'] ?? []),
            $view === 'detail' && isset($vm['detail']) => self::detail($path, $vm['detail'], $canCompose),
            default => self::history($path, $vm['history'] ?? [], $canCompose),
        };
        return $html . '</section>';
    }

    private static function header(string $title, array $help, string $action = ''): string
    {
        return '<header class="waComms-bar"><div class="waComms-line"><h1 id="waComms-title">' . $title . '</h1>'
            . WebAdminContextHelp::steps('Ayuda de comunicados', $help) . '</div>' . $action . '</header>';
    }

    private static function history(string $path, array $rows, bool $canCompose): string
    {
        $html = self::header('Comunicados', [
            'Busca un asunto o una dirección visible. El filtro Incidencias reúne los envíos fallidos, omitidos y por comprobar.',
            'Abre un comunicado para ver el resultado de cada envío y, si tienes permiso, reutilizar el texto.',
            'Aceptado indica que el servidor de correo admitió el mensaje. La entrega en la bandeja de entrada y la lectura no se pueden confirmar.',
        ], $canCompose ? '<a class="webadminAction webadminAction--primary" href="' . $path . '?view=compose">'
            . self::icon('write') . 'Nuevo comunicado</a>' : '');
        if (!$rows) {
            return $html . '<div class="waComms-box waComms-empty">' . self::icon('mail')
                . '<h2>Aún no hay envíos</h2><p>Aquí aparecerán los comunicados y los correos automáticos.</p></div>';
        }

        $html .= '<section class="waComms-box" data-wc-list><div class="waComms-bar"><h2>Historial reciente</h2>'
            . self::counter() . '</div>' . self::filters('Buscar por asunto o correo', ['incident' => 'Incidencias'] + self::TYPES, self::STATES)
            . '<ul class="waComms-rows">';
        foreach ($rows as $item) {
            $kind = $item['kind'] ?? 'campaign';
            if (!isset(self::TYPES[$kind])) {
                continue;
            }
            $type = self::TYPES[$kind];
            $campaign = $kind === 'campaign';
            $id = (int) ($item['id'] ?? 0);
            $status = $item['status'] ?? '';
            $issues = [];
            foreach (['failed', 'skipped', 'uncertain'] as $issue) {
                if ($status === $issue || ($campaign && !empty($item[$issue]))) {
                    $issues[] = $issue;
                }
            }
            $title = $campaign ? self::e($item['subject']) : $type;
            $subtitle = $campaign ? $type . ' · ' . self::people((int) $item['total']) : self::e($item['email'] ?? '');
            $html .= '<li class="waComms-row" data-wc-row data-kind="' . $kind . '" data-status="' . self::e($status) . '"'
                . ($issues ? ' data-issues="' . implode(' ', $issues) . '"' : '') . '>'
                . '<span class="waComms-stamp">' . self::icon($campaign ? 'mail' : $kind) . '</span>'
                . '<div class="waComms-name">'
                . ($campaign && $id > 0 ? '<a href="' . $path . '?view=detail&amp;id=' . $id . '">' . $title . '</a>'
                    : '<strong>' . $title . '</strong>') . '<small>' . $subtitle . '</small></div>'
                . self::time($item['createdAt']) . '<div class="waComms-result">' . self::badge($status)
                . ($campaign ? '<small>' . (int) $item['sent'] . ' de ' . (int) $item['total']
                    . ((int) $item['total'] === 1 ? ' aceptado' : ' aceptados') . '</small>' : '')
                . ($campaign && !empty($item['uncertain']) ? '<small>' . (int) $item['uncertain'] . ' por comprobar</small>' : '')
                . '</div></li>';
        }
        return $html . '</ul>' . self::more() . '</section>';
    }

    private static function compose(string $path, string $csrf, array $directory, array $draft): string
    {
        $all = ($draft['scope'] ?? 'selection') === 'all';
        $people = $directory['people'] ?? [];
        $categories = $directory['categories'] ?? [];
        $html = self::header('Nuevo comunicado', [
            'Combina categorías y cuentas individuales o elige todas las cuentas activas. Una misma dirección solo recibe una copia.',
            'Escribe el asunto y el mensaje. Para incluir un enlace, pega la dirección completa en el texto.',
            'Revisa la lista final y confirma el envío. Hasta entonces no se envía ningún correo.',
        ]);
        if (!$people && !$draft) {
            return $html . '<div class="waComms-box waComms-empty"><h2>Aún no hay destinatarios</h2>'
                . '<p>Invita a las personas desde Usuarios web y accesos. Podrás escribirles cuando activen su cuenta y tengan el acceso necesario.</p>'
                . '<a class="webadminAction" href="' . dirname($path) . '/accounts">Ir a Usuarios web y accesos</a></div>';
        }

        $html .= '<form method="post" action="' . $path . '" data-wc-compose>' . self::hidden('csrf', $csrf)
            . self::hidden('action', 'review') . '<div class="waComms-columns">'
            . '<section class="waComms-box"><div class="waComms-bar"><h2>1. Destinatarios</h2>'
            . '<output class="waComms-count" data-wc-total hidden></output></div>'
            . '<fieldset class="waComms-scope"><legend class="webadminShell-visuallyHidden">A quién enviar</legend>'
            . '<label><input type="radio" name="scope" value="selection"' . (!$all ? ' checked' : '') . '>Elegir destinatarios</label>'
            . '<label><input type="radio" name="scope" value="all"' . ($all ? ' checked' : '') . '>Todas las cuentas activas</label></fieldset>'
            . '<p class="waComms-hint">Cada dirección recibirá un solo correo individual, aunque aparezca en varias categorías.</p>'
            . '<div class="waComms-stack" data-wc-selection>';
        if ($categories) {
            $html .= '<fieldset><legend>Categorías</legend><div class="waComms-tags">';
            foreach ($categories as $cat) {
                $html .= '<label>' . self::check('categories', $cat['id'], $draft) . self::e($cat['label']) . '</label>';
            }
            $html .= '</div></fieldset>';
        }
        $html .= '<fieldset data-wc-list><legend>Cuentas individuales</legend>'
            . self::filters('Buscar por nombre o correo') . '<div class="waComms-directory">';
        foreach ($people as $person) {
            $groups = json_encode(array_values($person['categories'] ?? []), JSON_THROW_ON_ERROR);
            $html .= '<label data-wc-row data-groups="' . self::e($groups) . '">'
                . self::check('people', $person['id'], $draft) . self::identity($person) . '</label>';
        }
        $html .= '</div>' . self::noResults() . '<small>Hasta 400 cuentas individuales.</small></fieldset></div></section>'
            . '<section class="waComms-box"><h2>2. Mensaje</h2>'
            . '<label class="waComms-field">Asunto<input name="subject" required maxlength="150" value="'
            . self::e($draft['subject'] ?? '') . '" aria-describedby="waComms-subjectHelp"></label>'
            . '<small id="waComms-subjectHelp">Hasta 150 caracteres. Algunos símbolos ocupan más espacio.</small>'
            . '<label class="waComms-field">Texto del mensaje<textarea name="body" rows="12" required maxlength="10000"'
            . ' aria-describedby="waComms-bodyHelp">' . self::e($draft['body'] ?? '') . '</textarea></label>'
            . '<small id="waComms-bodyHelp">Se conservan los párrafos. Para incluir un enlace, pega la dirección completa. '
            . '<span data-wc-length></span></small>'
            . '<p class="waComms-note" role="alert" data-wc-error hidden></p>'
            . '<div class="waComms-bar"><span class="waComms-hint">El siguiente paso es la revisión.</span>'
            . '<button type="submit" class="webadminAction webadminAction--primary">Revisar comunicado'
            . self::icon('forward') . '</button></div></section></div></form>';
        return $html;
    }

    private static function review(string $path, string $csrf, array $draft, array $review): string
    {
        $people = $review['recipients'] ?? [];
        $html = self::header('Revisar comunicado', [
            'Revisa el asunto, el texto y las direcciones. El recuento ya descuenta los duplicados.',
            'Volver a editar conserva la selección y el mensaje.',
            'Al confirmar se crea una cola de envío. Consulta después los resultados en el historial.',
        ]) . '<div class="waComms-columns">' . self::message($draft)
            . '<section class="waComms-box" data-wc-list><h2>' . self::people(count($people)) . '</h2>'
            . '<p class="waComms-hint">' . (($draft['scope'] ?? '') === 'all' ? 'Todas las cuentas activas.' : 'Selección personalizada.')
            . ' Se enviará un correo individual a cada dirección.</p>' . self::filters('Buscar por nombre o correo')
            . '<ul class="waComms-directory" tabindex="0" aria-label="Direcciones seleccionadas">';
        foreach ($people as $person) {
            $html .= '<li data-wc-row>' . self::identity($person) . '</li>';
        }
        $html .= '</ul>' . self::noResults() . '</section></div>'
            . '<form class="waComms-box" action="' . $path . '" method="post">'
            . self::hidden('csrf', $csrf) . self::hidden('id', $review['id'] ?? '');
        foreach (['scope', 'subject', 'body'] as $name) {
            $html .= self::hidden($name, $draft[$name] ?? '');
        }
        foreach (['categories', 'people'] as $name) {
            foreach ($draft[$name] ?? [] as $id) {
                $html .= self::hidden($name . '[]', (string) $id);
            }
        }
        $html .= '<div class="waComms-bar"><button class="webadminAction" type="submit" name="action" value="edit" formnovalidate>'
            . self::icon('back') . 'Volver a editar</button>';
        if ($people && !empty($review['id'])) {
            $html .= '<label class="waComms-confirm"><input type="checkbox" name="confirm" value="1" required>'
                . 'He revisado el mensaje y los destinatarios.</label>'
                . '<button class="webadminAction webadminAction--primary" type="submit" name="action" value="confirm">'
                . self::icon('send') . 'Confirmar envío</button>';
        }
        return $html . '</div></form>';
    }

    private static function detail(string $path, array $detail, bool $canCompose): string
    {
        $id = (int) $detail['id'];
        $html = self::header('Detalle del comunicado', [
            'Cada línea corresponde a una dirección. Aceptado indica que el servidor admitió el correo.',
            'Si un resultado está por comprobar, verifica el envío antes de repetirlo. Podría haberse entregado.',
            'Reutilizar abre un nuevo borrador. Vuelve a revisar la selección, porque las cuentas pueden haber cambiado.',
        ], $canCompose ? '<a class="webadminAction" href="' . $path . '?view=compose&amp;reuse=' . $id . '">'
            . self::icon('write') . 'Reutilizar comunicado</a>' : '');
        $html .= '<div class="waComms-columns">' . self::message($detail['campaign'])
            . '<section class="waComms-box"><div class="waComms-bar"><h2>Estado del envío</h2>'
            . self::badge($detail['status']) . '</div><div class="waComms-bar">' . self::time($detail['createdAt'])
            . ($detail['pending'] > 0 ? '<a class="webadminAction webadminAction--compact" href="' . $path
                . '?view=detail&amp;id=' . $id . '">Actualizar estado</a>' : '') . '</div><dl class="waComms-stats">';
        foreach (['total' => 'Destinatarios', 'pending' => 'Pendientes', 'sent' => 'Aceptados',
            'failed' => 'Fallidos', 'skipped' => 'Omitidos', 'uncertain' => 'Por comprobar'] as $key => $label) {
            $html .= '<div><dt>' . $label . '</dt><dd>' . (int) $detail[$key] . '</dd></div>';
        }
        $html .= '</dl><p class="waComms-hint">El servidor de correo confirma la aceptación. La entrega y la lectura no se pueden verificar.</p>';
        if ($detail['uncertain'] > 0) {
            $html .= '<p class="waComms-note" role="alert">Hay envíos sin confirmar. No se reintentarán automáticamente. '
                . 'Comprueba el resultado antes de repetirlos.</p>';
        }
        $html .= '</section></div><section class="waComms-box" data-wc-list><div class="waComms-bar">'
            . '<h2>Resultado por destinatario</h2>' . self::counter() . '</div>'
            . self::filters('Buscar por nombre o correo', [], array_diff_key(self::STATES, ['partial' => 1, 'completed' => 1]))
            . '<ul class="waComms-rows">';
        foreach ($detail['recipients'] as $person) {
            $attempts = (int) $person['attempts'];
            $reason = self::REASONS[$person['reason'] ?? ''] ?? '';
            $html .= '<li class="waComms-row waComms-recipient" data-wc-row data-status="' . self::e($person['status']) . '">'
                . self::identity($person) . '<small>' . $attempts . ($attempts === 1 ? ' intento' : ' intentos') . '</small>'
                . self::time($person['updatedAt']) . '<div class="waComms-result">' . self::badge($person['status'])
                . ($reason ? '<small>' . $reason . '</small>' : '') . '</div></li>';
        }
        return $html . '</ul>' . self::more() . '</section>';
    }

    private static function filters(string $placeholder, array $types = [], array $states = []): string
    {
        $html = '<div class="waComms-filters" data-wc-filters hidden><label class="waComms-search">'
            . self::icon('search') . '<input type="search" autocomplete="off" aria-label="' . $placeholder
            . '" placeholder="' . $placeholder . '" data-wc-search></label>';
        foreach (['kind' => ['Todos los tipos', $types], 'status' => ['Todos los estados', $states]] as $key => [$title, $options]) {
            if (!$options) {
                continue;
            }
            $html .= '<select aria-label="' . $title . '" data-wc-filter="' . $key . '"><option value="">' . $title . '</option>';
            foreach ($options as $value => $label) {
                $html .= '<option value="' . $value . '">' . $label . '</option>';
            }
            $html .= '</select>';
        }
        return $html . '</div>';
    }

    private static function counter(): string
    {
        return '<output class="waComms-count" data-wc-counter hidden></output>';
    }

    private static function noResults(): string
    {
        return '<p class="waComms-hint" data-wc-empty role="status" hidden>Sin resultados. Prueba otra búsqueda o cambia los filtros.</p>';
    }

    private static function more(): string
    {
        return self::noResults() . '<button type="button" class="webadminAction" data-wc-more hidden>Mostrar más</button>';
    }

    private static function message(array $draft): string
    {
        return '<article class="waComms-box"><div class="waComms-line waComms-hint">' . self::icon('mail')
            . 'Mensaje</div><h2 dir="auto">' . self::e($draft['subject'] ?? '') . '</h2>'
            . '<div class="waComms-body" dir="auto" tabindex="0" role="region" aria-label="Texto del mensaje">'
            . self::e($draft['body'] ?? '') . '</div></article>';
    }

    private static function identity(array $person): string
    {
        $email = self::e($person['email']);
        $label = self::e($person['label'] ?? '');
        return '<span class="waComms-name"><strong>' . ($label ?: $email) . '</strong>'
            . '<small data-wc-email' . (!$label || $label === $email ? ' hidden' : '') . '>' . $email . '</small></span>';
    }

    private static function badge(string $status): string
    {
        $style = match ($status) {
            'completed', 'sent' => 'success',
            'failed', 'partial', 'uncertain' => 'alert',
            'pending', 'sending' => 'active',
            default => 'muted',
        };
        return '<span class="waComms-badge waComms-' . $style . '">' . (self::STATES[$status] ?? 'Sin datos') . '</span>';
    }

    private static function time(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $utc = new DateTimeZone('UTC');
        try {
            $date = (new DateTimeImmutable($value, $utc))->setTimezone($utc);
        } catch (\Exception) {
            return '';
        }
        return '<time datetime="' . $date->format('c') . '">' . $date->format('d/m/Y H:i') . ' UTC</time>';
    }

    private static function people(int $n): string
    {
        return $n . ($n === 1 ? ' destinatario' : ' destinatarios');
    }

    private static function hidden(string $name, string $value): string
    {
        return '<input type="hidden" name="' . $name . '" value="' . self::e($value) . '">';
    }

    private static function check(string $key, int|string $id, array $draft): string
    {
        $checked = in_array((string) $id, array_map('strval', $draft[$key] ?? []), true);
        return '<input type="checkbox" name="' . $key . '[]" value="' . self::e((string) $id)
            . '"' . ($checked ? ' checked' : '') . '>';
    }

    private static function icon(string $name): string
    {
        $d = match ($name) {
            'write' => 'M15 5l4 4 M4 16L17 3a1.5 1.5 0 0 1 2 0l2 2a1.5 1.5 0 0 1 0 2L8 20l-5 1Z',
            'back' => 'M10 5l-7 7 7 7 M3 12h18',
            'forward' => 'M14 5l7 7-7 7 M3 12h18',
            'send' => 'M3 10 21 3l-7 18-3-8-8-3Zm8 3L21 3',
            'search' => 'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0Zm-2 5 6 6',
            'invitation' => 'M15 20v-1a5 5 0 0 0-5-5H7a5 5 0 0 0-5 5v1 M12.5 7.5a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M18.5 6v7 M15 9.5h7',
            'recovery' => 'M13 5a5.5 5.5 0 1 1 2.4 9.3L13 16.7H10v3H7v2H3v-4l8.4-8.4A5.5 5.5 0 0 1 13 5 M17 8h.1',
            'incident' => 'M12 3 2 21h20L12 3Zm0 6v5m0 3v.2',
            default => 'M4 5h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2 M3 7l9 6 9-6',
        };
        return '<svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
            . ' stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="' . $d . '"/></svg>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
