<?php

declare(strict_types=1);

namespace App\Core\Commerce\Http;

use App\Core\Commerce\CommerceInput;
use App\Core\Commerce\CommerceInquiryPhone;
use App\Core\WebAdmin\Http\WebAdminUi;

final class CommerceInquiryContactRenderer
{
    /** A reply is always addressed by the server, using the original inquiry. */
    public static function render(
        string $basePath,
        string $id,
        string $email,
        string $phone,
        string $locale,
        ?string $region,
        ?string $csrf,
        string $lastStatus = ''
    ): string {
        $targets = CommerceInquiryPhone::links($phone, $region);
        $channels = '';
        if ($targets['tel'] !== null) {
            $channels .= '<a class="webadminAction" href="tel:' . $targets['tel'] . '">'
                . self::icon('phone') . WebAdminUi::text('Llamar', 'Deitu') . '</a>';
        }
        if ($targets['whatsapp'] !== null) {
            $channels .= '<a class="webadminAction" href="https://wa.me/' . $targets['whatsapp']
                . '" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">'
                . self::icon('chat') . 'WhatsApp</a>';
        }
        $reply = '';
        if ($csrf !== null && $id !== '' && $email !== '') {
            // The suggested subject belongs to the customer, independently of the operator's panel.
            $subject = match (strtolower(explode('-', $locale, 2)[0])) {
                'eu' => 'Zure kontsultaren erantzuna',
                'fr' => 'Réponse à votre demande',
                'en' => 'Re: Your enquiry',
                default => 'Respuesta a tu consulta',
            };
            $reply = '<details class="commerceReply"><summary class="webadminAction webadminAction--primary">'
                . self::icon('mail') . WebAdminUi::text('Responder por correo', 'Erantzun posta elektronikoz') . '</summary>'
                . '<form data-commerce-reply method="post" action="' . self::escape(rtrim($basePath, '/') . '/inquiries/reply') . '">'
                . '<input type="hidden" name="csrf" value="' . self::escape($csrf) . '">'
                . '<input type="hidden" name="inquiry" value="' . self::escape($id) . '">'
                . '<input type="hidden" name="operation" value="' . CommerceInput::newUuid() . '">'
                . '<p>' . WebAdminUi::text('Para', 'Hartzailea') . ' <strong>' . self::escape($email) . '</strong></p>'
                . '<label>' . WebAdminUi::text('Asunto', 'Gaia')
                . '<input type="text" name="subject" required maxlength="180" value="' . self::escape($subject) . '"></label>'
                . '<label>' . WebAdminUi::text('Mensaje', 'Mezua')
                . '<textarea name="message" rows="6" required maxlength="10000"></textarea></label>'
                . '<div class="webadminCommerce-actions"><button class="webadminAction" type="button" data-commerce-reply-cancel hidden>'
                . WebAdminUi::text('Cancelar', 'Utzi') . '</button>'
                . '<button class="webadminAction webadminAction--primary" type="submit">'
                . WebAdminUi::text('Enviar respuesta', 'Bidali erantzuna') . '</button></div>'
                . '</form></details>';
        }
        if ($reply === '' && $channels === '') {
            return '';
        }

        $status = match ($lastStatus) {
            'pending' => WebAdminUi::text('Última respuesta en cola.', 'Azken erantzuna ilaran dago.'),
            'processing' => WebAdminUi::text('Enviando la última respuesta.', 'Azken erantzuna bidaltzen ari da.'),
            'sent' => WebAdminUi::text('Última respuesta enviada.', 'Azken erantzuna bidali da.'),
            'failed' => WebAdminUi::text(
                'Falló el envío de la última respuesta. Revisa el correo antes de volver a intentarlo.',
                'Ezin izan da azken erantzuna bidali. Egiaztatu helbide elektronikoa berriro saiatu aurretik.'
            ),
            default => '',
        };
        $confirmation = WebAdminUi::text('Respuesta en cola para ' . $email . '.', 'Erantzuna ilaran dago (' . $email . ').');
        $receipt = $reply === '' ? '' : '<p class="commerceNotice commerceQueued" id="reply-queued" role="status"'
            . ' data-confirmation="' . self::escape($confirmation) . '">' . $status . '</p>';
        return '<div class="commerceContactActions">' . $reply . $channels . $receipt . '</div>';
    }

    private static function icon(string $name): string
    {
        $path = match ($name) {
            'mail' => 'M3 5h18v14H3z M3 6l9 7 9-7',
            'phone' => 'M5 3h4l2 5-3 2c1 3 3 5 6 6l2-3 5 2v4a2 2 0 0 1-2 2A17 17 0 0 1 3 5a2 2 0 0 1 2-2z',
            'chat' => 'M4 16a9 9 0 1 1 4 4l-5 1z M8 10h8 M8 14h5',
        };
        return '<svg aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"'
            . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="' . $path . '"/></svg>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
