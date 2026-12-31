<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Http\WebAdminContextHelp;
use App\Core\WebAdmin\Http\WebAdminUi;
use DateTimeImmutable;
use DateTimeZone;

/** WebAdmin supplies the shell, authorisation, directory and signed review. */
final class CommunicationsView
{
    private const TYPES = [
        'campaign' => ['Comunicado', 'Jakinarazpena'],
        'invitation' => ['Invitación al panel', 'Panelerako gonbidapena'],
        'recovery' => ['Contraseña del panel', 'Paneleko pasahitza'],
        'account_invitation' => ['Invitación de usuario web', 'Webguneko erabiltzailearen gonbidapena'],
        'account_recovery' => ['Contraseña de usuario web', 'Webguneko erabiltzailearen pasahitza'],
        'contact' => ['Formulario de contacto', 'Harremanetarako inprimakia'],
        'receipt' => ['Acuse de recibo', 'Hartu izanaren agiria'],
        'incident' => ['Incidencia', 'Gorabehera'],
    ];
    private const STATES = [
        'paused' => ['En pausa', 'Pausatuta'], 'cancelled' => ['Cancelado', 'Bertan behera'],
        'pending' => ['En cola', 'Ilaran'], 'sending' => ['En curso', 'Bidaltzen'], 'sent' => ['Aceptado', 'Onartuta'],
        'completed' => ['Completado', 'Amaituta'], 'partial' => ['Parcial', 'Partziala'], 'failed' => ['Fallido', 'Huts egin du'],
        'skipped' => ['Omitido', 'Baztertuta'], 'uncertain' => ['Por comprobar', 'Egiaztatzeko'],
    ];
    private const REASONS = [
        'ineligible' => ['La cuenta ya no cumple los requisitos.', 'Kontuak ez ditu dagoeneko baldintzak betetzen.'],
        'address_changed' => ['El correo cambió después de la revisión.', 'Helbide elektronikoa berrikuspenaren ondoren aldatu da.'],
        'invalid_recipient' => ['Dirección no válida.', 'Helbidea ez da baliozkoa.'],
        'lookup_failed' => ['No se pudo verificar la cuenta.', 'Ezin izan da kontua egiaztatu.'],
        'compose_failed' => ['No se pudo preparar el mensaje.', 'Ezin izan da mezua prestatu.'],
        'transport_failed' => ['El servidor no aceptó el mensaje.', 'Zerbitzariak ez du mezua onartu.'],
        'interrupted' => ['El envío se interrumpió.', 'Bidalketa eten egin da.'],
        'transport_unknown' => ['No se pudo confirmar la aceptación.', 'Ezin izan da baieztatu zerbitzariak mezua onartu duenik.'],
    ];

    public static function render(string $path, string $csrf, array $vm): string
    {
        $path = self::e($path);
        $view = $vm['view'] ?? 'history';
        $canCompose = $vm['canCompose'] ?? false;
        $draft = $vm['draft'] ?? [];
        $html = '<section class="waComms" aria-labelledby="waComms-title">';
        if ($view !== 'history') {
            $html .= '<a class="waComms-back" href="' . $path . '">' . self::icon('back') . WebAdminUi::text('Volver al historial', 'Itzuli historiara') . '</a>';
        }
        foreach (['error' => 'alert', 'notice' => 'status'] as $key => $role) {
            if (($vm[$key] ?? '') !== '') {
                $html .= '<p class="waComms-note" role="' . $role . '">' . self::e($vm[$key]) . '</p>';
            }
        }
        if ($view === 'compose' && $canCompose) {
            $changes = $vm['changes'] ?? [];
            $notices = [];
            if (!empty($changes['recipients'])) $notices[] = WebAdminUi::text(
                'Los destinatarios han cambiado desde el envío original. Revisa la lista actual.',
                'Hartzaileak aldatu dira jatorrizko bidalketatik. Berrikusi uneko zerrenda.'
            );
            if (!empty($changes['sender'])) $notices[] = WebAdminUi::text(
                'Ha cambiado el remitente. Se usará la cuenta actual.',
                'Bidaltzailea aldatu da. Uneko kontua erabiliko da.'
            );
            if (!empty($changes['signature'])) $notices[] = WebAdminUi::text(
                'Ha cambiado la firma. Revisa la versión actual antes de enviar.',
                'Sinadura aldatu da. Berrikusi uneko bertsioa bidali aurretik.'
            );
            if ($notices) $html .= '<p class="waComms-note" role="status">' . implode(' ', $notices) . '</p>';
        }
        if ($view === 'history' || ($view === 'detail' && !empty($vm['detail']['pending']) && empty($vm['detail']['paused']))) {
            $html .= self::quotaNotice($vm['quota'] ?? null);
        }
        $html .= match (true) {
            $view === 'sender' && !empty($vm['canConfigure']) => SenderView::render($path, $csrf, $vm['sender']),
            $view === 'compose' && $canCompose => self::compose($path, $csrf, $vm['directory'] ?? [], $draft, !empty($vm['canConfigure'])),
            $view === 'review' && $canCompose => self::review($path, $csrf, $draft, $vm['review'] ?? []),
            $view === 'detail' && isset($vm['detail']) => self::detail($path, $vm['detail'], $canCompose, $csrf),
            default => self::history($path, $vm['history'] ?? [], $canCompose, !empty($vm['canConfigure']), $vm['worker'] ?? null),
        };
        return $html . '</section>';
    }

    private static function quotaNotice(?string $quota): string
    {
        if ($quota === null) return '';
        return '<p class="waComms-note" role="status">' . sprintf(WebAdminUi::text(
            'Se han agotado los 180 intentos de la última hora. La cola podrá continuar a partir del %s. Tu comunicado podría salir más tarde si hay otros envíos pendientes.',
            'Azken orduko 180 saiakerak agortu dira. Ilara berriz martxan jartzeko aurreikuspena %s da. Zure jakinarazpena geroago bidal daiteke aurretik beste bidalketa batzuk badaude.'
        ), self::time($quota)) . '</p>';
    }

    private static function header(string $title, array $help, string $action = ''): string
    {
        return '<header class="waComms-bar"><div class="waComms-line"><h1 id="waComms-title">' . $title . '</h1>'
            . WebAdminContextHelp::steps(WebAdminUi::text('Ayuda de comunicados', 'Jakinarazpenei buruzko laguntza'), $help) . '</div>' . $action . '</header>';
    }

    private static function history(string $path, array $rows, bool $canCompose, bool $settings, ?array $worker): string
    {
        $html = self::header(WebAdminUi::text('Comunicados', 'Jakinarazpenak'), [
            WebAdminUi::text(
                'Busca un asunto o una dirección visible. El filtro Incidencias reúne los envíos fallidos, omitidos y por comprobar.',
                'Bilatu gaia edo ikusgai dagoen helbide bat. «Gorabeherak» iragazkiak huts egin duten bidalketak, baztertutakoak eta egiaztatzeko daudenak biltzen ditu.'
            ),
            WebAdminUi::text(
                'Abre un comunicado para ver el resultado de cada envío y, si tienes permiso, reutilizar el texto.',
                'Ireki jakinarazpen bat bidalketa bakoitzaren emaitza ikusteko eta, baimena baduzu, testua berrerabiltzeko.'
            ),
            WebAdminUi::text(
                'Aceptado indica que el servidor de correo admitió el mensaje. La entrega en la bandeja de entrada y la lectura no se pueden confirmar.',
                '«Onartuta» egoerak posta-zerbitzariak mezua onartu duela adierazten du. Ezin da egiaztatu mezua sarrera-ontzira iritsi den edo irakurri duten.'
            ),
        ], '<div class="waComms-line">' . ($settings ? SenderView::link($path) : '')
            . ($canCompose ? '<a class="webadminAction webadminAction--primary" href="' . $path . '?view=compose">'
            . self::icon('write') . WebAdminUi::text('Nuevo comunicado', 'Jakinarazpen berria') . '</a>' : '') . '</div>');
        if ($worker) {
            $label = match ($worker['state']) {
                'ready' => WebAdminUi::text('Envío automático activo', 'Bidalketa automatikoa aktibo'),
                'stale' => WebAdminUi::text('Sin actividad reciente', 'Azkenaldian jarduerarik gabe'),
                'error' => WebAdminUi::text('Revisar el envío automático', 'Berrikusi bidalketa automatikoa'),
                default => WebAdminUi::text('Estado del envío automático desconocido', 'Bidalketa automatikoaren egoera ezezaguna'),
            };
            $html .= '<div class="waComms-line"><span class="waComms-badge '
                . ($worker['state'] === 'ready' ? 'waComms-success' : 'waComms-alert') . '">' . $label . '</span>'
                . self::time($worker['utc']) . WebAdminContextHelp::steps(WebAdminUi::text('Cola de envío', 'Bidalketa-ilara'), [
                    WebAdminUi::text('La fecha indica la última ejecución. Se comprueba cada minuto y se da prioridad a las invitaciones.',
                        'Datak azken exekuzioa adierazten du. Minuturo egiaztatzen da eta gonbidapenek lehentasuna dute.'),
                    WebAdminUi::text('Cada comunicado se entrega por separado. Esperamos al menos 10 segundos entre envíos y permitimos hasta 180 intentos en 60 minutos.',
                        'Mezuak banaka bidaltzen dira. Gutxienez 10 segundo itxaroten dugu bidalketen artean eta 60 minutuan gehienez 180 saiakera egiten dira.'),
                ]) . '</div>';
        }
        if (!$rows) {
            return $html . '<div class="waComms-box waComms-empty">' . self::icon('mail')
                . '<h2>' . WebAdminUi::text('Aún no hay envíos', 'Oraindik ez dago bidalketarik') . '</h2><p>' . WebAdminUi::text(
                    'Aquí aparecerán los comunicados y los correos automáticos.',
                    'Hemen agertuko dira jakinarazpenak eta mezu automatikoak.'
                ) . '</p></div>';
        }

        $html .= '<section class="waComms-box" data-wc-list><div class="waComms-bar"><h2>' . WebAdminUi::text('Historial reciente', 'Azken bidalketak') . '</h2>'
            . self::counter() . '</div>' . self::filters(WebAdminUi::text('Buscar por asunto o correo', 'Bilatu gaia edo helbide elektronikoa'), ['incident' => ['Incidencias', 'Gorabeherak']] + self::TYPES, self::STATES)
            . '<ul class="waComms-rows">';
        foreach ($rows as $item) {
            $kind = $item['kind'] ?? 'campaign';
            if (!isset(self::TYPES[$kind])) {
                continue;
            }
            $type = WebAdminUi::text(...self::TYPES[$kind]);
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
                . ($campaign ? '<small>' . sprintf(
                    WebAdminUi::text((int) $item['total'] === 1 ? '%d de %d aceptado' : '%d de %d aceptados', '%2$d mezutik %1$d onartuta'),
                    (int) $item['sent'], (int) $item['total']
                ) . '</small>' : '')
                . ($campaign && !empty($item['uncertain']) ? '<small>' . (int) $item['uncertain'] . WebAdminUi::text(' por comprobar', ' egiaztatzeko') . '</small>' : '')
                . '</div></li>';
        }
        return $html . '</ul>' . self::more() . '</section>';
    }

    private static function compose(string $path, string $csrf, array $directory, array $draft, bool $settings): string
    {
        $all = ($draft['scope'] ?? 'selection') === 'all';
        $people = $directory['people'] ?? [];
        $categories = $directory['categories'] ?? [];
        $html = self::header(WebAdminUi::text('Nuevo comunicado', 'Jakinarazpen berria'), [
            WebAdminUi::text(
                'Combina categorías y cuentas individuales o elige todas las cuentas activas. Una misma dirección solo recibe una copia.',
                'Konbinatu kategoriak eta banakako kontuak edo hautatu kontu aktibo guztiak. Helbide bakoitzak kopia bakarra jasoko du.'
            ),
            WebAdminUi::text(
                'Escribe el asunto y el mensaje. Para incluir un enlace, pega la dirección completa en el texto.',
                'Idatzi gaia eta mezua. Esteka bat gehitzeko, itsatsi helbide osoa testuan.'
            ),
            WebAdminUi::text(
                'Revisa la lista final y confirma el envío. Hasta entonces no se envía ningún correo.',
                'Berrikusi azken zerrenda eta berretsi bidalketa. Ordura arte ez da mezurik bidaliko.'
            ),
        ], $settings ? SenderView::link($path) : '');
        if (!$people && !$draft) {
            return $html . '<div class="waComms-box waComms-empty"><h2>' . WebAdminUi::text('Aún no hay destinatarios', 'Oraindik ez dago hartzailerik') . '</h2>'
                . '<p>' . WebAdminUi::text(
                    'Invita a las personas desde Usuarios web y accesos. Podrás escribirles cuando activen su cuenta y tengan el acceso necesario.',
                    'Bidali gonbidapenak «Webguneko erabiltzaileak eta sarbideak» ataletik. Kontua aktibatu eta beharrezko sarbidea dutenean idatzi ahal izango diezu.'
                ) . '</p>'
                . '<a class="webadminAction" href="' . dirname($path) . '/accounts">' . WebAdminUi::text(
                    'Ir a Usuarios web y accesos',
                    'Joan «Webguneko erabiltzaileak eta sarbideak» atalera'
                ) . '</a></div>';
        }

        $html .= '<form method="post" action="' . $path . '" data-wc-compose>' . self::hidden('csrf', $csrf)
            . self::hidden('action', 'review') . '<div class="waComms-columns">'
            . '<section class="waComms-box"><div class="waComms-bar"><h2>' . WebAdminUi::text('1. Destinatarios', '1. Hartzaileak') . '</h2>'
            . '<output class="waComms-count" data-wc-total hidden></output></div>'
            . '<fieldset class="waComms-scope"><legend class="webadminShell-visuallyHidden">' . WebAdminUi::text('A quién enviar', 'Nori bidali') . '</legend>'
            . '<label><input type="radio" name="scope" value="selection"' . (!$all ? ' checked' : '') . '>' . WebAdminUi::text('Elegir destinatarios', 'Hautatu hartzaileak') . '</label>'
            . '<label><input type="radio" name="scope" value="all"' . ($all ? ' checked' : '') . '>' . WebAdminUi::text('Todas las cuentas activas', 'Kontu aktibo guztiak') . '</label></fieldset>'
            . '<p class="waComms-hint">' . WebAdminUi::text(
                'Cada dirección recibirá un solo correo individual, aunque aparezca en varias categorías.',
                'Helbide bakoitzak mezu bakarra jasoko du, hainbat kategoriatan agertu arren.'
            ) . '</p>'
            . '<div class="waComms-stack" data-wc-selection>';
        if ($categories) {
            $html .= '<fieldset><legend>' . WebAdminUi::text('Categorías', 'Kategoriak') . '</legend><div class="waComms-tags">';
            foreach ($categories as $cat) {
                $html .= '<label>' . self::check('categories', $cat['id'], $draft) . self::e($cat['label']) . '</label>';
            }
            $html .= '</div></fieldset>';
        }
        $html .= '<fieldset data-wc-list><legend>' . WebAdminUi::text('Cuentas individuales', 'Banakako kontuak') . '</legend>'
            . self::filters(WebAdminUi::text('Buscar por nombre o correo', 'Bilatu izena edo helbide elektronikoa')) . '<div class="waComms-directory">';
        foreach ($people as $person) {
            $groups = json_encode(array_values($person['categories'] ?? []), JSON_THROW_ON_ERROR);
            $html .= '<label data-wc-row data-groups="' . self::e($groups) . '">'
                . self::check('people', $person['id'], $draft) . self::identity($person) . '</label>';
        }
        $html .= '</div>' . self::noResults() . '<small>' . WebAdminUi::text('Hasta 400 cuentas individuales.', 'Gehienez 400 kontu indibidual.') . '</small></fieldset></div></section>'
            . '<section class="waComms-box"><h2>' . WebAdminUi::text('2. Mensaje', '2. Mezua') . '</h2>'
            . '<label class="waComms-field">' . WebAdminUi::text('Asunto', 'Gaia') . '<input name="subject" required maxlength="150" value="'
            . self::e($draft['subject'] ?? '') . '" aria-describedby="waComms-subjectHelp"></label>'
            . '<small id="waComms-subjectHelp">' . WebAdminUi::text(
                'Hasta 150 caracteres. Algunos símbolos ocupan más espacio.',
                'Gehienez 150 karaktere. Ikur batzuek leku gehiago hartzen dute.'
            ) . '</small>'
            . '<label class="waComms-field">' . WebAdminUi::text('Texto del mensaje', 'Mezuaren testua') . '<textarea name="body" rows="12" required maxlength="10000"'
            . ' aria-describedby="waComms-bodyHelp">' . self::e($draft['body'] ?? '') . '</textarea></label>'
            . '<small id="waComms-bodyHelp">' . WebAdminUi::text(
                'Se conservan los párrafos. Para incluir un enlace, pega la dirección completa.',
                'Paragrafoak mantenduko dira. Esteka bat gehitzeko, itsatsi helbide osoa.'
            ) . ' '
            . '<span data-wc-length></span></small>'
            . '<p class="waComms-note" role="alert" data-wc-error hidden></p>'
            . '<div class="waComms-bar"><span class="waComms-hint">' . WebAdminUi::text(
                'El siguiente paso es la revisión.',
                'Hurrengo urratsa mezua berrikustea da.'
            ) . '</span>'
            . '<button type="submit" class="webadminAction webadminAction--primary">' . WebAdminUi::text('Revisar comunicado', 'Berrikusi jakinarazpena')
            . self::icon('forward') . '</button></div></section></div></form>';
        return $html;
    }

    private static function review(string $path, string $csrf, array $draft, array $review): string
    {
        $people = $review['recipients'] ?? [];
        $html = self::header(WebAdminUi::text('Revisar comunicado', 'Berrikusi jakinarazpena'), [
            WebAdminUi::text(
                'Revisa el asunto, el texto y las direcciones. El recuento ya descuenta los duplicados.',
                'Berrikusi gaia, testua eta helbideak. Helbide bakoitza behin bakarrik zenbatu da.'
            ),
            WebAdminUi::text('Volver a editar conserva la selección y el mensaje.', '«Editatu berriro» sakatuz gero, hautaketa eta mezua mantenduko dira.'),
            WebAdminUi::text(
                'Al confirmar se crea una cola de envío. Consulta después los resultados en el historial.',
                'Berrestean, mezuak bidalketa-ilaran jarriko dira. Kontsultatu emaitzak gero historian.'
            ),
        ]) . '<div class="waComms-columns">' . self::message($draft)
            . '<section class="waComms-box" data-wc-list><h2>' . self::people(count($people)) . '</h2>'
            . '<p class="waComms-hint">' . (($draft['scope'] ?? '') === 'all' ? WebAdminUi::text('Todas las cuentas activas', 'Kontu aktibo guztiak') . '.' : WebAdminUi::text('Selección personalizada.', 'Hautaketa pertsonalizatua.'))
            . ' ' . WebAdminUi::text(
                'Se enviará un correo individual a cada dirección.',
                'Helbide bakoitzera banakako mezu bat bidaliko da.'
            ) . '</p>' . self::filters(WebAdminUi::text('Buscar por nombre o correo', 'Bilatu izena edo helbide elektronikoa'))
            . '<ul class="waComms-directory" tabindex="0" aria-label="' . WebAdminUi::text('Direcciones seleccionadas', 'Hautatutako helbideak') . '">';
        foreach ($people as $person) {
            $html .= '<li data-wc-row>' . self::identity($person) . '</li>';
        }
        $html .= '</ul>' . self::noResults() . '</section></div>' . self::quotaNotice($review['quota'] ?? null)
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
            . self::icon('back') . WebAdminUi::text('Volver a editar', 'Editatu berriro') . '</button>';
        if ($people && !empty($review['id'])) {
            $html .= '<label class="waComms-confirm"><input type="checkbox" name="confirm" value="1" required>'
                . WebAdminUi::text('He revisado el mensaje y los destinatarios.', 'Mezua eta hartzaileak berrikusi ditut.') . '</label>'
                . '<button class="webadminAction webadminAction--primary" type="submit" name="action" value="confirm">'
                . self::icon('send') . (!empty($review['quota'])
                    ? WebAdminUi::text('Enviar cuando sea posible', 'Bidali ahal denean')
                    : WebAdminUi::text('Confirmar envío', 'Berretsi bidalketa')) . '</button>';
        }
        return $html . '</div></form>';
    }

    private static function detail(string $path, array $detail, bool $canCompose, string $csrf): string
    {
        $id = (int) $detail['id'];
        $html = self::header(WebAdminUi::text('Detalle del comunicado', 'Jakinarazpenaren xehetasunak'), [
            WebAdminUi::text(
                'Cada línea corresponde a una dirección. Aceptado indica que el servidor admitió el correo.',
                'Lerro bakoitzak helbide bat erakusten du. «Onartuta» egoerak zerbitzariak mezua onartu duela adierazten du.'
            ),
            WebAdminUi::text(
                'Si un resultado está por comprobar, verifica el envío antes de repetirlo. Podría haberse entregado.',
                'Emaitza egiaztatzeko badago, begiratu mezua iritsi den berriro bidali aurretik. Baliteke hartzaileak dagoeneko jasoa izatea.'
            ),
            WebAdminUi::text(
                'Reutilizar abre un nuevo borrador. Vuelve a revisar la selección, porque las cuentas pueden haber cambiado.',
                'Jakinarazpena berrerabiltzean zirriborro berri bat irekiko da. Berrikusi berriro hautaketa, baliteke kontuak aldatu izana.'
            ),
        ], $canCompose ? '<a class="webadminAction" href="' . $path . '?view=compose&amp;reuse=' . $id . '">'
            . self::icon('write') . WebAdminUi::text('Reutilizar comunicado', 'Berrerabili jakinarazpena') . '</a>' : '');
        $html .= '<div class="waComms-columns">' . self::message($detail['campaign'])
            . '<section class="waComms-box" data-wc-delivery="' . $id . '"'
            . ($detail['pending'] > 0 && empty($detail['paused']) ? ' data-wc-poll' : '')
            . '><div class="waComms-bar"><h2>' . WebAdminUi::text('Estado del envío', 'Bidalketaren egoera') . '</h2>'
            . self::badge($detail['status']) . '</div><div class="waComms-bar">' . self::time($detail['createdAt'])
            . ($detail['pending'] > 0 ? '<a class="webadminAction webadminAction--compact" href="' . $path
                . '?view=detail&amp;id=' . $id . '">' . WebAdminUi::text('Actualizar estado', 'Eguneratu egoera') . '</a>' : '') . '</div><dl class="waComms-stats">';
        foreach (['total' => WebAdminUi::text('Destinatarios', 'Hartzaileak'), 'pending' => WebAdminUi::text('Pendientes', 'Bidaltzeko'), 'sent' => WebAdminUi::text('Aceptados', 'Onartuak'),
            'failed' => WebAdminUi::text('Fallidos', 'Huts egin dutenak'), 'skipped' => WebAdminUi::text('Omitidos', 'Baztertutakoak'), 'uncertain' => WebAdminUi::text('Por comprobar', 'Egiaztatzeko'),
            'cancelled' => WebAdminUi::text('Cancelados', 'Bertan behera')] as $key => $label) {
            if ($key === 'cancelled' && empty($detail[$key])) continue;
            $html .= '<div><dt>' . $label . '</dt><dd>' . (int) $detail[$key] . '</dd></div>';
        }
        $html .= '</dl><p class="waComms-hint">' . WebAdminUi::text(
            'El servidor de correo confirma la aceptación. La entrega y la lectura no se pueden verificar.',
            'Posta-zerbitzariak mezua onartu duela berresten du. Ezin da egiaztatu hartzaileak mezua jaso edo irakurri duen.'
        ) . '</p>';
        if ($canCompose && !empty($detail['revision'])) {
            $html .= self::controls($path, $csrf, $detail);
        }
        if ($detail['uncertain'] > 0) {
            $html .= '<p class="waComms-note" role="alert">' . WebAdminUi::text(
                'Hay envíos sin confirmar. No se reintentarán automáticamente.',
                'Bidalketa batzuk baieztatu gabe daude. Ez dira automatikoki berriro bidaliko.'
            ) . ' '
                . WebAdminUi::text('Comprueba el resultado antes de repetirlos.', 'Egiaztatu emaitza berriro bidali aurretik.') . '</p>';
        }
        $html .= '</section></div><section class="waComms-box" data-wc-list><div class="waComms-bar">'
            . '<h2>' . WebAdminUi::text('Resultado por destinatario', 'Hartzaile bakoitzaren emaitza') . '</h2>' . self::counter() . '</div>'
            . self::filters(WebAdminUi::text('Buscar por nombre o correo', 'Bilatu izena edo helbide elektronikoa'), [], array_diff_key(self::STATES, ['partial' => 1, 'completed' => 1]))
            . '<ul class="waComms-rows">';
        foreach ($detail['recipients'] as $person) {
            $attempts = (int) $person['attempts'];
            $reason = self::REASONS[$person['reason'] ?? ''] ?? null;
            $html .= '<li class="waComms-row waComms-recipient" data-wc-row data-status="' . self::e($person['status']) . '">'
                . self::identity($person) . '<small>' . $attempts . WebAdminUi::text($attempts === 1 ? ' intento' : ' intentos', ' saiakera') . '</small>'
                . self::time($person['updatedAt']) . '<div class="waComms-result">' . self::badge($person['status'])
                . ($reason ? '<small>' . WebAdminUi::text(...$reason) . '</small>' : '') . '</div></li>';
        }
        return $html . '</ul>' . self::more() . '</section>';
    }

    public static function controls(string $path, string $csrf, array $detail): string
    {
        $form = '<form class="waComms-line" method="post" action="' . $path . '">' . self::hidden('csrf', $csrf)
            . self::hidden('id', (string) $detail['id']) . self::hidden('revision', $detail['revision']);
        $html = '';
        if ($detail['pending'] > 0) {
            $paused = $detail['paused'];
            $html .= $form . self::hidden('action', $paused ? 'resume' : 'pause')
                . '<button class="webadminAction">' . ($paused ? WebAdminUi::text('Reanudar envío','Jarraitu bidaltzen')
                : WebAdminUi::text('Pausar envío', 'Pausatu bidalketa')) . '</button></form>';
        }
        $actions = [];
        if ($detail['pending'] > 0) $actions['cancel'] = [WebAdminUi::text('Cancelar pendientes', 'Utzi zain daudenak bertan behera'),
            WebAdminUi::text('Dejar de enviar los mensajes que aún están en cola.', 'Ez bidali oraindik ilaran dauden mezuak.')];
        if ($detail['retryable'] > 0) $actions['retry'] = [WebAdminUi::text('Reintentar fallidos','Saiatu berriro huts egin dutenekin'),
            WebAdminUi::text('Volver a encolar solo los envíos fallidos.', 'Jarri berriro ilaran huts egin duten bidalketak soilik.')];
        foreach ($actions as $action => [$title,$explanation]) {
            $html .= '<details class="waComms-smtp"><summary>' . $title . '</summary>' . $form
                . self::hidden('action', $action) . '<label class="waComms-confirm"><input type="checkbox" name="confirm" required value="1">'
                . $explanation . '</label><button class="webadminAction">' . WebAdminUi::text('Confirmar','Berretsi') . '</button></form></details>';
        }
        return $html;
    }

    private static function filters(string $placeholder, array $types = [], array $states = []): string
    {
        $html = '<div class="waComms-filters" data-wc-filters hidden><label class="waComms-search">'
            . self::icon('search') . '<input type="search" autocomplete="off" aria-label="' . $placeholder
            . '" placeholder="' . $placeholder . '" data-wc-search></label>';
        foreach (['kind' => [WebAdminUi::text('Todos los tipos', 'Mota guztiak'), $types], 'status' => [WebAdminUi::text('Todos los estados', 'Egoera guztiak'), $states]] as $key => [$title, $options]) {
            if (!$options) {
                continue;
            }
            $html .= '<select aria-label="' . $title . '" data-wc-filter="' . $key . '"><option value="">' . $title . '</option>';
            foreach ($options as $value => $label) {
                $html .= '<option value="' . $value . '">' . WebAdminUi::text(...$label) . '</option>';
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
        return '<p class="waComms-hint" data-wc-empty role="status" hidden>' . WebAdminUi::text(
            'Sin resultados. Prueba otra búsqueda o cambia los filtros.',
            'Ez dago emaitzarik. Saiatu beste bilaketa batekin edo aldatu iragazkiak.'
        ) . '</p>';
    }

    private static function more(): string
    {
        return self::noResults() . '<button type="button" class="webadminAction" data-wc-more hidden>' . WebAdminUi::text('Mostrar más', 'Erakutsi gehiago') . '</button>';
    }

    private static function message(array $draft): string
    {
        return '<article class="waComms-box"><div class="waComms-line waComms-hint">' . self::icon('mail')
            . WebAdminUi::text('Mensaje', 'Mezua') . '</div><h2 dir="auto">' . self::e($draft['subject'] ?? '') . '</h2>'
            . (isset($draft['sender']) ? SenderView::identity($draft['sender']) : '')
            . '<div class="waComms-body" dir="auto" tabindex="0" role="region" aria-label="' . WebAdminUi::text('Texto del mensaje', 'Mezuaren testua') . '">'
            . self::e($draft['body'] ?? '') . '</div>'
            . (!empty($draft['sender']['signature']) ? '<p class="waComms-hint">' . nl2br(self::e($draft['sender']['signature']), false) . '</p>' : '')
            . '</article>';
    }

    private static function identity(array $person): string
    {
        $email = self::e($person['email']);
        $label = self::e($person['label'] ?? '');
        return '<span class="waComms-name"><strong>' . ($label ?: $email) . '</strong>'
            . '<small data-wc-email' . (!$label || $label === $email ? ' hidden' : '') . '>' . $email . '</small></span>';
    }

    public static function activity(array $rows): array
    {
        usort($rows, static fn(array $a, array $b) => strcmp($b['createdAt'], $a['createdAt']));
        $items = [];
        foreach ($rows as $item) {
            $kind = self::TYPES[$item['kind'] ?? ''] ?? self::TYPES['incident'];
            $status = self::STATES[$item['status'] ?? ''] ?? self::STATES['uncertain'];
            $address = preg_replace('/^(.).*@/u', '$1…@', $item['email'] ?? '');
            $items[] = ['kind'=>WebAdminUi::text(...$kind), 'status'=>WebAdminUi::text(...$status),
                'time'=>$item['createdAt'], 'address'=>$address];
        }
        return $items;
    }

    public static function reason(string $code): string
    {
        return isset(self::REASONS[$code]) ? WebAdminUi::text(...self::REASONS[$code]) : '';
    }

    public static function badge(string $status): string
    {
        $style = match ($status) {
            'completed', 'sent' => 'success',
            'failed', 'partial', 'uncertain' => 'alert',
            'pending', 'sending' => 'active',
            default => 'muted',
        };
        return '<span class="waComms-badge waComms-' . $style . '">' . WebAdminUi::text(...(self::STATES[$status] ?? ['Sin datos', 'Daturik ez'])) . '</span>';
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
        return '<time datetime="' . $date->format('c') . '">' . $date->format(WebAdminUi::text('d/m/Y H:i', 'Y/m/d H:i')) . ' UTC</time>';
    }

    private static function people(int $n): string
    {
        return $n . WebAdminUi::text($n === 1 ? ' destinatario' : ' destinatarios', ' hartzaile');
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
