<?php

declare(strict_types=1);

namespace Tests\Communications;

use App\Core\Communications\CampaignDraft;
use App\Core\Communications\CampaignQueue;
use App\Core\Communications\CommunicationsView;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Http\WebAdminUi;
use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CampaignNoticesTest extends TestCase
{
    private const DRAFT = ['subject'=>'Hello','body'=>'Notice','scope'=>'all','categories'=>[],'people'=>[]];
    private const PEOPLE = [
        ['id'=>'1','email'=>'first@example.test','label'=>'First'],
        ['id'=>'2','email'=>'second@example.test','label'=>'Second'],
    ];
    private string $dir;
    private CampaignQueue $queue;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) self::markTestSkipped('Requires pdo_sqlite.');
        $this->dir = sys_get_temp_dir() . '/campaign-notices-' . bin2hex(random_bytes(12));
        $this->queue = new CampaignQueue($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            unset($this->queue);
            (new Filesystem())->remove($this->dir);
        }
    }

    public function testFullRollingHourRequiresConfirmationButDoesNotRequeueAnEarlierSuccess(): void
    {
        $enqueue = fn(string $id, bool $allowWait) => $this->queue->enqueue($id, 'actor', self::DRAFT, self::PEOPLE, $allowWait);
        self::assertNull($this->queue->quotaResumesAt());
        $first = $enqueue('one', false);
        $db = new PDO('sqlite:' . $this->dir . '/' . CampaignQueue::FILENAME);
        $now = time();
        $db->exec("CREATE TABLE reservations (reserved_at REAL NOT NULL);
            INSERT INTO reservations VALUES ($now-4000);
            WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i+1 FROM n WHERE i < 178)
            INSERT INTO reservations SELECT $now-i*10 FROM n");
        self::assertNull($this->queue->quotaResumesAt());
        $db->exec("INSERT INTO reservations VALUES ($now-1790+0.2)");
        self::assertSame(gmdate(DATE_ATOM, $now+1811), $this->queue->quotaResumesAt());
        self::assertSame($first, $enqueue('one', false));
        try {
            $enqueue('two', false);
            self::fail('A new campaign must not silently enter a full queue.');
        } catch (DomainException $e) {
            self::assertStringContainsString('espera', $e->getMessage());
        }
        self::assertCount(1, $this->queue->history());
        $second = $enqueue('two', true);
        self::assertSame($second, $enqueue('two', true));
        self::assertSame(self::DRAFT, $this->queue->detail($second)['campaign']);
        self::assertSame(181, $db->query('SELECT COUNT(*) FROM reservations')->fetchColumn());
        $db->exec('UPDATE reservations SET reserved_at=reserved_at-3600');
        self::assertNull($this->queue->quotaResumesAt());
    }

    public function testReuseDetectsChangedAccountsEvenWithSameCountAndDistinguishesSignatureChanges(): void
    {
        $sender = ['id'=>'a','name'=>'Panel','from'=>'sender@example.test','reply'=>'','signature'=>'Initial'];
        $id = $this->queue->enqueue('one', 'actor', self::DRAFT + ['sender'=>$sender], self::PEOPLE);
        $same = $this->queue->reuseChanges($id, array_reverse(self::PEOPLE), $sender);
        self::assertSame([], array_filter($same));
        $new = self::PEOPLE;
        $new[0]['id'] = '3';
        self::assertTrue($this->queue->reuseChanges($id, $new, $sender)['recipients']);
        $changes = $this->queue->reuseChanges($id, self::PEOPLE, ['id'=>'b','signature'=>'New'] + $sender);
        self::assertSame(['signature'=>true], array_filter($changes));
        $changes = $this->queue->reuseChanges($id, [], ['reply'=>'new@example.test','signature'=>''] + $sender);
        self::assertSame(['recipients'=>true,'sender'=>true,'signature'=>true], $changes);
        $compose = CommunicationsView::render('/admin/communications', 'csrf', [
            'canCompose'=>true,'view'=>'compose','draft'=>self::DRAFT,'directory'=>['people'=>[],'categories'=>[]],
            'changes'=>$changes,
        ]);
        foreach (['destinatarios han cambiado','cambiado el remitente','cambiado la firma'] as $copy) {
            self::assertStringContainsString($copy, $compose);
        }
        self::assertStringNotContainsString('example.test', $compose);
    }

    public function testReviewAndStatusShowLocalizedEstimateAndWaitConsentIsBoundToPreview(): void
    {
        $quota = '2026-12-30T12:23:00+00:00';
        $signed = self::DRAFT + ['allowWait'=>true];
        $id = CampaignDraft::sign('key', 'csrf', $signed, self::PEOPLE);
        self::assertTrue(CampaignDraft::matches($id, 'key', 'csrf', $signed, self::PEOPLE));
        self::assertFalse(CampaignDraft::matches($id, 'key', 'csrf', self::DRAFT, self::PEOPLE));
        $render = static fn(?string $wait) => CommunicationsView::render('/admin/communications', 'csrf', [
            'canCompose'=>true, 'view'=>'review', 'draft'=>self::DRAFT,
            'review'=>['id'=>$id, 'recipients'=>self::PEOPLE, 'quota'=>$wait],
        ]);
        self::assertStringContainsString('Confirmar envío', $render(null));
        self::assertStringContainsString('Enviar cuando sea posible', $render($quota));
        self::assertStringContainsString($quota, $render($quota));
        self::assertStringContainsString($quota, CommunicationsView::render('/admin/communications', 'csrf', ['quota'=>$quota]));
        (new Filesystem())->dumpFile($this->dir . '/App/config/webadmin-brand.php',
            "<?php return ['panel_languages' => ['eu', 'es']];");
        $ui = WebAdminUi::forProject($this->dir, '/admin', []);
        $ui(Request::fromInput(['REQUEST_METHOD'=>'GET', 'REQUEST_URI'=>'/admin/communications']),
            static function () use ($render, $quota): Response {
                self::assertStringContainsString('Bidali ahal denean', $render($quota));
                return new Response(200, '');
            });
    }
}
