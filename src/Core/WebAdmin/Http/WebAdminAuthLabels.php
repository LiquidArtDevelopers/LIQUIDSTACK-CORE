<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\WebAdmin\Support\WebAdminLocale;

/** Project-wide access screens, independent of the public CMS and of the visitor's account. */
final class WebAdminAuthLabels
{
    private const TEXT = [
        'admin' => ['es' => 'Panel de administración', 'eu' => 'Administrazio-panela'],
        'website' => ['es' => 'Ir a la web', 'eu' => 'Joan webgunera'],
        'login' => ['es' => 'Iniciar sesión', 'eu' => 'Hasi saioa'],
        'loginLegend' => ['es' => 'Datos de acceso', 'eu' => 'Sartzeko datuak'],
        'loginIntro' => [
            'es' => 'Usa el correo y la contraseña de tu cuenta de gestión.',
            'eu' => 'Erabili zure administrazio-kontuko helbide elektronikoa eta pasahitza.',
        ],
        'loginError' => [
            'es' => 'No se pudo iniciar sesión con esos datos.',
            'eu' => 'Ezin izan da saioa hasi datu horiekin.',
        ],
        'loginButton' => ['es' => 'Entrar al panel', 'eu' => 'Sartu panelean'],
        'back' => ['es' => 'Volver al acceso', 'eu' => 'Itzuli saioa hasteko orrira'],
        'email' => ['es' => 'Correo electrónico', 'eu' => 'Helbide elektronikoa'],
        'emailExample' => ['es' => 'nombre@dominio.com', 'eu' => 'izena@domeinua.eus'],
        'emailHint' => [
            'es' => 'Usa el correo asociado a tu acceso.',
            'eu' => 'Erabili zure kontuari lotutako helbide elektronikoa.',
        ],
        'password' => ['es' => 'Contraseña', 'eu' => 'Pasahitza'],
        'passwordExample' => ['es' => 'Escribe tu contraseña', 'eu' => 'Idatzi zure pasahitza'],
        'passwordHint' => [
            'es' => 'Introduce tu contraseña actual.',
            'eu' => 'Idatzi oraingo pasahitza.',
        ],
        'show' => ['es' => 'Mostrar contraseña', 'eu' => 'Erakutsi pasahitza'],
        'hide' => ['es' => 'Ocultar contraseña', 'eu' => 'Ezkutatu pasahitza'],
        'forgot' => ['es' => '¿Has olvidado tu contraseña?', 'eu' => 'Pasahitza ahaztu duzu?'],
        'recover' => ['es' => 'Recuperar contraseña', 'eu' => 'Berreskuratu pasahitza'],
        'request' => ['es' => 'Solicitar instrucciones', 'eu' => 'Eskatu jarraibideak'],
        'recoverIntro' => [
            'es' => 'Si existe una cuenta disponible para ese correo, enviaremos un enlace de un solo uso.',
            'eu' => 'Helbide horri lotutako kontu bat erabilgarri badago, behin bakarrik erabiltzeko esteka bidaliko dizugu.',
        ],
        'send' => ['es' => 'Enviar instrucciones', 'eu' => 'Bidali jarraibideak'],
        'checkMail' => ['es' => 'Revisa tu correo', 'eu' => 'Begiratu posta elektronikoa'],
        'sent' => [
            'es' => 'Si existe una cuenta disponible para el correo indicado, recibirás las instrucciones para continuar.',
            'eu' => 'Helbide horri lotutako kontu bat erabilgarri badago, jarraitzeko argibideak jasoko dituzu.',
        ],
        'mailError' => ['es' => 'No se pudo completar la solicitud', 'eu' => 'Ezin izan da eskaera osatu'],
        'mailRetry' => [
            'es' => 'No hemos podido enviar las instrucciones en este momento. Inténtalo de nuevo.',
            'eu' => 'Ezin izan ditugu jarraibideak bidali. Saiatu berriro.',
        ],
        'retry' => ['es' => 'Volver a intentarlo', 'eu' => 'Saiatu berriro'],
        'activate' => ['es' => 'Activar acceso', 'eu' => 'Aktibatu kontua'],
        'change' => ['es' => 'Cambiar contraseña', 'eu' => 'Aldatu pasahitza'],
        'save' => ['es' => 'Guardar contraseña', 'eu' => 'Gorde pasahitza'],
        'account' => ['es' => 'Cuenta', 'eu' => 'Kontua'],
        'define' => ['es' => 'Define tu contraseña', 'eu' => 'Aukeratu pasahitza'],
        'defineIntro' => [
            'es' => 'Completa y confirma la nueva contraseña.',
            'eu' => 'Idatzi eta berretsi pasahitz berria.',
        ],
        'requirements' => ['es' => 'Requisitos de la contraseña', 'eu' => 'Pasahitzaren baldintzak'],
        'length' => ['es' => '8 caracteres o más', 'eu' => 'Gutxienez 8 karaktere'],
        'lowercase' => ['es' => 'Una minúscula', 'eu' => 'Letra xehe bat'],
        'uppercase' => ['es' => 'Una mayúscula', 'eu' => 'Letra larri bat'],
        'number' => ['es' => 'Un número', 'eu' => 'Zenbaki bat'],
        'symbol' => ['es' => 'Un signo', 'eu' => 'Ikur bat'],
        'match' => ['es' => 'Ambas coinciden', 'eu' => 'Bi pasahitzak berdinak dira'],
        'progress' => [
            'es' => 'Has completado %complete% de %total% requisitos.',
            'eu' => '%total% baldintzetatik %complete% bete dituzu.',
        ],
        'complete' => ['es' => 'Todos los requisitos están completos.', 'eu' => 'Baldintza guztiak bete dituzu.'],
        'newPassword' => ['es' => 'Nueva contraseña', 'eu' => 'Pasahitz berria'],
        'newHint' => [
            'es' => 'Debe cumplir todos los requisitos indicados.',
            'eu' => 'Adierazitako baldintza guztiak bete behar ditu.',
        ],
        'confirm' => ['es' => 'Confirma la contraseña', 'eu' => 'Berretsi pasahitza'],
        'repeat' => ['es' => 'Repite la contraseña', 'eu' => 'Idatzi berriro pasahitza'],
        'repeatHint' => ['es' => 'Repite la nueva contraseña.', 'eu' => 'Idatzi berriro pasahitz berria.'],
        'actionError' => [
            'es' => 'No se pudo completar la operación. Revisa los datos e inténtalo de nuevo.',
            'eu' => 'Ezin izan da eragiketa osatu. Egiaztatu datuak eta saiatu berriro.',
        ],
        'unavailable' => ['es' => 'Enlace no disponible', 'eu' => 'Esteka ez dago erabilgarri'],
        'invalid' => [
            'es' => 'Este enlace no es válido o ya no está disponible.',
            'eu' => 'Esteka ez da baliozkoa edo ez dago erabilgarri.',
        ],
        'newLink' => [
            'es' => 'Si estabas activando tu acceso, pide al administrador que reenvíe la invitación. Si ya tenías contraseña, puedes solicitar otro enlace.',
            'eu' => 'Kontua aktibatzen ari bazinen, eskatu administratzaileari gonbidapena berriro bidaltzeko. Lehendik pasahitza bazenuen, beste esteka bat eska dezakezu.',
        ],
        'recoverExisting' => ['es' => 'Recuperar una contraseña existente', 'eu' => 'Berreskuratu lehengo pasahitza'],
        'activated' => [
            'es' => 'Tu acceso se ha activado. Ya puedes iniciar sesión.',
            'eu' => 'Kontua aktibatu da. Orain saioa has dezakezu.',
        ],
        'updated' => [
            'es' => 'Tu contraseña se ha actualizado. Ya puedes iniciar sesión.',
            'eu' => 'Pasahitza aldatu da. Orain saioa has dezakezu.',
        ],
    ];

    public static function locale(string $locale): string
    {
        $language = explode('-', WebAdminLocale::normalize($locale))[0];
        return isset(self::TEXT['login'][$language]) ? $language : 'es';
    }

    public function __construct(public readonly string $language = 'es')
    {
    }

    public function text(string $key): string
    {
        return self::TEXT[$key][$this->language] ?? self::TEXT[$key]['es'];
    }

    public function html(string $key): string
    {
        return htmlentities($this->text($key), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
