<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Simulation;

use DomainException;
use PDO;
use App\Core\Commerce\Scheduled\Inventory;
use App\Core\Commerce\Scheduled\Payments\PaymentGateway;
use App\Core\Commerce\Scheduled\Store;

/** Private SQLite exercise. No credentials, payment instrument, SDK or network transport. */
final class SimulatorGateway implements PaymentGateway
{
    public const ACCOUNT = 'sim_merchant';

    private readonly Store $store;

    public function __construct(PDO $db)
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new DomainException('inventory_mode');
        }
        $this->store = new Store($db);
        if (!$this->store->scalar("SELECT 1 FROM sqlite_master WHERE type='table' AND name='sc_settings'")) {
            throw new DomainException('inventory_mode');
        }
        $this->assertTest();
    }

    /** Called only by the simulator workspace installer. */
    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS sc_sim_intents (
                intent_id TEXT PRIMARY KEY NOT NULL,
                hold_id TEXT UNIQUE NOT NULL,
                amount INTEGER NOT NULL CHECK(amount BETWEEN 50 AND 99999999),
                currency TEXT NOT NULL CHECK(currency='eur'),
                expires_at INTEGER NOT NULL,
                status TEXT NOT NULL CHECK(status IN ('requires_payment_method','requires_capture','succeeded','canceled')),
                declined INTEGER NOT NULL DEFAULT 0,
                refund_id TEXT UNIQUE CHECK(refund_id IS NULL OR status='succeeded')
            )",
        ];
    }

    private function assertTest(): void
    {
        if ($this->store->scalar("SELECT value FROM sc_settings WHERE name='inventory_mode'") !== 'test') {
            throw new DomainException('inventory_mode');
        }
    }

    public function mode(): string { return 'test'; }

    public function status(): array
    {
        $this->assertTest();
        return ['simulation'=>true, 'account_id'=>self::ACCOUNT, 'ready'=>true,
            'charges_enabled'=>true, 'payouts_enabled'=>true, 'details_submitted'=>true,
            'card_payments'=>true, 'webhook_configured'=>false, 'due'=>[], 'disabled_reason'=>null];
    }

    public function createAccount(string $tenant): string { throw new DomainException('disabled'); }
    public function managementSession(): array { throw new DomainException('disabled'); }
    public function onboarding(string $returnUrl, string $refreshUrl): string { throw new DomainException('disabled'); }
    public function webhook(#[\SensitiveParameter] string $raw, #[\SensitiveParameter] string $signature): array
    {
        throw new DomainException('disabled');
    }

    public function intent(string $holdId, int $amount, string $currency, int $expiresAt): array
    {
        $this->assertTest();
        $now = $this->store->now();
        if ($expiresAt <= $now || $expiresAt > $now + Inventory::TTL) {
            throw new DomainException('expired');
        }
        if (!preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $holdId)
            || $amount < 50 || $amount > 99999999 || $currency !== 'eur') {
            throw new DomainException('payment');
        }
        // Two tabs may start the same checkout simultaneously. Keep the first quote.
        $this->store->run("INSERT INTO sc_sim_intents(intent_id,hold_id,amount,currency,expires_at,status)
            VALUES (?,?,?,?,?,'requires_payment_method') ON CONFLICT(hold_id) DO NOTHING",
            ['sim_pi_'.bin2hex(random_bytes(16)), $holdId, $amount, $currency, $expiresAt]);
        $row = $this->store->one('SELECT * FROM sc_sim_intents WHERE hold_id=?', [$holdId]);
        if (!$row || (int)$row['amount'] !== $amount || $row['currency'] !== $currency
            || (int)$row['expires_at'] !== $expiresAt || $row['status'] === 'canceled') {
            throw new DomainException('payment');
        }
        return ['simulation'=>true, 'account_id'=>self::ACCOUNT, 'intent_id'=>$row['intent_id']];
    }

    /** The caller validates the session, user and hold. It never accepts a client-supplied intent ID. */
    public function simulate(string $intent, string $scenario): void
    {
        if (!in_array($scenario, ['authorize','decline'], true)) {
            throw new DomainException('scenario');
        }
        $state = $this->retrieve($intent);
        if ($state['status'] === 'canceled') throw new DomainException('expired');
        if ($state['status'] !== 'requires_payment_method') return;
        $now = $this->store->now();
        if ($state['expires_at'] <= $now) throw new DomainException('expired');
        // A decline is retryable. Neither button can undo a prior authorization.
        $this->store->run("UPDATE sc_sim_intents SET status=?,declined=?
            WHERE intent_id=? AND status='requires_payment_method' AND expires_at>?",
            [$scenario==='authorize'?'requires_capture':'requires_payment_method',
                (int)($scenario==='decline'), $intent, $now]);
    }

    public function retrieve(string $intentId): array
    {
        $this->assertTest();
        $row = $this->store->one('SELECT * FROM sc_sim_intents WHERE intent_id=?', [$intentId]);
        if (!$row) throw new DomainException('payment');
        return ['intent_id'=>$intentId, 'hold_id'=>$row['hold_id'], 'account_id'=>self::ACCOUNT,
            'status'=>$row['status'], 'amount'=>(int)$row['amount'], 'currency'=>$row['currency'],
            'expires_at'=>(int)$row['expires_at'], 'declined'=>(bool)$row['declined']];
    }

    private function checked(string $intentId, ?array $hold): array
    {
        $state = $this->retrieve($intentId);
        if ($hold !== null && (($hold['intent_id']??null) !== $intentId
            || ($hold['id']??null) !== $state['hold_id'] || ($hold['account_ref']??null) !== self::ACCOUNT
            || (int)($hold['expires_at']??0) !== $state['expires_at']
            || (int)($hold['amount']??0) !== $state['amount'] || ($hold['currency']??null) !== $state['currency'])) {
            throw new DomainException('payment');
        }
        return $state;
    }

    public function capture(string $intentId, ?array $hold = null): array
    {
        $this->checked($intentId, $hold);
        $this->store->run("UPDATE sc_sim_intents SET status=CASE
            WHEN expires_at<=? THEN 'canceled'
            WHEN status='requires_capture' THEN 'succeeded' ELSE status END
            WHERE intent_id=? AND status IN ('requires_payment_method','requires_capture')",
            [$this->store->now(), $intentId]);
        return $this->retrieve($intentId);
    }

    public function cancel(string $intentId, ?array $hold = null): array
    {
        $this->checked($intentId, $hold);
        $this->store->run("UPDATE sc_sim_intents SET status='canceled'
            WHERE intent_id=? AND status IN ('requires_payment_method','requires_capture')", [$intentId]);
        return $this->retrieve($intentId);
    }

    public function refund(string $intentId, ?array $hold = null): array
    {
        $state = $this->checked($intentId, $hold);
        if ($state['status'] !== 'succeeded') throw new DomainException('refund');
        if (empty($hold['refund_id'])) {
            $this->store->run("UPDATE sc_sim_intents SET refund_id=?
                WHERE intent_id=? AND status='succeeded' AND refund_id IS NULL",
                ['sim_re_'.bin2hex(random_bytes(16)), $intentId]);
        }
        $refundId = $this->store->scalar('SELECT refund_id FROM sc_sim_intents WHERE intent_id=?', [$intentId]);
        if (!$refundId || (!empty($hold['refund_id']) && $refundId !== $hold['refund_id'])) {
            throw new DomainException('refund');
        }
        return ['refund_id'=>$refundId]+$state;
    }

    public function refundStatus(string $refundId, array $hold): array
    {
        $state = $this->checked($hold['intent_id']??'', $hold);
        if ($state['status'] !== 'succeeded' || !$this->store->scalar(
            'SELECT 1 FROM sc_sim_intents WHERE intent_id=? AND refund_id=?', [$state['intent_id'],$refundId])) {
            throw new DomainException('refund');
        }
        return ['refund_id'=>$refundId]+$state;
    }
}
