<?php

declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Environment\ProjectEnvironmentLoader;
use Throwable;

/** Console adapter. Only the application's CLI entry point may invoke it. */
final class Console
{
    public const STRIPE_TEST_COMMANDS = [
        'stripe-test-install', 'stripe-test-check', 'stripe-test-reconcile', 'stripe-test-restore',
    ];

    private static function stripeTest(string $root, #[\SensitiveParameter] array $env, string $command): int
    {
        if (!StripeTest::enabled($env)) {
            throw new CliFailure('stripe_test_disabled');
        }
        $env = StripeTest::environment($env);
        $install = $command === 'stripe-test-install';
        if ($install) {
            StripeTest::install($root, $env);
        }
        $kernel = new Kernel(StripeTest::open($root, $env), $root, $env);
        $result = [
            'stripe_test' => true,
            'mode' => $kernel->inventoryMode(),
            'groups' => (int)$kernel->s->scalar('SELECT COUNT(*) FROM sc_groups'),
            'linked' => $kernel->accountId() !== '',
            'delivery' => false,
        ];
        $ok = true;
        if ($install) {
            // Provisioning is local. Connecting an account and checking its readiness are separate operations.
            $result['installed'] = true;
        } elseif ($command === 'stripe-test-check') {
            $result['realtime'] = $kernel->hub->healthy();
            $result['ready'] = StripeTest::ready($kernel);
            $ok = $result['realtime'] && $result['ready'];
        } elseif ($command === 'stripe-test-restore') {
            $ok = $result['restored'] = $kernel->hub->enabled() && $kernel->restore();
        } elseif ($command === 'stripe-test-reconcile') {
            // Recovery must keep running even when Stripe does not allow new charges.
            try {
                if ($kernel->acceptsPayments()) {
                    (new Transfers($kernel->s, $kernel->plan))->expire();
                    $kernel->billing()->reconcile();
                } elseif ($kernel->accountId() === '' && !$kernel->s->scalar('SELECT 1 FROM sc_holds WHERE intent_id IS NOT NULL LIMIT 1')) {
                    $kernel->seats->sweep();
                } else {
                    throw new CliFailure('inventory_or_gateway_unavailable');
                }
                $result['reconciled'] = true;
            } finally {
                $result['delivered'] = $kernel->outbox->flush($kernel->hub, $kernel->s->deadlines(...));
            }
        }
        echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
        return $ok ? 0 : 1;
    }

    /** @param list<string> $argv */
    public static function run(string $root, array $argv): int
    {
        if (PHP_SAPI !== 'cli') {
            return 64;
        }
        ini_set('display_errors', '0');
        set_error_handler(static function (int $number): bool {
            if (error_reporting() & $number) {
                throw new CliFailure('runtime_warning');
            }
            return true;
        });
        try {
            $args = array_slice($argv, 1);
            if (!$args || $args === ['help'] || $args === ['--help']) {
                return ScheduledCli::help();
            }
            $environment = (new ProjectEnvironmentLoader())->load($root);
            if (!$environment->isUsable()) {
                throw new CliFailure('environment_invalid');
            }
            $env = $environment->values();
            if (str_starts_with($args[0], 'stripe-test-')) {
                if (count($args) !== 1 || !in_array($args[0], self::STRIPE_TEST_COMMANDS, true)) {
                    throw new CliFailure('invalid_arguments');
                }
                return self::stripeTest($root, $env, $args[0]);
            }
            if (count($args)===1 && in_array($args[0],['simulation-install','simulation-upgrade','simulation-check','simulation-reconcile'],true)) {
                $dir=$env['SCHEDULED_SIMULATION_DIR']??'';
                if ($dir==='' || ($env['SCHEDULED_ADMIN_ENABLED']??'')!=='1') throw new CliFailure('simulation_disabled');
                $env=Simulation\Practice::environment($env);
                if ($args[0]==='simulation-install') Simulation\Workspace::install($root,$env,$dir);
                if ($args[0]==='simulation-upgrade') Simulation\Workspace::upgrade($root,$env,$dir);
                $sandbox=new Kernel(Simulation\Workspace::open($root,$env,$dir),$root,$env);
                if (!$sandbox->simulation() || !$sandbox->acceptsPayments()) throw new CliFailure('simulation_invalid');
                if ($args[0]==='simulation-reconcile') $sandbox->billing()->reconcile();
                $online=$sandbox->hub->healthy();
                echo json_encode(['simulation'=>true,'mode'=>$sandbox->inventoryMode(),'groups'=>count($sandbox->plan->listing(true)),
                    'realtime'=>$online,'delivery'=>false,'stripe'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
                return $online?0:1;
            }
            $cli = new ScheduledCli(new Kernel(Kernel::connect($root, $env), $root, $env), $env);
            return $cli->run($args);
        } catch (Throwable $e) {
            $code = $e instanceof CliFailure ? $e->getMessage() : 'scheduled_failed';
            fwrite(STDERR, json_encode(['error' => $code]) . PHP_EOL);
            return 1;
        } finally {
            restore_error_handler();
        }
    }
}
