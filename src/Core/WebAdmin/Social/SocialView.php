<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Social;

use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminPageDocumentRenderer;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;

final class SocialView
{
    private const SUCCESS = [
        'saved' => 'Selección publicada. La portada ya utiliza estos ajustes.',
        'connected' => 'Cuenta vinculada. Pulsa «Sincronizar ahora» para consultar las publicaciones y elige cómo mostrarlas.',
        'cancelled' => 'Has cancelado la conexión. La selección sigue igual.',
        'disconnected' => 'Se ha retirado la conexión local con Instagram.',
        'synced' => 'Sincronización completada.',
    ];
    private const ERRORS = [
        'social.post' => 'Revisa los enlaces. Usa enlaces de publicaciones o reels de esta cuenta, sin repetirlos.',
        'social.slots' => 'Con el perfil en el primer marco solo caben dos enlaces fijos. Retira uno o desmarca el perfil.',
        'social.conflict' => 'Alguien ha cambiado la selección. Tu propuesta sigue abajo. Abre la versión actual en otra pestaña para comparar antes de repetir los cambios.',
        'social.challenge' => 'La autorización ha caducado o pertenece a otra sesión. Vuelve a conectar Instagram desde este navegador.',
        'social.storage' => 'No se pudo confirmar la publicación. Revisa la versión actual y los permisos del almacenamiento privado.',
        'social.rate' => 'Espera 15 minutos entre intentos de sincronización.',
        'social.unavailable' => 'No se pudo completar la operación. Revisa la configuración, los permisos y la cuenta de Instagram.',
    ];

    public function __construct(private readonly WebAdminShellRenderer $shell = new WebAdminShellRenderer())
    {
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function hidden(string $key, string $value): string
    {
        return '<input type="hidden" name="' . $key . '" value="' . self::e($value) . '">';
    }

    public function page(string $path, WebAdminShellContext $shell, string $csrf, array $live, string $message, array $draft): string
    {
        $current = $draft ?: $live;
        $token = self::hidden('csrf', $csrf);
        $url = self::e($path);
        $username = self::e($live['username']);
        $html = '<section class="socialAdmin"><header><h1>Redes sociales</h1>'
            . '<p>Elige lo que aparece en la galería de Instagram de tu web.</p></header>';
        if ($message !== '') {
            $ok = isset(self::SUCCESS[$message]);
            $text = self::SUCCESS[$message] ?? self::ERRORS[$message] ?? 'Revisa la selección y comprueba la conexión para usar las opciones automáticas.';
            $html .= '<p class="socialAdmin-note" role="' . ($ok ? 'status' : 'alert') . '">' . self::e($text) . '</p>';
        }
        $html .= '<div class="socialAdmin-columns"><form class="socialAdmin-editor" method="post" action="' . $url . '/save">'
            . $token . self::hidden('version', $current['version'])
            . (!empty($live['draft']) ? '<p class="socialAdmin-note" role="status">Los enlaces fijos se mantienen en borrador. Revisa y publica la selección cuando quieras mostrarlos.</p>' : '')
            . '<fieldset><legend>Cómo elegir las publicaciones</legend>';
        $modes = [
            'manual' => ['Manual', 'Elige los enlaces y el orden. Funciona con cuentas personales públicas.'],
            'mixed' => ['Mixto', 'Fija enlaces y completa los espacios libres con las novedades de Instagram.'],
            'automatic' => ['Automático', 'Usa las publicaciones más recientes. Los enlaces fijos se conservan sin mostrarse.'],
        ];
        foreach ($modes as $value => [$label, $description]) {
            $disabled = $value !== 'manual' && !$live['connected'];
            $html .= '<label class="socialAdmin-choice"><input type="radio" name="mode" value="' . $value . '"'
                . ($current['mode'] === $value ? ' checked' : '') . ($disabled ? ' disabled' : '') . ' required>'
                . '<span><strong>' . $label . '</strong> ' . $description . '</span></label>';
        }
        if (!$live['connected']) {
            $html .= '<p class="socialAdmin-help">Los modos mixto y automático requieren una cuenta profesional conectada.</p>';
        }
        $html .= '</fieldset><fieldset><legend>Tres marcos en portada</legend>'
            . '<label class="socialAdmin-choice"><input type="checkbox" name="profile" value="1"'
            . ($current['profile'] ? ' checked' : '') . '><span>Reservar el primer marco para las novedades de @' . $username . '</span></label>'
            . '<p class="socialAdmin-help" id="social-tips">Pega los enlaces que obtienes con «Compartir» y «Copiar enlace» en Instagram. '
            . 'Elige solo publicaciones públicas que se puedan insertar y que tengas permiso para mostrar. '
            . 'Los espacios vacíos se saltan. Con el perfil activado caben dos enlaces fijos.</p>';
        for ($i = 1; $i <= 3; $i++) {
            $link = self::e($current['posts'][$i - 1] ?? '');
            $html .= '<div class="socialAdmin-row"><label for="social-link-' . $i . '">Enlace fijo ' . $i . '</label>'
                . '<div><input id="social-link-' . $i . '" type="url" name="post' . $i . '" value="' . $link . '" '
                . 'maxlength="2048" placeholder="https://www.instagram.com/p/…" autocapitalize="off" autocomplete="off" spellcheck="false" aria-describedby="social-tips">';
            if ($i > 1) {
                $html .= '<button type="button" class="socialAdmin-up" data-social-up="' . $i . '" hidden aria-label="Subir el enlace ' . $i . ' una posición">↑ Subir</button>';
            }
            $html .= '</div></div>';
        }
        $html .= '<p role="status" data-social-feedback></p></fieldset>'
            . '<p class="socialAdmin-help">En modo manual, si quitas el perfil y vacías los enlaces se ocultará la galería.</p>'
            . '<div class="socialAdmin-actions">';
        if ($message === 'social.conflict') {
            $html .= '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">Abrir la versión actual en otra pestaña</a>';
        } else {
            $html .= '<button type="submit" class="socialAdmin-primary">Publicar selección</button>';
        }
        $html .= '<a href="' . $url . '">Descartar cambios</a></div></form>'
            . $this->account($url, $username, $token, $live)
            . '</div></section>';
        return $this->shell->render('Redes sociales', $html, $shell);
    }

    private function account(string $path, string $username, string $token, array $live): string
    {
        $external = ' target="_blank" rel="noopener noreferrer"';
        $html = '<aside class="socialAdmin-summary"><h2>Cuenta de Instagram</h2>'
            . '<a href="https://www.instagram.com/' . $username . '/"' . $external . '>@' . $username . ' ↗</a>';
        if ($live['connected']) {
            $html .= '<p><strong>Conectada</strong></p><p>Última sincronización<br>'
                . ($live['synced_at'] ? gmdate('d/m/Y H:i', $live['synced_at']) . ' UTC' : 'Pendiente') . '</p>'
                . '<p>Acceso válido hasta el ' . gmdate('d/m/Y H:i', $live['expires_at']) . ' UTC</p>'
                . '<form method="post" action="' . $path . '/sync">' . $token . '<button>Sincronizar ahora</button></form>';
        } elseif ($live['configured']) {
            $html .= '<p>Sin conexión. Puedes seguir seleccionando publicaciones manualmente.</p>'
                . '<p>Conecta una cuenta profesional para actualizar la galería. Instagram te pedirá permiso para consultar el perfil y las publicaciones.</p>'
                . '<form method="post" action="' . $path . '/connect">' . $token . '<button>Conectar Instagram</button></form>';
        } else {
            $html .= '<p>Selección manual disponible. La integración con Meta aún no está configurada en este sitio.</p>';
        }
        if ($live['has_authorization']) {
            $html .= '<details><summary>Desconectar Instagram</summary><form method="post" action="' . $path . '/disconnect">' . $token
                . '<p>Se volverá al modo manual y se conservará la opción del perfil. '
                . ($live['mode'] === 'automatic' ? 'Los enlaces fijos quedarán en borrador hasta que publiques la selección.' : 'Se mantendrán los enlaces fijos publicados.') . '</p>'
                . '<label class="socialAdmin-choice"><input type="checkbox" name="confirm" value="1" required>'
                . '<span>Quiero retirar el acceso de esta web y detener las actualizaciones.</span></label>'
                . '<button>Confirmar desconexión</button></form></details>';
        }
        $html .= '<h2>' . (!empty($live['draft']) ? 'Enlaces en borrador' : 'Selección guardada') . '</h2><p>Modo ' . match ($live['mode']) {
            'automatic' => 'automático',
            'mixed' => 'mixto',
            default => 'manual',
        } . ($live['profile'] ? ' con perfil' : ' sin perfil') . '</p>';
        if ($live['posts']) {
            $html .= '<ol>';
            foreach ($live['posts'] as $link) {
                if (preg_match('~\Ahttps://www\.instagram\.com/(?:p|reel)/[A-Za-z0-9_-]{5,32}/\z~', $link)) {
                    $html .= '<li><a href="' . self::e($link) . '"' . $external . '>Ver ' . self::e(basename($link)) . ' en Instagram ↗</a></li>';
                }
            }
            $html .= '</ol>';
        } else {
            $html .= '<p>Sin enlaces fijos.</p>';
        }
        return $html . '<p class="socialAdmin-help">Los enlaces se abren en otra pestaña. Este panel no carga contenido de Instagram.</p>'
            . '<p class="socialAdmin-help">En la web, la galería se muestra al aceptar las cookies de redes sociales y de marketing.</p></aside>';
    }

    public function bridge(string $path, #[\SensitiveParameter] array $values): string
    {
        $body = '<main class="socialAdmin socialAdmin-bridge"><h1>Volver de Instagram</h1>'
            . '<form method="post" action="' . self::e($path) . '/confirm" data-social-bridge>'
            . self::hidden('state', $values['state']) . self::hidden('code', $values['code'] ?? '')
            . '<button class="socialAdmin-primary">Continuar en Administración</button></form></main>';
        return (new WebAdminPageDocumentRenderer())->render('Volver de Instagram', $body, new WebAdminPageAssets(
            ['/assets/modules/webadmin/webadmin-social.css'], ['/assets/modules/webadmin/webadmin-social.js']
        ));
    }

    public function start(string $path, WebAdminShellContext $shell, string $url): string
    {
        return $this->shell->render('Conectar Instagram', '<section class="socialAdmin"><h1>Conectar Instagram</h1>'
            . '<p>Completa la autorización en Instagram y vuelve a esta pestaña en menos de diez minutos.</p>'
            . '<div class="socialAdmin-actions"><a data-social-start rel="noreferrer" href="' . self::e($url)
            . '">Continuar en Instagram</a><a href="' . self::e($path) . '">Cancelar</a></div></section>', $shell);
    }

    public function confirm(string $path, WebAdminShellContext $shell, string $csrf, string $state, string $code, string $username): string
    {
        $cancel = $code === '';
        $title = $cancel ? 'Autorización cancelada' : 'Confirmar conexión';
        return $this->shell->render($title, '<section class="socialAdmin"><h1>' . $title . '</h1>'
            . '<p>' . ($cancel ? 'La selección sigue igual.' : 'Conecta únicamente @' . self::e($username) . '. Se verificará la cuenta antes de guardar el acceso.') . '</p>'
            . '<form method="post" class="socialAdmin-actions" action="' . self::e($path) . '/callback">'
            . self::hidden('csrf', $csrf) . self::hidden('state', $state) . self::hidden('code', $code)
            . '<button class="socialAdmin-primary">' . ($cancel ? 'Volver a Redes sociales' : 'Confirmar conexión') . '</button>'
            . ($cancel ? '' : '<button type="submit" name="cancel" value="1">Cancelar</button>')
            . '</form></section>', $shell);
    }
}
