<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Payments;

use InvalidArgumentException;
use Stripe\StripeClient;
use UnexpectedValueException;

/** Server-side Connect enrollment, with no identity documents or bank data in the application. */
final class StripeAccounts
{
    public function __construct(
        private readonly StripeClient $stripe,
        private readonly bool $live,
        private readonly string $linkApi = 'v2',
    ) {
        if (!in_array($this->linkApi, ['v1','v2'], true)) {
            throw new InvalidArgumentException('stripe_link_api_invalid');
        }
    }

    public function create(string $tenant, #[\SensitiveParameter] array $merchant): string
    {
        if (!preg_match('/^[a-zA-Z0-9._:-]{1,100}$/D', $tenant)
            || !preg_match('/^[A-Z]{2}$/D', $merchant['country'])
            || ($merchant['email'] !== '' && !filter_var($merchant['email'], FILTER_VALIDATE_EMAIL))) {
            throw new InvalidArgumentException('stripe_merchant_invalid');
        }

        // Reconcile an earlier ambiguous POST even outside the idempotency window.
        $reference = hash('sha256', 'scheduled:merchant:' . $tenant);
        $service = $this->stripe->v2->core->accounts;
        $matches = [];
        $pages = $service->all(['applied_configurations' => ['merchant'], 'limit' => 20]);
        foreach ($pages->autoPagingIterator() as $candidate) {
            if (($candidate->metadata->ls_scheduled_reference ?? null) === $reference) {
                $matches[] = $this->checkedId($candidate->toArray(), $reference);
            }
        }
        if (count($matches) > 1) {
            throw new UnexpectedValueException('stripe_duplicate_merchant');
        }
        if ($matches !== []) {
            return $matches[0];
        }

        $data = [
            'dashboard' => 'none',
            'identity' => ['country' => $merchant['country']],
            'metadata' => ['ls_scheduled_reference' => $reference],
            'configuration' => [
                'merchant' => ['capabilities' => ['card_payments' => ['requested' => true]]],
            ],
            'defaults' => [
                'responsibilities' => ['fees_collector' => 'stripe', 'losses_collector' => 'stripe'],
            ],
        ];
        if ($merchant['email'] !== '') {
            $data['contact_email'] = $merchant['email'];
        }
        if ($merchant['name'] !== '') {
            $data['display_name'] = $merchant['name'];
        }
        $account = $service->create($data, ['idempotency_key' => $reference]);
        return $this->checkedId($account->toArray(), $reference);
    }

    public function status(string $accountId, bool $hasSigningSecret): array
    {
        // The v1 projection supplies charges_enabled and payouts_enabled also for v2 merchants.
        $a = $this->stripe->accounts->retrieve($accountId, [])->toArray();
        if (($a['id'] ?? null) !== $accountId || ($a['object'] ?? null) !== 'account'
            || ($a['deleted'] ?? false) || (isset($a['livemode']) && $a['livemode'] !== $this->live)) {
            throw new UnexpectedValueException('stripe_account_mismatch');
        }
        $charges = ($a['charges_enabled'] ?? null) === true;
        $payouts = ($a['payouts_enabled'] ?? null) === true;
        $details = ($a['details_submitted'] ?? null) === true;
        $card = ($a['capabilities']['card_payments'] ?? null) === 'active';
        $requirements = $a['requirements'] ?? [];
        $blocked = $requirements['disabled_reason'] ?? null;
        return [
            'account_id' => $accountId,
            'charges_enabled' => $charges,
            'payouts_enabled' => $payouts,
            'details_submitted' => $details,
            'card_payments' => $card,
            'webhook_configured' => $hasSigningSecret,
            'ready' => $charges && $payouts && $details && $card && $hasSigningSecret && $blocked === null,
            'due' => array_values(array_unique(array_merge(
                $requirements['currently_due'] ?? [], $requirements['past_due'] ?? []
            ))),
            'disabled_reason' => $blocked,
        ];
    }

    public function link(string $id, string $returnUrl, string $refreshUrl): string
    {
        if ($this->origin($returnUrl) !== $this->origin($refreshUrl)) {
            throw new InvalidArgumentException('stripe_return_origin_invalid');
        }
        if ($this->linkApi === 'v1') {
            return $this->legacyOnboarding($id, $returnUrl, $refreshUrl);
        }
        // Stripe collects requirements, so ongoing updates use account-management.
        $purpose = 'account_onboarding';
        $link = $this->stripe->v2->core->accountLinks->create([
            'account' => $id,
            'use_case' => [
                'type' => $purpose,
                $purpose => [
                    'return_url' => $returnUrl,
                    'refresh_url' => $refreshUrl,
                    'collection_options' => ['fields' => 'eventually_due'],
                ],
            ],
        ])->toArray();
        $url = $link['url'] ?? '';
        if (($link['account'] ?? null) !== $id || ($link['livemode'] ?? null) !== $this->live
            || !preg_match('#^https://(?:connect|accounts|dashboard)\.stripe\.com/#D', $url)
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new UnexpectedValueException('stripe_link_mismatch');
        }
        return $url;
    }

    /** V1 responses omit both account and mode. The server fixes these before the request. */
    private function legacyOnboarding(string $id, string $returnUrl, string $refreshUrl): string
    {
        $link = $this->stripe->accountLinks->create([
            'account' => $id,
            'type' => 'account_onboarding',
            'return_url' => $returnUrl,
            'refresh_url' => $refreshUrl,
            'collection_options' => ['fields' => 'eventually_due'],
        ])->toArray();
        $now = time();
        $created = $link['created'] ?? null;
        $expires = $link['expires_at'] ?? null;
        $url = $link['url'] ?? null;
        if (($link['object'] ?? null) !== 'account_link' || count($link) !== 4
            || !is_int($created) || $created <= 0 || $created > $now
            || !is_int($expires) || $expires <= $now
            || !is_string($url)
            || !preg_match('#^https://connect\.stripe\.com/setup/(?:[A-Za-z0-9_~-][A-Za-z0-9._~-]*/)*[A-Za-z0-9_~-][A-Za-z0-9._~-]*$#D', $url)) {
            throw new UnexpectedValueException('stripe_link_mismatch');
        }
        return $url;
    }

    public function session(string $id): array
    {
        $session = $this->stripe->accountSessions->create([
            'account' => $id,
            'components' => [
                'account_onboarding' => [
                    'enabled' => true,
                    'features' => ['external_account_collection' => true],
                ],
                'account_management' => [
                    'enabled' => true,
                    'features' => ['external_account_collection' => true],
                ],
            ],
        ])->toArray();
        if (($session['account'] ?? null) !== $id || ($session['livemode'] ?? null) !== $this->live
            || empty($session['client_secret']) || ($session['expires_at'] ?? 0) <= time()) {
            throw new UnexpectedValueException('stripe_session_invalid');
        }
        return [
            'account_id' => $id,
            'client_secret' => $session['client_secret'],
            'expires_at' => $session['expires_at'],
        ];
    }

    private function checkedId(#[\SensitiveParameter] array $data, string $reference): string
    {
        $id = $data['id'] ?? '';
        if (!preg_match('/^acct_[a-zA-Z0-9]+$/D', $id) || ($data['livemode'] ?? null) !== $this->live
            || ($data['metadata']['ls_scheduled_reference'] ?? null) !== $reference || ($data['closed'] ?? false)) {
            throw new UnexpectedValueException('stripe_invalid_merchant');
        }
        return $id;
    }

    /** URLs are built by the server, never read from a submitted redirect. */
    private function origin(string $url): string
    {
        $parts = parse_url($url);
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        $local = !$this->live && $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true);
        if (!filter_var($url, FILTER_VALIDATE_URL) || ($scheme !== 'https' && !$local)
            || $host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('stripe_return_url_invalid');
        }
        return $scheme . '://' . $host . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }
}
