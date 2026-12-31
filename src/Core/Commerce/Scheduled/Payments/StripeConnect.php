<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Payments;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * One deployment/tenant per instance. All amounts are integer minor units.
 * The caller owns the hold, its clock, its payment ledger and its outbox.
 * Never call Stripe inside a transaction holding a capacity lock.
 */
final class StripeConnect implements PaymentGateway
{
    private function __construct(
        private readonly StripeClient $stripe,
        private readonly string $publishableKey,
        #[\SensitiveParameter] private readonly string $webhookSecret,
        private readonly string $accountId,
        private readonly bool $live,
        private readonly array $merchant,
        private readonly string $linkApi,
    ) {
    }

    public static function fromEnvironment(#[\SensitiveParameter] array $env): self
    {
        return self::fromPlatformProfile($env, 'v2');
    }

    /** Only PlatformServer supplies an explicit link version from its own private profile. */
    public static function fromPlatformProfile(#[\SensitiveParameter] array $env, string $linkApi): self
    {
        $get = static fn(string $name): string => trim((string) ($env['SCHEDULED_STRIPE_' . $name] ?? ''));
        $secret = $get('SECRET_KEY');
        $public = $get('PUBLISHABLE_KEY');
        $signing = $get('WEBHOOK_SECRET');
        $account = $get('ACCOUNT_ID');
        if (!in_array($linkApi, ['v1','v2'], true) || ($linkApi === 'v1' && $account === '')
            || !preg_match('/^(?:sk|rk)_(live|test)_[a-zA-Z0-9]+$/D', $secret, $m)
            || !preg_match('/^pk_' . $m[1] . '_[a-zA-Z0-9]+$/D', $public)
            || ($signing !== '' && !preg_match('/^whsec_[a-zA-Z0-9]+$/D', $signing))
            || ($account !== '' && !preg_match('/^acct_[a-zA-Z0-9]+$/D', $account))) {
            throw new InvalidArgumentException('stripe_configuration_invalid');
        }
        return new self(
            new StripeClient(['api_key' => $secret, 'max_network_retries' => 0]),
            $public, $signing, $account, $m[1] === 'live',
            [
                'country' => strtoupper($get('COUNTRY') ?: 'ES'),
                'email' => $get('MERCHANT_EMAIL'),
                'name' => $get('MERCHANT_NAME'),
            ],
            $linkApi,
        );
    }

    public function mode(): string {return $this->live?'live':'test';}

    public function __debugInfo(): array
    {
        return ['account_id' => $this->accountId, 'livemode' => $this->live];
    }

    /** Persist the returned ID before issuing the first single-use link. */
    public function createAccount(string $tenant): string
    {
        if ($this->accountId !== '') {
            throw new LogicException('stripe_account_already_linked');
        }
        return $this->accounts()->create($tenant, $this->merchant);
    }

    public function status(): array
    {
        return $this->accounts()->status($this->account(), $this->webhookSecret !== '');
    }

    public function onboarding(string $returnUrl, string $refreshUrl): string
    {
        return $this->accounts()->link($this->account(), $returnUrl, $refreshUrl);
    }

    /** Short-lived grant for authenticated financial administrators only. */
    public function managementSession(): array
    {
        return $this->accounts()->session($this->account()) + ['publishable_key' => $this->publishableKey];
    }

    /**
     * Never pass a browser-supplied price, expiry or reservation cookie.
     * $holdId is a public opaque reference, not the proof of ownership.
     */
    public function intent(string $holdId, int $amount, string $currency, int $expiresAt): array
    {
        $currency = strtolower($currency);
        if (!StripeEvidence::validHold($holdId) || !preg_match('/^[a-z]{3}$/D', $currency)
            || $amount < 1 || $amount > 99999999) {
            throw new InvalidArgumentException('stripe_invalid_order');
        }
        $this->assertWindow($expiresAt);
        if ($this->webhookSecret === '' || !$this->status()['ready']) {
            throw new LogicException('stripe_not_ready');
        }
        $this->assertWindow($expiresAt);
        $intent = $this->stripe->paymentIntents->create([
            'amount' => $amount,
            'currency' => $currency,
            'payment_method_types' => ['card'],
            'capture_method' => 'manual',
            'metadata' => [
                'ls_scheduled_hold' => $holdId,
                'ls_scheduled_until' => (string) $expiresAt,
                'ls_scheduled_account' => $this->account(),
            ],
        ], $this->scope('intent', $holdId))->toArray();

        $state = $this->evidence()->intent($intent);
        if ($state['amount'] !== $amount || $state['currency'] !== $currency
            || $state['hold_id'] !== $holdId || $state['expires_at'] !== $expiresAt
            || !is_string($intent['client_secret'] ?? null)
            || !str_starts_with($intent['client_secret'], $state['intent_id'] . '_secret_')) {
            throw new RuntimeException('stripe_checkout_mismatch');
        }
        if (time() >= $expiresAt) {
            // A slow provider must never turn a stale hold into a checkout.
            $this->cancel($state['intent_id']);
            throw new LogicException('stripe_hold_expired');
        }
        return [
            'intent_id' => $state['intent_id'],
            'client_secret' => $intent['client_secret'],
            'publishable_key' => $this->publishableKey,
            'account_id' => $this->account(),
        ];
    }

    /** Fetch evidence server-to-server, without exporting a client secret. */
    public function retrieve(string $intentId): array
    {
        if (!StripeEvidence::validIntent($intentId)) {
            throw new InvalidArgumentException('stripe_invalid_intent');
        }
        $intent = $this->stripe->paymentIntents->retrieve($intentId, [], $this->scope());
        return $this->evidence()->intent($intent->toArray(), $intentId);
    }

    /** Caller must first atomically secure this hold in its own inventory. */
    public function capture(string $intentId, ?array $hold = null): array
    {
        $state = $this->forHold($intentId, $hold);
        if (time() >= $state['expires_at']) {
            return $this->cancelAuthorized($state);
        }
        if ($state['status'] !== 'requires_capture') {
            return $state;
        }
        return $this->transition($state, 'capture');
    }

    public function cancel(string $intentId, ?array $hold = null): array
    {
        return $this->cancelAuthorized($this->forHold($intentId, $hold));
    }

    /** Re-check live provider evidence against the immutable offer before any POST. */
    private function forHold(string $intentId, ?array $hold): array
    {
        $state = $this->retrieve($intentId);
        if ($hold !== null && ($hold['id'] !== $state['hold_id'] || $hold['intent_id'] !== $intentId
            || $hold['account_ref'] !== $state['account_id'] || (int)$hold['expires_at'] !== $state['expires_at']
            || (int)$hold['amount'] !== $state['amount'] || $hold['currency'] !== $state['currency'])) {
            throw new \UnexpectedValueException('stripe_hold_mismatch');
        }
        return $state;
    }

    private function cancelAuthorized(array $state): array
    {
        if (in_array($state['status'], ['canceled', 'succeeded', 'processing'], true)) {
            return $state;
        }
        return $this->transition($state, 'cancel');
    }

    private function transition(array $before, string $operation): array
    {
        $id = $before['intent_id'];
        $options = $this->scope($operation, $id);
        try {
            $payment = $operation === 'capture'
                ? $this->stripe->paymentIntents->capture($id, ['amount_to_capture' => $before['amount']], $options)
                : $this->stripe->paymentIntents->cancel($id, ['cancellation_reason' => 'abandoned'], $options);
            $state = $this->evidence()->intent($payment->toArray(), $id);
        } catch (ApiErrorException $failure) {
            // The request may have raced a webhook or already reached Stripe.
            $state = $this->retrieve($id);
            if (!in_array($state['status'], ['canceled', 'succeeded', 'processing'], true)) {
                throw $failure;
            }
        }
        foreach (['amount', 'currency', 'hold_id', 'expires_at'] as $key) {
            if ($before[$key] !== $state[$key]) {
                throw new RuntimeException('stripe_transition_mismatch');
            }
        }
        return $state;
    }

    /** Read one refund in the connected account. This path can never issue another refund. */
    public function refundStatus(string $refundId, array $hold): array
    {
        if (!preg_match('/^re_[A-Za-z0-9]{1,128}$/D', $refundId)) {
            throw new InvalidArgumentException('stripe_invalid_refund');
        }
        $state = $this->forHold($hold['intent_id'], $hold);
        if ($state['status'] !== 'succeeded') {
            throw new LogicException('stripe_not_captured');
        }
        $data = $this->stripe->refunds->retrieve($refundId, [], $this->scope())->toArray();
        if (($data['id'] ?? null) !== $refundId
            || (array_key_exists('livemode', $data) && $data['livemode'] !== $this->live)) {
            throw new \UnexpectedValueException('stripe_refund_mismatch');
        }
        return $this->evidence()->refund($data, $state);
    }

    /** Full refund only. A pending refund is not proof of money returned. */
    public function refund(string $intentId, ?array $hold = null): array
    {
        $state = $this->forHold($intentId, $hold);
        if ($state['status'] !== 'succeeded') {
            throw new LogicException('stripe_not_captured');
        }
        $previous = $this->stripe->refunds->all(['payment_intent' => $intentId, 'limit' => 1], $this->scope());
        $last = $previous->data[0] ?? null;
        if ($last !== null) {
            // Covers retries even after Stripe's idempotency window.
            return $this->evidence()->refund($last->toArray(), $state);
        }
        if (!empty($hold['refund_id'])) {
            // A delayed list response is not permission to issue a second refund.
            throw new RuntimeException('stripe_refund_not_visible');
        }
        $refund = $this->stripe->refunds->create([
            'payment_intent' => $intentId,
            'amount' => $state['amount'],
            'metadata' => ['ls_scheduled_hold' => $state['hold_id']],
        ], $this->scope('refund', $intentId));
        return $this->evidence()->refund($refund->toArray(), $state);
    }

    /** Pass the raw request body and Stripe-Signature, before any JSON decoding. */
    public function webhook(#[\SensitiveParameter] string $raw, #[\SensitiveParameter] string $signature): array
    {
        if ($this->webhookSecret === '') {
            throw new LogicException('stripe_webhook_not_configured');
        }
        return $this->evidence()->event($raw, $signature, $this->webhookSecret, $this->retrieve(...));
    }

    private function assertWindow(int $expiresAt): void
    {
        $now = time();
        if ($expiresAt <= $now || $expiresAt > $now + 300) {
            throw new LogicException('stripe_hold_invalid');
        }
    }

    private function scope(?string $operation = null, ?string $reference = null): array
    {
        $options = ['stripe_account' => $this->account()];
        if ($operation !== null) {
            $options['idempotency_key'] = 'scheduled:' . $this->accountId . ':' . $operation . ':' . $reference;
        }
        return $options;
    }

    private function account(): string
    {
        return $this->accountId ?: throw new LogicException('stripe_account_missing');
    }

    private function evidence(): StripeEvidence
    {
        return new StripeEvidence($this->account(), $this->live);
    }

    private function accounts(): StripeAccounts
    {
        return new StripeAccounts($this->stripe, $this->live, $this->linkApi);
    }
}
