<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Simulation;

use DomainException;
use App\Core\Commerce\Scheduled\{Billing, Inventory, Kernel};

/** Public practice only. One checkout, individually refundable enrolments. */
final class Cart
{
    public function __construct(private readonly Kernel $kernel)
    {
        if (!$kernel->simulation()) throw new DomainException('inventory_mode');
    }

    /** Claim the complete anonymous selection on sign-in, preserving its original price quotes. */
    public function items(string $owner, ?int $user, bool $member): array
    {
        $items = $this->kernel->seats->cart($owner, $user);
        if (!$user || !in_array(null, array_column($items, 'user_id'), true)) return $items;
        return $this->kernel->seats->batch(static function (Inventory $seats) use ($owner, $user, $member): array {
            foreach ($seats->cart($owner, $user) as $h) {
                if ($h['user_id'] !== null || $h['status'] !== 'held') continue;
                try {
                    $seats->claim($h['id'], $owner, $user, $member);
                } catch (DomainException $e) {
                    if ($e->getMessage() !== 'duplicate') throw $e;
                    // The customer may have enrolled on another device before signing in.
                    $seats->release($h['id'], $owner, $user);
                }
            }
            return $seats->cart($owner, $user);
        });
    }

    /** Release the current selection on logout, including a previous declined checkout. */
    public function clear(string $owner, ?int $user): array
    {
        return $this->kernel->seats->batch(static function (Inventory $seats) use ($owner, $user): array {
            $unsettled = [];
            foreach ($seats->cart($owner, $user) as $h) {
                if ($h['status'] !== 'held') continue;
                $seats->release($h['id'], $owner, $user);
                if ($h['intent_id']) $unsettled[] = $seats->get($h['id']);
            }
            return $unsettled;
        });
    }

    /** No external gateway or notification may run inside the inventory transaction. */
    public function pay(string $owner, int $user, bool $member, array $ids, string $scenario): array
    {
        if (!$user || !$ids || count($ids) > Inventory::CART_LIMIT || !array_is_list($ids)
            || !in_array($scenario, ['authorize', 'decline'], true)) throw new DomainException('invalid');
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new DomainException('invalid');
        }
        if (count($ids) !== count(array_unique($ids))) throw new DomainException('invalid');
        sort($ids, SORT_STRING);

        // A replay of this exact order can return its receipt even if another cart has since been started.
        $receipt = 'cart_'.hash('sha256', json_encode([$owner, $user, $ids], JSON_THROW_ON_ERROR));
        $k = $this->kernel;
        [$result, $notify] = $k->seats->batch(static function (Inventory $seats, int $now) use ($owner, $user, $member, $ids, $scenario, $receipt, $k): array {
            if (!$k->simulation()) throw new DomainException('inventory_mode');
            $gateway = $k->stripe();
            if (!$gateway instanceof SimulatorGateway) throw new DomainException('inventory_mode');
            $replay = $scenario === 'authorize' && $k->s->scalar(
                "SELECT 1 FROM sc_events WHERE id=? AND event_type='cart_paid'", [$receipt]
            );
            if (!$replay) {
                // Refuse stale tabs, partial payment, expired selections and other visitors' holds.
                $current = array_column($seats->cart($owner, $user), 'id');
                sort($current, SORT_STRING);
                if ($current !== $ids) throw new DomainException('cart_changed');
            }

            // The simulator stores intents on this same SQLite connection. Each line uses the
            // existing billing transitions, so Admin can still refund one group independently.
            $billing = new Billing($k->s, $seats, $gateway, static function (int $id): void {});
            $status = $scenario === 'authorize' ? 'paid' : 'held';
            $amount = 0;
            foreach ($ids as $id) {
                if ($replay) {
                    $line = $seats->get($id);
                    if ($seats->bookingStatus($id) !== 'paid' || !hash_equals($line['owner_hash'], $owner)
                        || (int)$line['user_id'] !== $user) throw new DomainException('cart_changed');
                } else {
                    $billing->start($id, $owner, $user, $member);
                    $hold = $seats->get($id);
                    $gateway->simulate($hold['intent_id'], $scenario);
                    $line = $billing->check($hold);
                    if ($line['status'] !== $status) throw new DomainException('payment');
                }
                $amount += (int)$line['amount'];
            }
            $notify = !$replay && $status === 'paid';
            if ($notify) {
                $k->s->run("INSERT INTO sc_events(id,event_type,received_at) VALUES (?,'cart_paid',?)", [$receipt, $now]);
            }
            return [['status'=>$status, 'amount'=>$amount, 'currency'=>'eur', 'count'=>count($ids)], $notify];
        });
        if ($notify) ($k->notify)($user);
        return $result;
    }
}
