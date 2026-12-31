<?php

declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Commerce\Scheduled\Payments\RemoteGateway;
use App\Core\Commerce\Scheduled\Simulation\Workspace;
use DomainException;
use PDO;
use Throwable;

/** Real Connect sandbox transactions on an isolated inventory. No live or simulated gateway fallback. */
final class StripeTest
{
    private const RETAIN = [
        'RAIZ', 'DEV_MODE', 'LIQUIDSTACK_DEV_PROJECT_ID', 'LIQUIDSTACK_DEV_VITE_ORIGIN',
        'SCHEDULED_WS_URL', 'SCHEDULED_WS_SECRET', 'SCHEDULED_WS_PUBLISH',
        'SCHEDULED_PLATFORM_URL', 'SCHEDULED_PLATFORM_TENANT', 'SCHEDULED_PLATFORM_MODE',
        'SCHEDULED_PLATFORM_KEY', 'SCHEDULED_STRIPE_ACCOUNT_ID', 'SCHEDULED_STRIPE_TEST_DIR',
    ];

    public static function enabled(#[\SensitiveParameter] array $env): bool
    {
        return is_string($env['SCHEDULED_STRIPE_TEST_DIR'] ?? null)
            && trim($env['SCHEDULED_STRIPE_TEST_DIR']) !== ''
            && ($env['SCHEDULED_ADMIN_ENABLED'] ?? '') === '1'
            && in_array($env['SCHEDULED_ENABLED'] ?? '', ['', '0', 'false', 'off'], true)
            && in_array($env['SCHEDULED_SALES_ENABLED'] ?? '', ['', '0', 'false', 'off'], true)
            && ($env['SCHEDULED_PLATFORM_MODE'] ?? '') === 'test'
            && RemoteGateway::configured($env);
    }

    public static function environment(#[\SensitiveParameter] array $env): array
    {
        $key = $env['LIQUIDSTACK_WEBADMIN_SECURITY_KEY'] ?? null;
        if (!self::enabled($env) || !is_string($key) || strlen($key) < 32) {
            throw new DomainException('stripe_test_disabled');
        }
        $secret = hash_hmac('sha256', 'scheduled-stripe-test-accounts-v1', $key, true);
        return [
            'LIQUIDSTACK_ACCOUNTS_SECURITY_KEY' => rtrim(strtr(base64_encode($secret), '+/', '-_'), '='),
            'SCHEDULED_STRIPE_TEST' => '1',
            'SCHEDULED_SALES_ENABLED' => '1',
            'SCHEDULED_MAIL_ENABLED' => '0',
            'SCHEDULED_PUSH_ENABLED' => '0',
        ] + array_intersect_key($env, array_flip(self::RETAIN));
    }

    private static function directory(#[\SensitiveParameter] array $env): string
    {
        $directory = $env['SCHEDULED_STRIPE_TEST_DIR'] ?? null;
        if (!is_string($directory) || trim($directory) === ''
            || ($env['SCHEDULED_STRIPE_TEST'] ?? '') !== '1' || isset($env['SCHEDULED_SIMULATION'])
            || ($env['SCHEDULED_PLATFORM_MODE'] ?? '') !== 'test' || !RemoteGateway::configured($env)) {
            throw new DomainException('stripe_test_disabled');
        }
        return $directory;
    }

    public static function install(string $root, #[\SensitiveParameter] array $env): void
    {
        Workspace::install($root, $env, self::directory($env), stripeTest: true);
    }

    public static function open(string $root, #[\SensitiveParameter] array $env): PDO
    {
        return Workspace::open($root, $env, self::directory($env), stripeTest: true);
    }

    /** A signed, current readiness check. Never call this from public state rendering. */
    public static function ready(Kernel $kernel): bool
    {
        try {
            if (!$kernel->stripeTest() || !$kernel->remote() || !$kernel->acceptsPayments()) {
                return false;
            }
            $gateway = $kernel->stripe();
            if (!$gateway instanceof RemoteGateway || $gateway->mode() !== 'test') {
                return false;
            }
            $status = $gateway->status();
            return ($status['account_id'] ?? null) === $kernel->accountId()
                && ($status['ready'] ?? false) === true;
        } catch (Throwable) {
            return false;
        }
    }
}
