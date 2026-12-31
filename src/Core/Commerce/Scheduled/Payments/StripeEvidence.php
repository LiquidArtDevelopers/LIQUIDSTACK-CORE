<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Payments;

use InvalidArgumentException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/** Limits the boundary between provider data and booking transitions. */
final class StripeEvidence
{
    public function __construct(private readonly string $account, private readonly bool $live)
    {
    }

    public static function validHold(string $hold): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $hold) === 1;
    }

    public static function validIntent(string $id): bool
    {
        return preg_match('/^pi_[A-Za-z0-9]{1,128}$/D', $id) === 1;
    }

    public function intent(#[\SensitiveParameter] array $object, ?string $expectedId = null): array
    {
        $meta = $object['metadata'] ?? [];
        $id = $object['id'] ?? null;
        $amount = $object['amount'] ?? null;
        $status = $object['status'] ?? null;
        $hold = $meta['ls_scheduled_hold'] ?? null;
        $expiry = $meta['ls_scheduled_until'] ?? null;
        if (($object['object'] ?? null) !== 'payment_intent' || ($object['livemode'] ?? null) !== $this->live
            || ($meta['ls_scheduled_account'] ?? null) !== $this->account
            || ($object['capture_method'] ?? null) !== 'manual'
            || ($object['payment_method_types'] ?? null) !== ['card']
            || !is_string($id) || !self::validIntent($id) || ($expectedId !== null && $id !== $expectedId)
            || !is_string($hold) || !self::validHold($hold)
            || !is_string($expiry) || !preg_match('/^[1-9][0-9]{9}$/D', $expiry)
            || !is_int($amount) || $amount < 1 || $amount > 99999999
            || !preg_match('/^[a-z]{3}$/D', $object['currency'] ?? '')
            || !in_array($status, ['requires_payment_method', 'requires_confirmation', 'requires_action',
                'requires_capture', 'processing', 'canceled', 'succeeded'], true)
            || ($status === 'succeeded' && ($object['amount_received'] ?? null) !== $amount)
            || ($status === 'requires_capture' && ($object['amount_capturable'] ?? null) !== $amount)) {
            throw new UnexpectedValueException('stripe_intent_invalid');
        }
        return [
            'intent_id' => $id,
            'hold_id' => $hold,
            'amount' => $amount,
            'currency' => $object['currency'],
            'status' => $status,
            'account_id' => $this->account,
            'expires_at' => (int) $expiry,
        ];
    }

    public function refund(#[\SensitiveParameter] array $data, array $state): array
    {
        $id = $data['id'] ?? null;
        $status = $data['status'] ?? null;
        if (($data['object'] ?? null) !== 'refund' || !is_string($id) || !preg_match('/^re_[A-Za-z0-9]+$/D', $id)
            || ($data['payment_intent'] ?? null) !== $state['intent_id']
            || !is_int($data['amount'] ?? null) || $data['amount'] <= 0 || $data['amount'] > $state['amount']
            || ($data['currency'] ?? null) !== $state['currency']
            || (isset($data['metadata']['ls_scheduled_hold']) && $data['metadata']['ls_scheduled_hold'] !== $state['hold_id'])
            || !in_array($status, ['pending', 'succeeded', 'failed', 'canceled', 'requires_action'], true)) {
            throw new UnexpectedValueException('stripe_refund_requires_review');
        }
        return [
            'refund_id' => $id,
            'intent_id' => $state['intent_id'],
            // A partial external refund is a manual review, never a released seat.
            'status' => $data['amount'] === $state['amount'] ? $status : 'requires_action',
            'amount' => $data['amount'],
            'currency' => $state['currency'],
        ];
    }

    /** Snapshot notifications for connected accounts, never v2 platform thin events. */
    public function event(
        #[\SensitiveParameter] string $body,
        #[\SensitiveParameter] string $signature,
        #[\SensitiveParameter] string $secret,
        callable $retrieve,
    ): array {
        if (strlen($body) > 1048576 || $signature === '' || strlen($signature) > 4096) {
            throw new InvalidArgumentException('stripe_bad_request');
        }
        try {
            $event = Webhook::constructEvent($body, $signature, $secret)->toArray();
        } catch (SignatureVerificationException|UnexpectedValueException|\TypeError) {
            throw new InvalidArgumentException('stripe_unverified_event');
        }
        if (($event['object'] ?? null) !== 'event' || !is_int($event['created'] ?? null)
            || !preg_match('/^evt_[A-Za-z0-9]+$/D', $event['id'] ?? '')) {
            throw new InvalidArgumentException('stripe_bad_event');
        }
        $ignored = ['event_id' => $event['id'], 'type' => 'ignored'];
        $name = $event['type'] ?? '';
        if (($event['account'] ?? null) !== $this->account || ($event['livemode'] ?? null) !== $this->live
            || !in_array($name, [
                'payment_intent.amount_capturable_updated', 'payment_intent.succeeded', 'payment_intent.canceled',
                'refund.created', 'refund.updated', 'refund.failed',
            ], true)) {
            return $ignored;
        }
        $object = $event['data']['object'] ?? [];
        $refundId = null;
        if (str_starts_with($name, 'refund.')) {
            $id = $object['payment_intent'] ?? null;
            if (!is_string($id) || !self::validIntent($id)) {
                return $ignored;
            }
            try {
                // Refunds initiated in the Stripe dashboard lack the hold metadata.
                $state = $retrieve($id);
            } catch (UnexpectedValueException $error) {
                if ($error->getMessage() === 'stripe_intent_invalid') {
                    return $ignored; // e.g. a different product on this merchant
                }
                throw $error;
            }
            if ($state['status'] !== 'succeeded') {
                return $ignored;
            }
            $refund = $this->refund($object, $state);
            $refundId = $refund['refund_id'];
            $type = match ($refund['status']) {
                'succeeded' => 'refunded',
                'pending' => 'refund_pending',
                'failed', 'canceled', 'requires_action' => 'refund_failed',
            };
        } else {
            if (!isset($object['metadata']['ls_scheduled_hold'])) {
                return $ignored;
            }
            $state = $this->intent($object);
            $type = match ([$name, $state['status']]) {
                ['payment_intent.amount_capturable_updated', 'requires_capture'] => 'authorized',
                ['payment_intent.succeeded', 'succeeded'] => 'paid',
                ['payment_intent.canceled', 'canceled'] => 'canceled',
                default => 'ignored',
            };
        }
        return [
            'event_id' => $event['id'],
            'type' => $type,
            'paid_at' => $type === 'paid' ? $event['created'] : null,
            'refund_id' => $refundId,
        ] + $state;
    }
}
