<?php

declare(strict_types=1);

namespace App\Core\Mail;

use App\Core\Accounts\Domain\ResetMessage;
use App\Core\WebAdmin\Mail\WebAdminMailMessage;
use DateTimeZone;
use SensitiveParameter;

/** Project adapters own the trusted origin, routes and delivery. CORE owns the copy and styling. */
final class AccountEmail
{
    public static function create(
        ResetMessage $message,
        string $brand,
        #[SensitiveParameter] string $actionUrl,
        bool $registration = false,
        ?DateTimeZone $timezone = null
    ): WebAdminMailMessage {
        $locale = TransactionalEmail::language($message->locale());
        $purpose = $message->isInvitation() ? 'invite' : ($registration ? 'signup' : 'reset');
        $expiry = $message->expiresAt()->setTimezone($timezone ?? new DateTimeZone('UTC'));
        $date = $expiry->format($locale === 'es' ? 'd/m/Y H:i T' : 'Y-m-d H:i T');
        $notice = match ($locale) {
            'eu' => "Esteka behin bakarrik erabil daiteke eta une honetan iraungiko da ($date). "
                . 'Mezua espero ez bazenuen, ez egin kasurik.',
            'en' => "This single-use link expires on $date. If you did not expect this email, you can ignore it.",
            default => "El enlace es de un solo uso y caduca el $date. Si no esperabas este mensaje, puedes ignorarlo.",
        };
        [$title, $intro, $label] = match ($locale) {
            'eu' => match ($purpose) {
                'invite' => ['Aktibatu zure kontua', 'Gonbidapen bat jaso duzu. Sortu pasahitza zure kontuan sartzeko.', 'Sortu pasahitza'],
                'signup' => ['Berretsi helbide elektronikoa', 'Berretsi helbide elektronikoa eta sortu pasahitza. Kontua bazenuen, pasahitza aldatu ahal izango duzu.', 'Berretsi helbidea'],
                default => ['Berreskuratu sarbidea', 'Sortu pasahitz berri bat zure kontuan berriz sartzeko.', 'Sortu pasahitz berria'],
            },
            'en' => match ($purpose) {
                'invite' => ['Activate your account', 'You have been invited to join. Create a password to sign in.', 'Create my password'],
                'signup' => ['Confirm your email address', 'Confirm your email address and create a password. If you already have an account, you can change your password.', 'Confirm my email'],
                default => ['Recover your account', 'Set a new password to sign in to your account again.', 'Set a new password'],
            },
            default => match ($purpose) {
                'invite' => ['Activa tu cuenta', 'Has recibido una invitación. Crea tu contraseña para acceder a tu cuenta.', 'Crear mi contraseña'],
                'signup' => ['Confirma tu correo', 'Confirma tu correo y crea una contraseña. Si ya tenías una cuenta, podrás cambiar tu contraseña.', 'Confirmar mi correo'],
                default => ['Recupera el acceso a tu cuenta', 'Crea una nueva contraseña para volver a acceder a tu cuenta.', 'Crear una nueva contraseña'],
            },
        };

        return self::message(
            $message->email(),
            $locale,
            $brand,
            $title,
            $intro,
            $label,
            $actionUrl,
            $notice
        );
    }

    public static function webAdmin(
        #[SensitiveParameter] string $recipient,
        string $locale,
        string $brand,
        #[SensitiveParameter] string $actionUrl,
        bool $invitation
    ): WebAdminMailMessage {
        $locale = TransactionalEmail::language($locale);
        [$title, $intro, $label, $notice] = match ($locale) {
            'eu' => $invitation ? [
                'Aktibatu webgunea kudeatzeko sarbidea',
                'Webgune hau kudeatzeko gonbidapena jaso duzu. Sortu pasahitza administrazio-panelean sartzeko.',
                'Sortu pasahitza',
                'Esteka pertsonala da, behin bakarrik erabil daiteke eta iraungi egiten da. Gonbidapena espero ez bazenuen, ez egin kasurik.',
            ] : [
                'Berrezarri webgunea kudeatzeko pasahitza',
                'Administrazio-paneleko pasahitza aldatzeko eskaera jaso dugu.',
                'Sortu pasahitz berria',
                'Esteka pertsonala da, behin bakarrik erabil daiteke eta iraungi egiten da. Zuk eskatu ez baduzu, ez egin kasurik mezu honi.',
            ],
            'en' => $invitation ? [
                'Activate your website admin access',
                'You have been invited to manage this website. Create a password to sign in to the admin panel.',
                'Create my password',
                'This personal link expires and can only be used once. If you were not expecting this invitation, you can ignore it.',
            ] : [
                'Reset your website admin password',
                'We received a request to change your password for the admin panel.',
                'Create a new password',
                'This personal link expires and can only be used once. If you did not request a reset, you can ignore this message.',
            ],
            default => $invitation ? [
                'Activa tu acceso a la gestión web',
                'Te han invitado a gestionar este sitio web. Crea tu contraseña para entrar en el panel de administración.',
                'Crear mi contraseña',
                'El enlace es personal, de un solo uso y caduca. Si no esperabas esta invitación, puedes ignorar el mensaje.',
            ] : [
                'Restablece tu contraseña de gestión web',
                'Hemos recibido una solicitud para cambiar tu contraseña del panel de administración.',
                'Crear una nueva contraseña',
                'El enlace es personal, de un solo uso y caduca. Si no hiciste esta solicitud, puedes ignorar el mensaje.',
            ],
        };
        return self::message($recipient, $locale, $brand, $title, $intro, $label, $actionUrl, $notice);
    }

    private static function message(
        #[SensitiveParameter] string $recipient,
        string $locale,
        string $brand,
        string $title,
        string $intro,
        string $label,
        #[SensitiveParameter] string $actionUrl,
        string $notice
    ): WebAdminMailMessage {
        return new WebAdminMailMessage(
            $recipient,
            null,
            $title,
            "$brand\n$title\n\n$intro\n\n$label\n$actionUrl\n\n$notice\n\nLiquid Art Developers · LiquidStack",
            TransactionalEmail::render(
                $locale,
                $brand,
                $title,
                $intro,
                actionLabel: $label,
                actionUrl: $actionUrl,
                notice: $notice
            )
        );
    }
}
