<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Commerce\Scheduled\Payments\PlatformProtocol;
use DomainException;
use PDO;

/** Additional, undiscoverable catalog for exercising the actual payment pipeline.
 * Uses isolated browser identities and test money. Never reads the customer ledger. */
final class StripeTestPortal
{
    private const SWITCH_NAME = 'stripe_test_public_open';
    private const PUBLIC_ACTIONS = [
        'shell', 'state', 'ticket', 'practice-login', 'logout', 'hold', 'release',
        'intent', 'check', 'move', 'chat.count', 'chat.thread', 'chat.read', 'chat.send',
    ];

    public static function matches(array $config, string $path): bool
    {
        $routes = $config['stripe_test'] ?? [];
        return isset($routes['admin']) && ($routes['admin'] === $path || in_array($path, $routes['paths'] ?? [], true));
    }

    /** Reject colliding paths before enabling any new controller, including callbacks. */
    public static function available(array $config, #[\SensitiveParameter] array $env): bool
    {
        $routes = $config['stripe_test'] ?? null;
        if (!$routes || !StripeTest::enabled($env) || ($config['admin_access'] ?? 'system_superadmin') !== 'system_superadmin') {
            return false;
        }
        if (!isset($routes['admin'], $routes['paths']['es']) || !is_array($routes['paths'])) return false;
        $practice = $config['simulation'] ?? [];
        $reserved = [
            $config['admin'], ...array_values($config['paths']), PlatformProtocol::EVENT_PATH,
            $practice['admin'] ?? '', ...array_values($practice['paths'] ?? []),
            ...array_values($practice['public_paths'] ?? []),
        ];
        $trial = [$routes['admin'], ...array_values($routes['paths'])];
        if (array_intersect($reserved, $trial) || count($trial) !== count(array_unique($trial))) return false;
        try {
            Endpoint::validatePortal(self::routes($config));
        } catch (\Throwable) {
            return false;
        }
        return true;
    }

    public static function routes(array $config): array
    {
        return [
            'paths' => $config['stripe_test']['paths'],
            'admin' => $config['stripe_test']['admin'],
            'admin_home' => $config['simulation']['admin'] ?? $config['admin_home'],
        ] + $config;
    }

    public static function allows(string $action): bool
    {
        return in_array($action, self::PUBLIC_ACTIONS, true);
    }

    public static function isOpen(PDO $db, array $config): bool
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') return false;
        $q = $db->prepare('SELECT value FROM sc_settings WHERE name=?');
        $q->execute([self::SWITCH_NAME]);
        $value = $q->fetchColumn();
        return $value === false ? ($config['stripe_test']['public_open_by_default'] ?? false) === true : $value === '1';
    }

    private static function binding(Kernel $kernel): string
    {
        return hash('sha256', $kernel->accountSetting().':'.$kernel->accountId());
    }

    public static function payments(Kernel $kernel): bool
    {
        return $kernel->stripeTest() && $kernel->acceptsPayments() && self::isOpen($kernel->db, $kernel->config)
            && $kernel->s->scalar("SELECT value FROM sc_settings WHERE name='stripe_test_payments'") === self::binding($kernel);
    }

    /** Closing must work even when the payment provider is unavailable.
     * Reconciliation and signed callbacks stay enabled while the catalog is closed. */
    public static function change(Kernel $kernel, int $actor, bool $open, bool $payments = false): void
    {
        if (!$kernel->stripeTest()) throw new DomainException('disabled');
        if ($open && !$kernel->hub->healthy()) throw new DomainException('offline');
        if ($payments && (!$open || !self::isOpen($kernel->db, $kernel->config) || !StripeTest::ready($kernel))) {
            throw new DomainException('disabled');
        }
        $payment = $payments ? self::binding($kernel) : '';
        $kernel->s->transaction(static function (int $now) use ($kernel, $actor, $open, $payment): void {
            $s = $kernel->s;
            if ($payment !== '' && !self::isOpen($kernel->db, $kernel->config)) throw new DomainException('disabled');
            $s->run('INSERT INTO sc_settings(name,value) VALUES (?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value',
                [self::SWITCH_NAME, $open ? '1' : '0']);
            $s->run('INSERT INTO sc_settings(name,value) VALUES (?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value',
                ['stripe_test_payments', $payment]);
            $s->audit($actor, !$open ? 'stripe.test.close' : ($payment === '' ? 'stripe.test.open' : 'stripe.test.pay'), 'public', $now);
            $group = $s->scalar('SELECT id FROM sc_groups ORDER BY id LIMIT 1');
            if ($group) $s->mark((int)$group);
        });
    }
}
