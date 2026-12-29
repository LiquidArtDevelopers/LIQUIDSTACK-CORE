<?php

declare(strict_types=1);

namespace App\Core\Commerce\Admin;

use App\Core\Commerce\CommerceCapabilities;
use App\Core\Commerce\CommerceConflictException;
use App\Core\Commerce\CommerceException;
use App\Core\Commerce\CommerceInput;
use App\Core\Commerce\CommerceInquiryReply;
use App\Core\Commerce\CommerceValidationException;
use App\Core\Commerce\Persistence\CommerceTableNames;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Security\EmailAddress;
use DateTimeImmutable;
use PDO;
use Throwable;

/** Authorize and enqueue on the same connection. No SMTP in an HTTP transaction. */
final class CommerceAdminInquiryReplyService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly CommerceTableNames $tables,
        private readonly WebAdminMutationActorGate $actorGate
    ) {
    }

    public function enqueue(
        string $inquiryPublicId,
        #[\SensitiveParameter] string $subject,
        #[\SensitiveParameter] string $message,
        string $operationId,
        #[\SensitiveParameter] string $sessionToken,
        #[\SensitiveParameter] string $csrfToken,
        DateTimeImmutable $now
    ): bool {
        $inquiryPublicId = CommerceInput::uuid($inquiryPublicId);
        $operationId = CommerceInput::uuid($operationId);
        if ($operationId[14] !== '4') {
            throw new CommerceValidationException('Invalid reply operation.');
        }
        $reply = new CommerceInquiryReply($subject, $message);
        $started = false;
        try {
            if ($this->pdo->inTransaction() || !$this->pdo->beginTransaction()) {
                throw new CommerceException('Reply transaction unavailable.');
            }
            $started = true;
            $actor = $this->actorGate->authorizeAll($sessionToken, $csrfToken, [
                WebAdminAuthorizationService::ACCESS_CAPABILITY,
                CommerceCapabilities::INQUIRIES_VIEW,
                CommerceCapabilities::INQUIRIES_MANAGE,
            ]);
            if ($actor === null) {
                $this->pdo->rollBack();
                return false;
            }
            $this->store($inquiryPublicId, $operationId, $actor->userPublicId(), $reply, $now);
            if (!$this->pdo->commit()) {
                throw new CommerceException('Reply transaction unavailable.');
            }
            return true;
        } catch (Throwable $exception) {
            if ($started && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception instanceof CommerceException) {
                throw $exception;
            }
            throw new CommerceException('Inquiry reply unavailable.');
        }
    }

    private function store(
        string $inquiryPublicId,
        string $operationId,
        string $actorId,
        #[\SensitiveParameter] CommerceInquiryReply $reply,
        DateTimeImmutable $now
    ): void {
        $lock = $this->tables->driver() === 'mysql' ? ' FOR UPDATE' : '';
        $inquiries = $this->tables->table('inquiries');
        $replies = $this->tables->table('inquiry_reply_outbox');
        $query = $this->pdo->prepare("SELECT id, email, locale FROM $inquiries WHERE public_id = ?$lock");
        $query->execute([$inquiryPublicId]);
        $inquiry = $query->fetch(PDO::FETCH_ASSOC);
        if (!$inquiry) {
            throw new CommerceConflictException(CommerceConflictException::NOT_FOUND);
        }
        $recipient = EmailAddress::fromString($inquiry['email'])->value();
        $payload = $reply->payload($inquiry['locale']);
        $query = $this->pdo->prepare(
            "SELECT inquiry_id, actor_public_id, recipient_email, payload_json, status FROM $replies WHERE operation_id = ?$lock"
        );
        $query->execute([$operationId]);
        $existing = $query->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int) $existing['inquiry_id'] !== (int) $inquiry['id']
                || $existing['actor_public_id'] !== $actorId
                || $existing['recipient_email'] !== $recipient
                || $existing['payload_json'] !== $payload
            ) {
                throw new CommerceConflictException(CommerceConflictException::IDEMPOTENCY_MISMATCH);
            }
            if ($existing['status'] === 'failed') {
                throw new CommerceConflictException(CommerceConflictException::REPLY_FAILED);
            }
            return;
        }
        $stamp = CommerceInput::formatUtc($now);
        $insert = $this->pdo->prepare(
            "INSERT INTO $replies (operation_id, inquiry_id, actor_public_id, recipient_email, "
            . 'payload_json, available_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$insert->execute([$operationId, $inquiry['id'], $actorId, $recipient, $payload, $stamp, $stamp, $stamp])) {
            throw new CommerceException('Inquiry reply unavailable.');
        }
    }
}
