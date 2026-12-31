<?php

declare(strict_types=1);

use App\Core\WebAdmin\Mail\WebAdminMailMessage;
use App\Core\WebAdmin\Mail\WebAdminMailTransportInterface;
use PHPUnit\Framework\TestCase;
use App\Core\Commerce\Scheduled\Communications\Communications;
use App\Core\Commerce\Scheduled\Communications\MailWorker;
use App\Core\Commerce\Scheduled\Communications\Push;
use App\Core\Commerce\Scheduled\Communications\PushWorker;
use App\Core\Commerce\Scheduled\Communications\Recipients;

final class ScheduledCommunicationsTest extends TestCase
{
    private PDO $db;
    private Communications $service;
    private int $now = 2000000000;
    private const USERS = [
        ['id' => 1, 'email' => 'A@example.test', 'locale' => 'eu', 'phone' => '636 100 200'],
        ['id' => 2, 'email' => 'b@example.test', 'phone' => '+33 612345678'],
        ['id' => 1, 'email' => 'a@EXAMPLE.test', 'locale' => 'eu', 'phone' => '636 100 200'],
    ];

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('PRAGMA foreign_keys=ON');
        $this->service = new Communications($this->db, fn () => $this->now, '34');
        $this->service->install();
        $this->service->install();
    }

    public function testChatKeepsSeparateOwnerAndOperatorCursors(): void
    {
        $c = $this->service;
        $first = $c->send(2, null, 'Pregunta', 'request-1');
        self::assertSame($first, $c->send(2, null, 'Pregunta', 'request-1'));
        $c->send(3, null, 'Otro usuario');
        self::assertSame([3, 2], array_column($c->inbox(), 'user_id'));
        self::assertSame(2, $c->unread(null, 5));
        self::assertSame(0, $c->read(2, true, $first['id'], 5));
        self::assertSame(1, $c->unread(null, 5));
        self::assertSame(2, $c->unread(null, 6));
        self::assertSame(1, $c->inbox(6)[1]['unread']);
        self::assertSame(0, $c->inbox(5)[1]['unread']);

        $answer = $c->send(2, 6, 'Respuesta');
        $mine = $c->thread(2, false);
        self::assertSame(['Pregunta', 'Respuesta'], array_column($mine['messages'], 'body'));
        self::assertTrue($mine['messages'][0]['read']);
        self::assertTrue($mine['messages'][1]['staff_id']);
        self::assertSame(1, $mine['unread']);
        self::assertSame(1, $c->unread(2));
        self::assertSame(0, $c->unread(3));
        self::assertSame(0, $c->read(2, false, $answer['id']));
        self::assertSame(0, $c->read(2, false, $first['id']));
        self::assertTrue($c->thread(2, true, $first['id'], 6)['messages'][0]['read']);
        self::assertSame(0, $c->thread(2, false)['unread']);
        self::assertSame([2, 3], array_column($c->inbox(), 'user_id'));

        $this->expectException(DomainException::class);
        $c->read(3, false, $answer['id']);
    }

    public function testReplayingDifferentContentAndUnauthorizedWritesFailClosed(): void
    {
        $this->service->send(4, null, 'Mensaje', 'request-2');
        try {
            $this->service->send(4, null, 'Cambio', 'request-2');
            self::fail('Conflicting request.');
        } catch (DomainException $e) {
            self::assertSame('chat.idempotency_conflict', $e->getMessage());
        }
        $forbidden = new Communications($this->db, null, '', static function () {
            throw new DomainException('forbidden');
        });
        try {
            $forbidden->send(4, 9, 'Denegado');
            self::fail('Forbidden role.');
        } catch (DomainException $e) {
            self::assertSame('forbidden', $e->getMessage());
        }
        self::assertFalse($this->db->inTransaction());
        self::assertCount(1, $this->service->thread(4, false)['messages']);
        $this->expectException(InvalidArgumentException::class);
        $this->service->thread(4, false, 0, 9);
    }

    public function testChatRateAndPagination(): void
    {
        for ($i = 1; $i <= 101; $i++) {
            if ($i % 20 === 1) {
                $this->now += 60;
            }
            $this->service->send(1, null, "Message $i");
            if ($i === 20) {
                try {
                    $this->service->send(1, null, 'Extra');
                    self::fail('Rate limit.');
                } catch (DomainException $e) {
                    self::assertSame('chat.rate_limited', $e->getMessage());
                }
            }
        }
        $page = $this->service->thread(1, true);
        self::assertTrue($page['more']);
        self::assertCount(100, $page['messages']);
        self::assertSame(1, $this->service->read(1, true, $page['through']));
        self::assertSame('Message 101', $this->service->thread(1, true, $page['through'])['messages'][0]['body']);
        $latest = $this->service->thread(1, true, 0, 3, 9007199254740991);
        self::assertSame('Message 2', $latest['messages'][0]['body']);
        self::assertSame(101, $latest['through']);
        self::assertSame(2, $latest['before']);
        $older = $this->service->thread(1, true, 0, 3, $latest['before']);
        self::assertSame(0, $older['before']);
        self::assertSame(['Message 1'], array_column($older['messages'], 'body'));
    }

    public function testMailAudienceNormalizedPrivateAndIdempotent(): void
    {
        $c = $this->service;
        $list = $c->audience(self::USERS);
        self::assertSame(['a@example.test','b@example.test'], array_column($list, 'email'));
        self::assertSame(['https://wa.me/34636100200','https://wa.me/33612345678'], array_column($list, 'whatsapp'));
        self::assertNull($c->whatsapp('1234'));
        self::assertNull($c->whatsapp('javascript:alert(1)'));
        self::assertSame('https://wa.me/34666000111', $c->whatsapp('0034666000111'));
        $batch = $c->queue(5, 'campaign-1', self::USERS, 'Aviso', '<x>');
        self::assertSame(2, $batch['total']);
        self::assertSame(2, $batch['pending']);
        self::assertSame($batch, $c->queue(5, 'campaign-1', array_reverse(self::USERS), 'Aviso', '<x>'));
        self::assertCount(1, $c->campaigns());
        $sink = new class implements WebAdminMailTransportInterface {
            public array $messages = [];
            public function send(WebAdminMailMessage $message): void
            {
                $this->messages[] = $message;
            }
        };
        $worker = new MailWorker($sink, 'Club');
        self::assertSame('sent', $c->dispatch($worker->deliver(...))['status']);
        $message = $sink->messages[0];
        self::assertSame('a@example.test', $message->recipientEmail());
        self::assertStringNotContainsString('b@example.test', $message->htmlBody());
        self::assertStringContainsString('&lt;x&gt;', $message->htmlBody());
        self::assertStringContainsString('lang="eu"', $message->htmlBody());
        self::assertSame('<x>', $message->textBody());
        self::assertSame(1, $c->campaigns()[0]['sent']);

        $this->expectException(DomainException::class);
        $c->queue(5, 'campaign-1', [$list[0]], 'Aviso', '<x>');
    }

    public function testInvalidMailDoesNotLeavePartialRowsOrLeakContent(): void
    {
        foreach ([
            [[], 'Aviso'], [self::USERS, "Title\nBcc: other@example.test"],
            [[...self::USERS, ['id' => 7, 'email' => "bad\n@example.test"]], 'Aviso'],
        ] as [$people, $subject]) {
            try {
                $this->service->queue(4, 'request-a', $people, $subject, 'hola');
                self::fail('Invalid mail accepted.');
            } catch (InvalidArgumentException $e) {
                self::assertStringNotContainsString('@', $e->getMessage());
            }
        }
        self::assertSame([], $this->service->campaigns());
        self::assertSame(78, MailWorker::run($this->db, 0,
            ['RAIZ'=>'http://localhost:9001','DEV_MODE'=>'1','SCHEDULED_MAIL_ENABLED'=>'1']));
        self::assertSame(78, PushWorker::run($this->db, false,
            ['RAIZ'=>'https://example.test','DEV_MODE'=>'0']));
    }

    public function testQuotaCoversAllCampaignsAndMultipleWorkersAcrossTheWholeRollingHour(): void
    {
        $c = $this->service;
        $second = new Communications($this->db, fn () => $this->now);
        $users = [];
        for ($i = 1; $i <= 179; $i++) {
            $users[] = ['id' => $i, 'email' => "p$i@example.test"];
        }
        $c->queue(5, 'campaign-a', $users, 'Test', 'Content');
        $second->queue(6, 'campaign-b', self::USERS, 'Test', 'Content');
        $noop = static fn () => true;
        $inner = null;
        $outer = $c->dispatch(function () use ($second, $noop, &$inner): bool {
            $inner = $second->dispatch($noop);
            return true;
        });
        self::assertSame('sent', $outer['status']);
        self::assertSame('busy', $inner['status']);
        for ($i = 1; $i < 180; $i++) {
            $this->now += 9;
            self::assertSame(['status'=>'throttled','wait'=>1], $c->dispatch($noop));
            $this->now++;
            self::assertSame('sent', $second->dispatch($noop)['status']);
        }
        $this->now += 10;
        self::assertSame(['status'=>'throttled','wait'=>1800], $second->dispatch($noop));
        $this->now += 1800;
        self::assertSame('sent', $c->dispatch($noop)['status']);
        self::assertSame('idle', $second->dispatch($noop)['status']);
        self::assertSame([2,179], array_column($c->campaigns(), 'sent'));
    }

    public function testWorkerCrashAndBackoffNeverStoreTransportExceptions(): void
    {
        $c = $this->service;
        $c->queue(5, 'campaign-x', [self::USERS[0]], 'Test', 'Content');
        $fail = static function (): never {
            throw new RuntimeException('DO NOT PERSIST');
        };
        foreach ([60,300,900,3600] as $delay) {
            self::assertSame('retry', $c->dispatch($fail)['status']);
            self::assertSame(['status'=>'delayed','wait'=>$delay], $c->dispatch($fail));
            $this->now += $delay;
        }
        self::assertSame('failed', $c->dispatch($fail)['status']);
        self::assertSame('idle', $c->dispatch($fail)['status']);
        self::assertSame(1, $c->campaigns()[0]['failed']);
        self::assertStringNotContainsString('DO NOT PERSIST', json_encode($c->campaigns()));

        $c->queue(5, 'campaign-y', [self::USERS[0]], 'Test', 'Content');
        $this->now += 10;
        $retry = null;
        $result = $c->dispatch(function () use ($c, &$retry): bool {
            $this->now += 301;
            $retry = $c->dispatch(static fn () => true);
            return true;
        });
        self::assertSame('sent', $retry['status']);
        self::assertSame('lost_lease', $result['status']);
        self::assertSame(1, $c->campaigns()[0]['sent']);
    }

    public function testPushRequiresOwnershipAndCoalescesUnreadWithoutExposingMessages(): void
    {
        $push = new Push($this->db, fn () => $this->now);
        $sub = self::subscription();
        $push->subscribe(1, $sub);
        $push->subscribe(1, $sub, 'eu');
        $push->unsubscribe(2, $sub['endpoint']);
        self::assertTrue($push->subscribed(1, $sub['endpoint']));
        self::assertFalse($push->subscribed(2, $sub['endpoint']));
        try {
            $push->subscribe(2, $sub);
            self::fail('Invalid owner.');
        } catch (DomainException $e) {
            self::assertSame('push.subscription_owner', $e->getMessage());
        }
        $c = $this->service;
        $c->send(1, 21, 'Privado');
        $c->send(1, 25, 'Secreto');
        $c->send(2, 25, 'Otra cuenta');
        $delivered = [];
        $sink = static function ($payload) use (&$delivered): string {
            $delivered[] = $payload;
            return 'sent';
        };
        self::assertSame('idle', $push->dispatch($sink));
        $this->now += 2;
        self::assertSame('sent', $push->dispatch($sink));
        self::assertSame('idle', $push->dispatch($sink));
        self::assertSame([['subscription'=>$sub, 'locale'=>'eu', 'unread'=>2]], $delivered);
        $msg = $c->send(1, 30, 'Leído');
        $c->read(1, false, $msg['id']);
        $this->now += 10;
        self::assertSame('idle', $push->dispatch($sink));
        $c->send(1, 30, 'Baja');
        $this->now += 10;
        self::assertSame('gone', $push->dispatch(static fn () => 'gone'));
        self::assertFalse($push->subscribed(1, $sub['endpoint']));
    }

    public function testCourseDirectoryReadsOnlyCurrentContactsWithTheInstallationPrefix(): void
    {
        $this->db->exec("CREATE TABLE sc_users (id INTEGER PRIMARY KEY,account_id TEXT,name TEXT,phone TEXT);
            CREATE TABLE other_accounts (id TEXT PRIMARY KEY,status TEXT,email_canonical TEXT,secret TEXT);
            INSERT INTO sc_users VALUES (3,'missing','C','123'),(2,'other','B','456'),(1,'first','A','789');
            INSERT INTO other_accounts VALUES ('first','active','a@example.test','private'),
                ('other','suspended','b@example.test','private'),('unused','active','c@example.test','private')");
        $contacts=new Recipients($this->db,'other_');
        self::assertSame([['id'=>1,'name'=>'A','phone'=>'789','email'=>'a@example.test']],$contacts->directory());
        $this->db->exec("UPDATE other_accounts SET email_canonical='updated@example.test' WHERE id='first'");
        self::assertSame('updated@example.test',$contacts->directory()[0]['email']);
    }

    public function testWorkerRechecksTheRecipientAfterTheLeaseAndOnRetry(): void
    {
        $this->db->exec("CREATE TABLE sc_users (id INTEGER PRIMARY KEY,account_id TEXT);
            CREATE TABLE other_accounts (id TEXT PRIMARY KEY,status TEXT,email_canonical TEXT);
            INSERT INTO sc_users VALUES (1,'demo');
            INSERT INTO other_accounts VALUES ('demo','active','a@example.test')");
        $guard=new Recipients($this->db,'other_');
        $mail=new Communications($this->db,fn()=>$this->now,recipients:$guard);
        $push=new Push($this->db,fn()=>$this->now,recipients:$guard);
        $push->subscribe(1,self::subscription());
        $mail->send(1,21,'Aviso');
        $mail->queue(21,'retry-guard',[self::USERS[0]],'Nuevo','Prueba');
        $sent=[];
        $transport=static function(array $row) use (&$sent): bool {
            $sent[]=$row['email'];
            return false;
        };
        self::assertSame('retry',$mail->dispatch($transport)['status']);
        $this->now+=61;
        // Change identity during the second claim. The worker must check the committed account again.
        $this->db->exec("CREATE TRIGGER pause_recipient AFTER UPDATE OF state ON sc_mail_jobs
            WHEN NEW.state='sending' BEGIN UPDATE other_accounts SET status='suspended'; END");
        self::assertSame('failed',$mail->dispatch($transport)['status']);
        self::assertSame(['a@example.test'],$sent);
        $notifications=0;
        $sink=static function() use (&$notifications): string {++$notifications;return 'sent';};
        self::assertSame('gone',$push->dispatch($sink));
        self::assertSame(0,$notifications);
        self::assertFalse($push->subscribed(1,self::subscription()['endpoint']));
        self::assertSame('idle',$mail->dispatch($transport)['status']);
        $this->expectException(DomainException::class);
        $push->subscribe(1,self::subscription());
    }

    public function testPushRejectsArbitraryHostsAndCredentials(): void
    {
        $push = new Push($this->db, fn () => $this->now);
        foreach (['http://fcm.googleapis.com/x','https://localhost/a','https://fcm.googleapis.com@x.test/a',
            'https://updates.push.services.mozilla.com:4444/w','https://notify.windows.com.x.test/b'] as $url) {
            try {
                $push->subscribe(1, ['endpoint'=>$url] + self::subscription());
                self::fail('Open endpoint.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('push.subscription', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $push->subscribe(1, ['keys'=>['p256dh'=>'x','auth'=>'x']] + self::subscription());
    }

    private static function subscription(): array
    {
        $encode = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        return ['endpoint'=>'https://fcm.googleapis.com/fcm/send/testing',
            'keys'=>['p256dh'=>$encode("\x04" . str_repeat('a',64)), 'auth'=>$encode(str_repeat('b',16))]];
    }
}
