<?php

declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Communications;

use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Mail\TransactionalEmail;
use App\Core\WebAdmin\Mail\WebAdminMailConfigurationLoader;
use App\Core\WebAdmin\Mail\WebAdminMailMessage;
use App\Core\WebAdmin\Mail\WebAdminMailTransportFactory;
use App\Core\WebAdmin\Mail\WebAdminMailTransportInterface;
use PDO;
use Throwable;

final class MailWorker
{
    public function __construct(private readonly WebAdminMailTransportInterface $transport, private readonly string $brand)
    {
    }

    /** Bounded CLI command. The HTTP application never sends a campaign. */
    public static function run(PDO $db, int $seconds = 0, #[\SensitiveParameter] ?array $environment = null, ?string $root = null): int
    {
        if (PHP_SAPI !== 'cli' || $seconds < 0 || $seconds > 3600) {
            return 64;
        }
        try {
            $env = $environment ?? ($_ENV + getenv());
            if ($root === null || $root === '') return 78;
            $profile = ProjectRuntimeProfile::fromEnvironment($env);
            // Reject loopback explicitly: this installation shares the production database.
            if (($env['SCHEDULED_MAIL_ENABLED'] ?? '') !== '1' || $profile->isDevelopmentLoopbackHttp()
                || !in_array($env['DEV_MODE'] ?? null, ['0', 'false', 'off', false], true)) {
                return 78;
            }
            $config = (new WebAdminMailConfigurationLoader())->load($env);
            if (!$config->isProductionSmtp() || $profile->origin() !== $config->publicOrigin()) {
                return 78;
            }
            $worker = new self((new WebAdminMailTransportFactory())->create($config), $config->fromName());
            $queue = new Communications($db, recipients: Recipients::fromProject($db, $root, $env));
            $until = hrtime(true) + $seconds * 1_000_000_000;
            $code = 0;
            do {
                $result = $queue->dispatch($worker->deliver(...));
                if (in_array($result['status'], ['failed', 'retry', 'lost_lease'], true)) {
                    $code = 1;
                }
                if ($result['wait'] < 1 || $result['status'] === 'busy'
                    || hrtime(true) + $result['wait'] * 1_000_000_000 >= $until) {
                    break;
                }
                sleep($result['wait']);
            } while (hrtime(true) < $until);
            return $code;
        } catch (Throwable) {
            return 1;
        }
    }

    /** @param array{email:string,subject:string,body:string,locale:string} $row */
    public function deliver(#[\SensitiveParameter] array $row): void
    {
        $this->transport->send(new WebAdminMailMessage(
            $row['email'],
            null,
            $row['subject'],
            $row['body'],
            TransactionalEmail::fromText($row['locale'], $this->brand, $row['subject'], $row['body'])
        ));
    }
}
