<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Http\WebAdminUi as Ui;
use App\Core\WebAdmin\Http\WebAdminContextHelp;

final class SenderView
{
    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** The path has been escaped by CommunicationsView. */
    public static function link(string $path): string
    {
        return '<a class="webadminAction" href="' . $path . '?view=sender">'
            . Ui::text('Cuenta remitente', 'Bidaltzailearen kontua') . '</a>';
    }

    public static function identity(array $sender): string
    {
        return '<p class="waComms-hint"><strong>' . Ui::text('De', 'Nork') . '</strong> · '
            . self::e($sender['name']) . ' &lt;' . self::e($sender['from']) . '&gt;'
            . ($sender['reply'] !== '' ? '<br>' . Ui::text('Responder a', 'Erantzun helbide honetara')
                . ' · ' . self::e($sender['reply']) : '') . '</p>';
    }

    public static function render(string $path, string $csrf, array $sender): string
    {
        $csrfId = '<input type="hidden" name="csrf" value="' . self::e($csrf) . '">'
            . '<input type="hidden" name="id" value="' . self::e($sender['id']) . '">';
        $field = static fn(string $name, string $label, int $length, string $type = 'text', bool $optional = false): string =>
            '<label class="waComms-field">' . $label . '<input type="' . $type . '" name="' . $name . '"'
            . ($optional ? '' : ' required') . ' maxlength="' . $length . '"'
            . ($type === 'password' ? ' autocomplete="new-password"' : ' value="' . self::e((string) $sender[$name]) . '"')
            . '></label>';
        $html = '<header class="waComms-line"><h1 id="waComms-title">' . Ui::text('Cuenta remitente', 'Bidaltzailearen kontua') . '</h1>'
            . WebAdminContextHelp::steps(Ui::text('Ayuda del remitente', 'Bidaltzaileari buruzko laguntza'), [
                Ui::text('Usa una dirección autorizada por tu proveedor. Se mostrará a los destinatarios junto al nombre elegido.',
                    'Erabili hornitzaileak baimendutako helbide bat. Hartzaileek aukeratutako izenaren ondoan ikusiko dute.'),
                Ui::text('Si quieres recibir las respuestas en otro buzón, indica esa dirección en «Responder a».',
                    'Erantzunak beste postontzi batean jaso nahi badituzu, adierazi helbidea «Erantzun helbide honetara» eremuan.'),
                Ui::text('Al cambiar de cuenta SMTP se comprueba la conexión antes de guardar. La entrega de cada mensaje se consulta en el historial.',
                    'SMTP kontua aldatzean, konexioa egiaztatzen da gorde aurretik. Mezu bakoitzaren egoera historian ikus daiteke.'),
            ]) . '</header>'
            . '<form method="post" action="' . $path . '" class="waComms-stack">' . $csrfId
            . '<input type="hidden" name="action" value="saveSender"><section class="waComms-box">'
            . '<h2>' . Ui::text('Correo de los comunicados', 'Jakinarazpenetarako helbidea') . '</h2>'
            . '<p class="waComms-hint">' . Ui::text('Las invitaciones y la recuperación de contraseñas mantienen su propia cuenta.',
                'Gonbidapenek eta pasahitza berreskuratzeko mezuek beren kontua erabiltzen jarraituko dute.') . '</p>'
            . '<div class="waComms-columns">' . $field('name', Ui::text('Nombre del remitente','Bidaltzailearen izena'), 120)
            . $field('from', Ui::text('Correo del remitente','Bidaltzailearen helbidea'), 254, 'email') . '</div>'
            . $field('reply', Ui::text('Responder a (opcional)', 'Erantzun helbide honetara (aukerakoa)'), 254, 'email', true)
            . '<label class="waComms-field">' . Ui::text('Firma (opcional)', 'Sinadura (aukerakoa)')
            . '<textarea rows="3" maxlength="1000" name="signature">' . self::e($sender['signature'] ?? '') . '</textarea></label>'
            . '</section>';
        if ($sender['local']) {
            $html .= '<p class="waComms-note">' . Ui::text('Solo se entrega en el buzón local.', 'Tokiko postontzira bakarrik bidaltzen da.') . '</p>';
        } else {
            $html .= '<details class="waComms-box waComms-smtp"><summary>'
                . Ui::text('Servidor de correo (SMTP)', 'Posta-zerbitzaria (SMTP)') . ' · ' . self::e($sender['host']) . '</summary>'
                . '<div class="waComms-stack"><div class="waComms-columns">'
                . $field('host', Ui::text('Servidor autorizado','Baimendutako zerbitzaria'), 253)
                . $field('port', Ui::text('Puerto','Ataka'), 5, 'number') . '</div>'
                . '<label class="waComms-field">' . Ui::text('Conexión segura', 'Konexio segurua') . '<select name="encryption">';
            foreach (['starttls'=>'STARTTLS · 587', 'smtps'=>'SMTPS · 465'] as $value=>$label) {
                $html .= '<option value="' . $value . '"' . ($sender['encryption'] === $value ? ' selected' : '') . '>' . $label . '</option>';
            }
            $html .= '</select></label><div class="waComms-columns">'
                . $field('username', Ui::text('Usuario SMTP','SMTP erabiltzailea'), 254)
                . $field('password', Ui::text('Nueva contraseña SMTP','SMTP pasahitz berria'), 4096, 'password', true)
                . '</div><small>' . Ui::text('Deja la contraseña vacía para conservar la de esta cuenta.',
                    'Utzi pasahitza hutsik kontu honetako pasahitzari eusteko.') . '</small></div></details>';
        }
        $html .= '<div class="waComms-line"><button class="webadminAction webadminAction--primary">'
            . Ui::text('Guardar remitente', 'Gorde bidaltzailea') . '</button></div></form>';
        if ($sender['id'] !== 'default') {
            $html .= '<details class="waComms-box waComms-smtp"><summary>'
                . Ui::text('Volver a la cuenta del panel', 'Erabili berriro paneleko kontua') . '</summary>'
                . '<form class="waComms-stack" method="post" action="' . $path . '">' . $csrfId
                . '<input type="hidden" name="action" value="resetSender"><label class="waComms-confirm">'
                . '<input type="checkbox" name="confirm" required value="1">'
                . Ui::text('Eliminar la configuración propia de Comunicados.', 'Kendu jakinarazpenetarako ezarpen bereziak.')
                . '</label><button class="webadminAction">' . Ui::text('Restaurar cuenta', 'Berrezarri kontua') . '</button></form></details>';
        }
        return $html;
    }
}
