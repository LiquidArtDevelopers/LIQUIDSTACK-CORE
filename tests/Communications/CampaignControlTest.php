<?php

declare(strict_types=1);

namespace Tests\Communications;

use App\Core\Communications\CampaignQueue;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Mail\WebAdminMailMessage;
use App\Core\WebAdmin\Mail\WebAdminMailTransportInterface;
use Closure;
use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class CampaignControlTest extends TestCase
{
    private string $dir;
    private CampaignQueue $queue;
    private ControlTransport $transport;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requires pdo_sqlite.');
        }
        $this->dir = sys_get_temp_dir() . '/campaign-controls-' . bin2hex(random_bytes(12));
        $this->queue = new CampaignQueue($this->dir);
        $this->transport = new ControlTransport();
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            unset($this->queue, $this->transport);
            gc_collect_cycles();
            (new Filesystem())->remove($this->dir);
        }
    }

    private function db(): PDO
    {
        return new PDO('sqlite:' . $this->dir . '/' . CampaignQueue::FILENAME);
    }

    private static function recipient(string $id): array
    {
        return ['id' => $id, 'email' => "test$id@example.test"];
    }

    private function enqueue(string ...$ids): int
    {
        return $this->queue->enqueue(implode('-', $ids), 'operator', ['subject' => 'Test'],
            array_map(self::recipient(...), $ids));
    }

    private function dispatch(int $limit = 10, bool $paced = false, ?callable $resolve = null): array
    {
        return $this->queue->dispatch($this->transport, $resolve ?? self::recipient(...),
            static fn(array $campaign, array $to) => new WebAdminMailMessage(
                $to['email'], null, $campaign['subject'], 'Test', '<p>Test</p>'
            ), $limit, 1, $paced);
    }

    private static function denied(callable $change): string
    {
        try {
            $change();
            self::fail('Unsafe change was accepted.');
        } catch (DomainException $e) {
            return $e->getMessage();
        }
    }

    public function testV1PauseSurvivesReopeningAndDoesNotStarveOtherCampaigns(): void
    {
        $first = $this->enqueue('1', '2');
        $this->enqueue('3');
        // The entire original schema and its queued content, without the additive table.
        $this->db()->exec('DROP TABLE campaign_controls');
        $this->queue = new CampaignQueue($this->dir);
        $before = $this->queue->history()[1]['revision'];
        self::assertSame($before, $this->queue->detail($first)['revision']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $before);
        $this->queue->control($first, 'pause', $before);
        $this->queue = new CampaignQueue($this->dir);
        $this->queue->control($first, 'pause', $before);
        $paused = $this->queue->detail($first);
        self::assertTrue($paused['paused']);
        self::assertSame('paused', $paused['status']);
        self::assertSame(2, $paused['pending']);
        self::assertSame(['paused', 'paused'], array_column($paused['recipients'], 'status'));
        self::denied(fn() => $this->queue->control($first, 'cancel', $before));
        self::assertSame(1, $this->dispatch()['examined']);
        self::assertTrue($this->queue->pending());
        self::denied(fn() => $this->queue->changeSender(fn() => self::fail('Changed while paused.')));
        self::assertSame(0, $this->dispatch()['examined']);
        $this->queue->control($first, 'resume', $paused['revision']);
        self::assertNotSame($before, $this->queue->detail($first)['revision']);
        self::denied(fn() => $this->queue->control($first, 'pause', $before));
        self::assertSame(2, $this->dispatch()['sent']);
        self::assertSame(['test3@example.test', 'test1@example.test', 'test2@example.test'], $this->transport->sent);
        self::assertSame(1, $this->db()->query('PRAGMA user_version')->fetchColumn());
    }

    public function testCancelAffectsOnlyPendingAndCanNeverBeResumedOrRetried(): void
    {
        $id = $this->enqueue('1', '2');
        $old = $this->queue->detail($id)['revision'];
        self::assertSame(1, $this->dispatch(1)['sent']);
        self::denied(fn() => $this->queue->control($id, 'cancel', $old));
        $this->queue->control($id, 'pause', $this->queue->detail($id)['revision']);
        $revision = $this->queue->detail($id)['revision'];
        $this->queue->control($id, 'cancel', $revision);
        $this->queue->control($id, 'cancel', $revision);
        $row = $this->queue->detail($id);
        self::assertSame(['sent', 'cancelled'], array_column($row['recipients'], 'status'));
        self::assertSame('partial', $row['status']);
        self::assertSame(1, $row['cancelled']);
        self::assertSame(0, $row['skipped']);
        self::assertFalse($row['paused']);
        self::assertFalse($this->queue->pending());
        foreach (['resume','retry','pause','cancel','other'] as $action) {
            self::denied(fn() => $this->queue->control($id, $action, $row['revision']));
        }
        $second = $this->enqueue('3');
        $this->queue->control($second, 'cancel', $this->queue->detail($second)['revision']);
        self::assertSame('cancelled', $this->queue->history()[0]['status']);
        self::assertSame(0, $this->dispatch()['examined']);
        self::assertSame(['test1@example.test'], $this->transport->sent);
    }

    public function testRetryIsBoundToTheSpecificFailureAndDoesNotResetAttemptsOrBypassPacing(): void
    {
        $id = $this->enqueue('1','2','3','4','5','6');
        $this->db()->exec("UPDATE deliveries SET status='failed', reason='transport_failed', attempts=3 WHERE id=2;
            UPDATE deliveries SET status='sending', attempts=1 WHERE id=3;
            UPDATE deliveries SET status='uncertain', reason='transport_unknown' WHERE id=4;
            UPDATE deliveries SET status='skipped', reason='ineligible' WHERE id=5;
            UPDATE deliveries SET due_at=due_at+3600 WHERE id=6");
        self::assertSame(1, $this->dispatch(2, true)['sent']);
        $this->queue->control($id, 'pause', $this->queue->detail($id)['revision']);
        $before = $this->queue->history()[0];
        self::assertSame(1, $before['retryable']);
        self::assertSame(2, $before['uncertain']);
        $this->queue->control($id, 'retry', $before['revision']);
        self::assertSame(0, $this->dispatch()['examined']);
        $this->queue->control($id, 'resume', $this->queue->detail($id)['revision']);
        self::assertSame(0, $this->dispatch(1, true)['examined']);
        $this->db()->exec('UPDATE reservations SET reserved_at=reserved_at-60;
            WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i < 179)
            INSERT INTO reservations (reserved_at) SELECT (SELECT MIN(reserved_at) FROM reservations) FROM n');
        self::assertSame(0, $this->dispatch(1, true)['examined']);
        $this->db()->exec('UPDATE reservations SET reserved_at=reserved_at-3600');
        self::assertSame(1, $this->dispatch(1, true)['sent']);
        $this->db()->exec('UPDATE deliveries SET due_at=0 WHERE id=6');
        self::assertSame(1, $this->dispatch(resolve: static fn() => null)['skipped']);
        $detail = $this->queue->detail($id);
        self::assertSame(['sent','sent','uncertain','uncertain','skipped','skipped'], array_column($detail['recipients'], 'status'));
        self::assertSame(4, $detail['recipients'][1]['attempts']);
        self::assertSame(['test1@example.test','test2@example.test'], $this->transport->sent);
    }

    public function testDelayedDuplicateRetryAfterAnotherFailureDoesNotRequeueIt(): void
    {
        $id = $this->enqueue('1');
        $this->db()->exec("UPDATE deliveries SET status='failed', reason='lookup_failed', attempts=3");
        $revision = $this->queue->detail($id)['revision'];
        $this->queue->control($id, 'retry', $revision);
        self::assertSame(1, $this->dispatch(resolve: static fn() => throw new RuntimeException())['failed']);
        $this->queue->control($id, 'retry', $revision);
        self::assertFalse($this->queue->pending());
        $this->queue->control($id, 'retry', $this->queue->detail($id)['revision']);
        self::assertSame(1, $this->dispatch(resolve: static fn() => null)['skipped']);
        self::assertSame([], $this->transport->sent);
    }

    public function testWorkerAndSenderSwitchExcludeOneAnotherAndChangesAreNonblocking(): void
    {
        $id = $this->enqueue('1');
        $other = new CampaignQueue($this->dir);
        $busy = [];
        $this->transport->duringSend = static function () use ($other, $id, &$busy): void {
            $revision = $other->detail($id)['revision'];
            foreach (['pause', 'resume', 'cancel', 'retry'] as $action) {
                $busy[] = self::denied(fn() => $other->control($id, $action, $revision));
            }
            $busy[] = self::denied(fn() => $other->changeSender(fn() => self::fail('Switched during SMTP.')));
        };
        self::assertSame(1, $this->dispatch()['sent']);
        self::assertCount(5, $busy);
        foreach ($busy as $message) {
            self::assertStringContainsString('en curso', $message);
        }
        $other->changeSender(function () use ($id): void {
            self::assertSame(0, $this->dispatch()['examined']);
            $message = self::denied(fn() => $this->queue->control($id, 'cancel', $this->queue->detail($id)['revision']));
            self::assertStringContainsString('en curso', $message);
        });
    }

    public function testConflictDoesNotEchoInputAndUsesPanelLanguage(): void
    {
        $action = fn() => $this->queue->control(1, 'pause', 'untrusted-input');
        $es = self::denied($action);
        self::assertStringContainsString('Actualiza', $es);
        self::assertStringNotContainsString('untrusted-input', $es);
        (new Filesystem())->dumpFile($this->dir . '/App/config/webadmin-brand.php',
            "<?php return ['panel_languages' => ['eu', 'es']];");
        $middleware = WebAdminUi::forProject($this->dir, '/admin', []);
        $request = Request::fromInput(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/communications']);
        $middleware($request, static function () use ($action): Response {
            self::assertStringContainsString('Eguneratu', self::denied($action));
            return new Response(200, '');
        });
    }
}

final class ControlTransport implements WebAdminMailTransportInterface
{
    public array $sent = [];
    public ?Closure $duringSend = null;

    public function send(WebAdminMailMessage $message): void
    {
        if ($this->duringSend) ($this->duringSend)();
        $this->sent[] = $message->recipientEmail();
    }
}
