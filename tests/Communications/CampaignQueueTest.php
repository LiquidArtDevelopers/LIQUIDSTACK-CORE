<?php

declare(strict_types=1);

namespace Tests\Communications;

use App\Core\Communications\CampaignQueue;
use App\Core\WebAdmin\Mail\WebAdminMailMessage;
use App\Core\WebAdmin\Mail\WebAdminMailTransportException;
use App\Core\WebAdmin\Mail\WebAdminMailTransportInterface;
use Closure;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CampaignQueueTest extends TestCase
{
    private const MESSAGE = ['subject' => 'Eskolako berriak', 'body' => "Kaixo!\nOstiralean bilera.", 'categories' => [3]];
    private string $dir;
    private CampaignQueue $queue;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requires pdo_sqlite.');
        }
        $this->dir = sys_get_temp_dir() . '/campaign-test-' . bin2hex(random_bytes(10));
        $this->queue = new CampaignQueue($this->dir);
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir)) {
            return;
        }
        unset($this->queue);
        gc_collect_cycles();
        foreach (['.lock', '-journal', ''] as $suffix) {
            $file = $this->dir . '/' . CampaignQueue::FILENAME . $suffix;
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->dir);
    }

    private function database(): PDO
    {
        return new PDO('sqlite:' . $this->dir . '/' . CampaignQueue::FILENAME);
    }

    private static function person(string $id): array
    {
        return ['id' => $id, 'email' => "user$id@example.test", 'label' => 'Persona ' . $id];
    }

    private static function compose(array $campaign, array $person): WebAdminMailMessage
    {
        return new WebAdminMailMessage(
            $person['email'], null, $campaign['subject'], $campaign['body'], '<p>' . htmlspecialchars($campaign['body']) . '</p>'
        );
    }

    private function enqueue(int $size): int
    {
        return $this->queue->enqueue('form', 'actor', self::MESSAGE, array_map(self::person(...), range(1, $size)));
    }

    public function testStableRequestCanonicalAddressesPersistentHistoryAndBatchLimit(): void
    {
        self::assertFalse($this->queue->pending());
        self::assertNull($this->queue->detail(10));
        $id = $this->queue->enqueue('form', 'actor', self::MESSAGE, [
            self::person('1'), ['id' => 3, 'email' => ' USER1@example.test '], self::person('2'),
        ]);
        $this->queue = new CampaignQueue($this->dir);
        self::assertSame($id, $this->enqueue(2));
        self::assertTrue($this->queue->pending());
        $before = $this->queue->history();
        self::assertCount(1, $before);
        self::assertSame(2, $before[0]['total']);
        self::assertSame('pending', $before[0]['status']);
        self::assertStringNotContainsString('@', json_encode($before));
        self::assertStringNotContainsString('Kaixo', json_encode($before));
        $transport = new TestCampaignTransport();
        $result = $this->queue->dispatch($transport, self::person(...), self::compose(...), 1);
        self::assertSame(['examined' => 1, 'sent' => 1, 'retry_scheduled' => 0,
            'failed' => 0, 'skipped' => 0, 'uncertain' => 0], $result);
        self::assertSame(1, $this->queue->history()[0]['pending']);
        $this->queue->dispatch($transport, self::person(...), self::compose(...));
        self::assertSame(0, $this->queue->dispatch($transport, self::person(...), self::compose(...))['examined']);
        self::assertFalse($this->queue->pending());
        self::assertSame(['user1@example.test', 'user2@example.test'], $transport->sent);
        $detail = $this->queue->detail($id);
        self::assertSame('completed', $detail['status']);
        self::assertSame(self::MESSAGE, $detail['campaign']);
        self::assertSame(['sent', 'sent'], array_column($detail['recipients'], 'status'));
        self::assertSame(['Persona 1', 'Persona 2'], array_column($detail['recipients'], 'label'));
        self::assertSame([1, 1], array_column($detail['recipients'], 'attempts'));
        $next = $this->queue->enqueue('form', 'another', self::MESSAGE, [self::person('1')]);
        self::assertNotSame($id, $next);
        self::assertSame([$next], array_column($this->queue->history(1), 'id'));
    }

    public function testMalformedRecipientRollsBackEntireCampaignAndRejectsBadLimits(): void
    {
        foreach ([['email' => 'invalid'], ['eligibility' => 'short'], ['id' => '']] as $invalid) {
            try {
                $this->queue->enqueue('form', 'actor', self::MESSAGE, [self::person('1'), $invalid + self::person('2')]);
                self::fail('Bad recipient accepted.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->queue->history());
                self::assertFalse($this->queue->pending());
            }
        }
        $this->enqueue(1);
        foreach ([[0, 1], [101, 2], [1, 0], [1, 121]] as [$limit, $seconds]) {
            try {
                $this->queue->dispatch(new TestCampaignTransport(), self::person(...), self::compose(...), $limit, $seconds);
                self::fail('Bad limits accepted.');
            } catch (InvalidArgumentException) {
                self::assertSame(1, $this->queue->history()[0]['pending']);
            }
        }
    }

    public function testNewAddressRejoinedCategoryMissingAndWrongAccountAreExcluded(): void
    {
        $revision = hash('sha256', 'first membership');
        $people = array_map(static fn ($n) => self::person((string) $n) + ['eligibility' => $revision], range(1, 7));
        $id = $this->queue->enqueue('review', 'admin', self::MESSAGE, $people);
        $current = static function (string $id, array $campaign) use ($revision): ?array {
            self::assertSame(self::MESSAGE, $campaign);
            return match ($id) {
                '1' => null,
                '2' => ['email' => 'different@example.test', 'eligibility' => $revision],
                '3' => self::person($id) + ['eligibility' => hash('sha256', 'second membership')],
                '4' => self::person($id),
                '5' => self::person('99'),
                '6' => ['email' => 'bad', 'eligibility' => $revision],
                default => self::person($id) + ['eligibility' => $revision],
            };
        };
        $transport = new TestCampaignTransport();
        $result = $this->queue->dispatch($transport, $current, self::compose(...));
        self::assertSame(6, $result['skipped']);
        self::assertSame(['user7@example.test'], $transport->sent);
        $detail = $this->queue->detail($id);
        self::assertSame('partial', $detail['status']);
        self::assertSame(['ineligible', 'address_changed', 'ineligible', 'ineligible',
            'invalid_recipient', 'invalid_recipient', ''], array_column($detail['recipients'], 'reason'));
        self::assertStringNotContainsString($revision, json_encode($detail));
        self::assertStringNotContainsString('@', json_encode($result));
    }

    public function testTransportBackoffRechecksEligibilityAndEventuallyStops(): void
    {
        $id = $this->enqueue(3);
        $transport = new TestCampaignTransport(static fn () => throw new WebAdminMailTransportException());
        $result = $this->queue->dispatch($transport, self::person(...), self::compose(...));
        self::assertSame(3, $result['retry_scheduled']);
        self::assertSame(0, $this->queue->dispatch($transport, self::person(...), self::compose(...))['examined']);
        $db = $this->database();
        self::assertSame(60, $db->query('SELECT MIN(due_at - updated_at) FROM deliveries')->fetchColumn());
        $db->exec('UPDATE deliveries SET due_at = 0');
        $transport->action = static function (WebAdminMailMessage $message): void {
            if ($message->recipientEmail() === 'user3@example.test') {
                throw new WebAdminMailTransportException();
            }
        };
        $lookup = static fn ($id) => $id === '2' ? null : self::person($id);
        $result = $this->queue->dispatch($transport, $lookup, self::compose(...));
        self::assertSame(1, $result['retry_scheduled']);
        self::assertSame(1, $result['sent']);
        self::assertSame(1, $result['skipped']);
        self::assertSame(300, $db->query('SELECT MAX(due_at - updated_at) FROM deliveries')->fetchColumn());
        $db->exec('UPDATE deliveries SET due_at = 0');
        self::assertSame(1, $this->queue->dispatch($transport, $lookup, self::compose(...))['failed']);
        self::assertSame(['user1@example.test'], $transport->sent);
        $rows = $this->queue->detail($id)['recipients'];
        self::assertSame([2, 2, 3], array_column($rows, 'attempts'));
        self::assertSame(['', 'ineligible', 'transport_failed'], array_column($rows, 'reason'));
        self::assertFalse($this->queue->pending());
    }

    public function testConcurrentWorkerCannotReclaimSendingOrBlockIndependentEnqueue(): void
    {
        $id = $this->enqueue(1);
        $other = new CampaignQueue($this->dir);
        $observed = [];
        $transport = new TestCampaignTransport(static function () use ($other, $id, &$observed): void {
            $observed[] = $other->detail($id)['status'];
            $observed[] = $other->dispatch(new TestCampaignTransport(), self::person(...), self::compose(...))['examined'];
            $observed[] = $other->enqueue('second', 'admin', self::MESSAGE, [self::person('2')]);
        });
        self::assertSame(1, $this->queue->dispatch($transport, self::person(...), self::compose(...), 1)['sent']);
        self::assertSame(['sending', 0, $id + 1], $observed);
        self::assertTrue($this->queue->pending());
    }

    public function testInterruptedAndUnknownDeliveriesAreNotAutomaticallyReplayed(): void
    {
        $id = $this->enqueue(2);
        $this->database()->exec("UPDATE deliveries SET status = 'sending', attempts = 1 WHERE id = 1");
        $transport = new TestCampaignTransport(static fn () => throw new RuntimeException('secret-transport-diagnostic'));
        $result = $this->queue->dispatch($transport, self::person(...), self::compose(...));
        self::assertSame(2, $result['uncertain']);
        self::assertSame([], $transport->sent);
        $detail = $this->queue->detail($id);
        self::assertSame(['interrupted', 'transport_unknown'], array_column($detail['recipients'], 'reason'));
        self::assertStringNotContainsString('secret-', json_encode([$detail, $result]));
        self::assertFalse($this->queue->pending());
    }

    public function testLookupAndTemplateErrorsNeverLeakDetailsOrRedirectDelivery(): void
    {
        $id = $this->enqueue(3);
        $transport = new TestCampaignTransport();
        $result = $this->queue->dispatch(
            $transport,
            static fn ($id) => $id === '1' ? throw new RuntimeException('secret-directory') : self::person($id),
            static fn ($campaign, $person) => $person['id'] === '2'
                ? throw new RuntimeException('secret-template')
                : self::compose($campaign, self::person('99'))
        );
        self::assertSame(1, $result['retry_scheduled']);
        self::assertSame(2, $result['failed']);
        self::assertSame([], $transport->sent);
        $detail = $this->queue->detail($id);
        self::assertSame(['lookup_failed', 'compose_failed', 'invalid_recipient'], array_column($detail['recipients'], 'reason'));
        self::assertStringNotContainsString('secret-', json_encode([$detail, $result]));
    }

    public function testPacingSurvivesProcessRestartAndAppliesAcrossCampaigns(): void
    {
        $this->enqueue(1);
        $transport = new TestCampaignTransport();
        $run = fn () => $this->queue->dispatch($transport, self::person(...), self::compose(...), 3, 1, paced: true);
        self::assertSame(1, $run()['sent']);
        $this->queue->enqueue('next', 'another', self::MESSAGE, [self::person('2')]);
        $this->queue = new CampaignQueue($this->dir);
        // The next ten-second slot cannot fit in a one-second run.
        self::assertSame(0, $run()['examined']);
        $db = $this->database();
        $db->exec('UPDATE reservations SET reserved_at = reserved_at - 60');
        $db->exec('WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i < 179)
            INSERT INTO reservations (reserved_at) SELECT (SELECT MIN(reserved_at) FROM reservations) FROM n');
        self::assertSame(180, $db->query('SELECT COUNT(*) FROM reservations')->fetchColumn());
        self::assertSame(0, $run()['examined']);
        self::assertTrue($this->queue->pending());
        $db->exec('UPDATE reservations SET reserved_at = reserved_at - 3600');
        self::assertSame(1, $run()['sent']);
        self::assertSame(1, $db->query('SELECT COUNT(*) FROM reservations')->fetchColumn());
        self::assertSame(['user1@example.test', 'user2@example.test'], $transport->sent);
    }

    public function testRefusesFutureSchemaWithoutDowngradingIt(): void
    {
        $this->database()->exec('PRAGMA user_version = 99');
        try {
            new CampaignQueue($this->dir);
            self::fail('Future schema accepted.');
        } catch (RuntimeException) {
            self::assertSame(99, $this->database()->query('PRAGMA user_version')->fetchColumn());
        }
    }
}

final class TestCampaignTransport implements WebAdminMailTransportInterface
{
    public array $sent = [];

    public function __construct(public ?Closure $action = null)
    {
    }

    public function send(WebAdminMailMessage $message): void
    {
        if ($this->action !== null) {
            ($this->action)($message);
        }
        $this->sent[] = $message->recipientEmail();
    }
}
