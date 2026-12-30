<?php

declare(strict_types=1);

namespace App\Core\Commerce\Http;

use App\Core\Commerce\CommerceCapabilities;
use App\Core\Commerce\CommerceConflictException;
use App\Core\Commerce\CommerceException;
use App\Core\Commerce\CommerceInput;
use App\Core\Commerce\CommerceValidationException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Http\WebAdminHttpRequestPolicy;
use App\Core\WebAdmin\Http\WebAdminUi;

/** One reply to the stored contact. The browser never supplies a recipient. */
final class CommerceAdminInquiryReplyAction
{
    /** @param array<string,string> $headers */
    public function __construct(
        private readonly Request $request,
        private readonly array $headers
    ) {
    }

    public static function accepts(Request $request): bool
    {
        if (!(new WebAdminHttpRequestPolicy())->acceptsFormPost($request, [
            'csrf', 'inquiry', 'operation', 'subject', 'message',
        ])) {
            return false;
        }
        $inquiry = (string) $request->form('inquiry');
        $operation = (string) $request->form('operation');
        try {
            return preg_match('/\A[A-Za-z0-9_-]{43}\z/', (string) $request->form('csrf')) === 1
                && CommerceInput::uuid($inquiry) === $inquiry
                && CommerceInput::uuid($operation) === $operation
                && $operation[14] === '4';
        } catch (CommerceValidationException) {
            return false;
        }
    }

    /** @param array{session:string,csrf:string} $context */
    public function queue(
        CommerceAdminHttpRuntimeInterface $runtime,
        string $basePath,
        #[\SensitiveParameter] array $context
    ): Response {
        $csrf = (string) $this->request->form('csrf');
        if (!hash_equals($context['csrf'], $csrf)
            || !$runtime->authorization()->hasCapability($context['session'], CommerceCapabilities::INQUIRIES_MANAGE)
        ) {
            return $this->error(403);
        }
        if (!$runtime instanceof CommerceAdminInquiryReplyRuntimeInterface || !$runtime->inquiryRepliesReady()) {
            return $this->error(503);
        }

        $inquiry = (string) $this->request->form('inquiry');
        try {
            // The service validates both texts and rechecks session, CSRF and grants in the write transaction.
            $queued = $runtime->queueInquiryReply(
                $inquiry,
                (string) $this->request->form('subject'),
                (string) $this->request->form('message'),
                (string) $this->request->form('operation'),
                $context['session'],
                $csrf
            );
        } catch (CommerceValidationException) {
            return $this->error(422);
        } catch (CommerceConflictException $conflict) {
            if ($conflict->kind() === CommerceConflictException::REPLY_FAILED) {
                return $this->error(409, true);
            }
            return $this->error($conflict->kind() === CommerceConflictException::NOT_FOUND ? 404 : 409);
        } catch (CommerceException) {
            return $this->error(503);
        }
        if (!$queued) {
            return $this->error(403);
        }
        if ($this->wantsJson()) {
            return new Response(202, '{"queued":true}', $this->headers + [
                'Content-Type' => 'application/json; charset=utf-8',
            ]);
        }
        return new Response(303, '', $this->headers + [
            'Location' => $basePath . '/inquiries/detail?inquiry=' . rawurlencode($inquiry) . '#reply-queued',
        ]);
    }

    public function error(int $status, bool $deliveryFailed = false): Response
    {
        [$code, $message] = match ($status) {
            400 => ['invalid', WebAdminUi::text(
                'Vuelve a abrir la solicitud para responder. El formulario no es válido.',
                'Ireki berriro eskaera erantzuteko. Inprimakia ez da baliozkoa.'
            )],
            403 => ['forbidden', WebAdminUi::text(
                'Revisa tu sesión y los permisos para responder a esta solicitud.',
                'Egiaztatu saioa eta eskaera honi erantzuteko baimenak.'
            )],
            404 => ['missing', WebAdminUi::text(
                'La solicitud ya no existe. Vuelve a la lista de solicitudes.',
                'Eskaera ez dago jada. Itzuli eskaeren zerrendara.'
            )],
            409 => $deliveryFailed
                ? ['reply_failed', WebAdminUi::text(
                    'El envío de la respuesta falló. Vuelve a abrir la solicitud para redactar otra respuesta.',
                    'Ezin izan da erantzuna bidali. Ireki berriro eskaera beste erantzun bat idazteko.'
                )]
                : ['conflict', WebAdminUi::text(
                    'Ya se usó este formulario para otra respuesta. Vuelve a abrir la solicitud.',
                    'Inprimaki hau beste erantzun baterako erabili da. Ireki berriro eskaera.'
                )],
            422 => ['invalid', WebAdminUi::text(
                'Vuelve atrás y revisa el asunto y el mensaje. Escribe un asunto de hasta 180 caracteres'
                    . ' (255 bytes) en una sola línea y un mensaje de hasta 10.000 caracteres.',
                'Itzuli eta berrikusi gaia eta mezua. Idatzi gaia lerro bakarrean, gehienez 180 karaktererekin'
                    . ' (255 byte). Mezuak gehienez 10.000 karaktere izan ditzake.'
            )],
            503 => ['unavailable', WebAdminUi::text(
                'No se ha podido confirmar la respuesta. Vuelve atrás e inténtalo más tarde.',
                'Ezin izan da erantzuna baieztatu. Itzuli eta saiatu berriro geroago.'
            )],
        };
        $headers = $this->headers + ['X-Commerce-Error' => $code];
        if ($this->wantsJson()) {
            return new Response($status, json_encode(['queued' => false, 'error' => $code], JSON_THROW_ON_ERROR),
                $headers + ['Content-Type' => 'application/json; charset=utf-8']);
        }
        return new Response($status, $message, $headers + [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Language' => WebAdminUi::language(),
        ]);
    }

    private function wantsJson(): bool
    {
        return in_array('application/json', array_map('trim', explode(',', strtolower(
            (string) $this->request->header('accept', '')
        ))), true);
    }
}
