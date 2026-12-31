<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use App\Core\Commerce\Scheduled\Realtime\Hub;
use App\Core\Commerce\Scheduled\Realtime\Outbox;


final class ScheduledRealtimeOutboxTest extends TestCase
{
    private PDO $db;
    private Outbox $outbox;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Isolated outbox test requires pdo_sqlite');
        }
        $this->db = new PDO('sqlite::memory:');
        $this->outbox = new Outbox($this->db);
        foreach ($this->outbox->schema() as $sql) $this->db->exec($sql);
    }

    private function queue(int ...$ids): void
    {
        $this->db->beginTransaction();
        foreach ($ids as $id) $this->outbox->availability($id);
        $this->db->commit();
    }

    public function testRollbackCannotPublishAndFailuresDoNotDelete(): void
    {
        $this->db->beginTransaction();
        $this->outbox->availability(18);
        $this->db->rollBack();
        $this->queue(11, 12, 11);
        $times = static fn(int $id) => [$id + 1000];
        self::assertSame(0, $this->outbox->flush(Hub::fromEnvironment([]), $times));
        self::assertSame(0, $this->outbox->flush(fn() => false, $times));
        $deliveries = [];
        $emit = static function (int $id, array $deadlines) use (&$deliveries) {
            $deliveries[] = [$id, $deadlines];
            return true;
        };
        self::assertSame(1, $this->outbox->flush($emit, $times, 1));
        self::assertSame(1, $this->outbox->flush($emit, $times));
        self::assertSame(0, $this->outbox->flush($emit, $times));
        self::assertSame([[11, [1011]], [12, [1012]]], $deliveries);
    }

    public function testConcurrentCommitCannotLoseTheNextInvalidation(): void
    {
        $this->queue(47);
        $deliver = function (int $group) {
            $this->queue($group);
            return true;
        };
        self::assertSame(1, $this->outbox->flush($deliver, fn() => []));
        self::assertSame(1, $this->outbox->flush(fn() => true, fn() => []));
        self::assertSame(0, $this->outbox->flush(fn() => true, fn() => []));
    }

    public function testDeliveryInsideInventoryTransactionIsRejected(): void
    {
        $this->db->beginTransaction();
        $this->expectException(LogicException::class);
        $this->outbox->flush(fn() => true, fn() => []);
    }

    public function testWriteOutsideInventoryTransactionIsRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->outbox->availability(1);
    }
}
