<?php

declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Communications;

use App\Core\Environment\ProjectRuntimeProfile;
use PDO;
use Throwable;

final class PushWorker
{
    /** A bounded cron step. stdout must be reserved for the bridge when $pipe is selected. */
    public static function run(PDO $db, bool $pipe = false, #[\SensitiveParameter] ?array $environment = null, ?string $root = null): int
    {
        if (PHP_SAPI !== 'cli' || ($pipe && function_exists('stream_isatty') && stream_isatty(STDOUT))) {
            return 64;
        }
        try {
            $env = $environment ?? ($_ENV + getenv());
            if ($root === null || $root === '') return 78;
            $profile = ProjectRuntimeProfile::fromEnvironment($env);
            if (($env['SCHEDULED_PUSH_ENABLED'] ?? '') !== '1' || $profile->isDevelopmentLoopbackHttp()
                || !in_array($env['DEV_MODE'] ?? null, ['0', 'false', 'off', false], true)) {
                return 78;
            }
            if (!$pipe && (!function_exists('proc_open') || !isset(
                $env['SCHEDULED_PUSH_NODE'], $env['SCHEDULED_PUSH_PRIVATE_KEY'],
                $env['SCHEDULED_PUSH_PUBLIC_KEY'], $env['SCHEDULED_PUSH_SUBJECT']
            ))) {
                return 78;
            }
            $push = new Push($db, recipients: Recipients::fromProject($db, $root, $env));
            $deliver = static function (#[\SensitiveParameter] array $task) use ($pipe, $env, $root): string {
                $line = json_encode($task, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
                if ($pipe) {
                    if (fwrite(STDOUT, $line) !== strlen($line) || !fflush(STDOUT)) {
                        return 'retry';
                    }
                    $read = [STDIN];
                    $write = $error = null;
                    if (stream_select($read, $write, $error, 20) !== 1) {
                        return 'retry';
                    }
                    return trim((string) fgets(STDIN, 32));
                }
                return self::local($line, $env, $root);
            };
            for ($i = 0; $i < 25; $i++) {
                $result = $push->dispatch($deliver);
                if ($result === 'idle') {
                    break;
                }
                if (in_array($result, ['retry', 'failed'], true)) {
                    // In pipe mode an uncertain response could otherwise be applied to another job.
                    return 1;
                }
            }
            return 0;
        } catch (Throwable) {
            return 1;
        }
    }

    private static function local(#[\SensitiveParameter] string $line, #[\SensitiveParameter] array $env, string $root): string
    {
        $node = (string) $env['SCHEDULED_PUSH_NODE'];
        $worker = (string) ($env['SCHEDULED_PUSH_WORKER'] ?? $root . '/tools/scheduled-push/worker.mjs');
        if (!is_file($worker) || !is_executable($node)) {
            return 'retry';
        }
        $proc = proc_open([$node, $worker, '--stdio'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'a'],
        ], $pipes, null, array_intersect_key($env, array_flip([
            'SCHEDULED_PUSH_ENABLED', 'SCHEDULED_PUSH_SUBJECT', 'SCHEDULED_PUSH_PUBLIC_KEY', 'SCHEDULED_PUSH_PRIVATE_KEY',
        ])), ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return 'retry';
        }
        try {
            if (fwrite($pipes[0], $line) !== strlen($line)) {
                return 'retry';
            }
            fclose($pipes[0]);
            $read = [$pipes[1]];
            $write = $error = null;
            if (stream_select($read, $write, $error, 20) !== 1) {
                return 'retry';
            }
            return trim((string) fgets($pipes[1], 32));
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc);
            }
            proc_close($proc);
        }
    }
}
