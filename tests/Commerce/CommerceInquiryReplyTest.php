<?php

declare(strict_types=1);

namespace Tests\Commerce;

use App\Core\Commerce\CommerceConflictException;
use App\Core\Commerce\CommerceException;
use App\Core\Commerce\CommerceInput;
use App\Core\Commerce\CommerceInquiryReply;
use App\Core\Commerce\CommerceValidationException;
use App\Core\Commerce\Http\CommerceAdminHttpRuntimeFactory;
use App\Core\Commerce\Http\CommerceAdminInquiryReplyRuntimeInterface;
use App\Core\Composer\CommerceMailDispatchCommandRuntimeFactory;
use App\Core\Database\PdoConnectionFactoryInterface;
use App\Core\Modules\Migrations\ConfiguredMigrationScopeFactory;
use App\Core\Modules\Migrations\MigrationApplyOptions;
use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\Migrations\MigrationRunner;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Mail\WebAdminMailMessage;
use App\Core\WebAdmin\Mail\WebAdminMailTransportInterface;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use App\Core\WebAdmin\Security\SecurityKey;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CommerceInquiryReplyTest extends TestCase
{
    private const INQUIRY = '11111111-1111-4111-8111-111111111111';
    private const OPERATION = '22222222-2222-4222-8222-222222222222';
    private const SUBJECT = 'Consulta de vehículos';
    private const BODY = "Kaixo & hola\n<prueba> 123";
    private PDO $db;
    private PdoConnectionFactoryInterface $connection;
    private string $root;
    private string $session;
    private string $csrf;
    private array $env;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ls-inquiry-replies-' . bin2hex(random_bytes(6));
        $fs = new Filesystem();
        $fs->dumpFile($this->root . '/composer.json', '{"require":{"liquidstack/commerce":"*"}}');
        $fs->dumpFile($this->root . '/App/config/langs.php', "<?php return ['es','eu'];");
        $fs->dumpFile($this->root . '/App/config/modules/commerce.php', '<?php return [];');
        $this->env = [
            'DEV_MODE' => '1', 'RAIZ' => 'http://127.0.0.1:3456',
            WebAdminConfig::DEVELOPMENT_PROJECT_ID_ENV => str_repeat('a', 24),
            WebAdminConfig::SECURITY_KEY_ENV => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            'LIQUIDSTACK_WEBADMIN_MAIL_TRANSPORT' => 'local_capture_smtp',
            'LIQUIDSTACK_WEBADMIN_SMTP_HOST' => '127.0.0.1',
            'LIQUIDSTACK_WEBADMIN_SMTP_PORT' => '1025',
            'LIQUIDSTACK_WEBADMIN_MAIL_FROM_ADDRESS' => 'sender@example.test',
            'LIQUIDSTACK_WEBADMIN_MAIL_FROM_NAME' => 'Commerce QA',
        ];
        $env = '';
        foreach ($this->env as $key => $value) {
            $env .= $key . '="' . $value . '"' . "\n";
        }
        $fs->dumpFile($this->root . '/.env', $env);
        $this->db = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA foreign_keys=ON');
        $this->connection = new class($this->db) implements PdoConnectionFactoryInterface {
            public function __construct(private readonly PDO $db) {}
            public function connect(): PDO { return $this->db; }
        };
        $registry = ModuleRegistry::forProject($this->root, dirname(__DIR__, 2));
        (new MigrationRunner())->apply(
            $this->db,
            MigrationCatalog::fromRegistry($registry),
            (new ConfiguredMigrationScopeFactory())->create($registry, $this->root),
            new MigrationApplyOptions(allowDestructive: true, backupConfirmed: true)
        );
        $this->seedSession();
        $this->db->prepare('INSERT INTO ls_commerce_inquiries
            (public_id, operation_id, payload_sha256, locale, contact_name, email, privacy_version)
            VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
                self::INQUIRY, CommerceInput::newUuid(), str_repeat('a', 64), 'eu', 'QA', 'one@example.test', 'qa',
            ]);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    private function seedSession(): void
    {
        $key = SecurityKey::fromBase64Url($this->env[WebAdminConfig::SECURITY_KEY_ENV]);
        $tokens = new SecureTokenGenerator();
        $this->session = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->csrf = $key->deriveToken('csrf.session', $this->session);
        $this->db->prepare("INSERT INTO ls_webadmin_users
            (public_id,email_canonical,status,auth_version,activated_at)
            VALUES (?, 'editor@example.test','active',1,datetime('now','-2 minutes')||'.000000')")->execute([CommerceInput::newUuid()]);
        $user = (int) $this->db->lastInsertId();
        $this->db->prepare("INSERT INTO ls_webadmin_credentials (user_id,password_hash,password_set_at)
            VALUES (?,?,datetime('now','-2 minutes')||'.000000')")->execute([$user, PasswordHasher::productive()->hash('Only a test password 1!')]);
        $this->db->prepare("INSERT INTO ls_webadmin_user_capabilities (user_id,capability_id)
            SELECT ?, id FROM ls_webadmin_capabilities WHERE code IN
            ('webadmin.access','commerce.inquiries.view','commerce.inquiries.manage')")->execute([$user]);
        $this->db->prepare("INSERT INTO ls_webadmin_sessions
            (public_id,user_id,session_type,token_hash,csrf_token_hash,auth_version,created_at,last_seen_at,
             idle_expires_at,absolute_expires_at) VALUES (?,?,'authenticated',?,?,1,
             datetime('now','-1 minute')||'.000000',datetime('now','-1 minute')||'.000000',
             datetime('now','+5 minutes')||'.000000',datetime('now','+60 minutes')||'.000000')")->execute([
                CommerceInput::newUuid(), $user, $tokens->hashForStorage($this->session), $tokens->hashForStorage($this->csrf),
            ]);
    }

    private function runtime(): CommerceAdminInquiryReplyRuntimeInterface
    {
        return (new CommerceAdminHttpRuntimeFactory(dirname(__DIR__, 2), fn() => $this->connection))->create(
            new ModuleRuntimeContext($this->root, $this->env),
            (new WebAdminConfigLoader())->load($this->root, $this->env)
        );
    }

    private function enqueue(string $operation = self::OPERATION, string $message = self::BODY): bool
    {
        return $this->runtime()->queueInquiryReply(
            self::INQUIRY, self::SUBJECT, $message, $operation, $this->session, $this->csrf
        );
    }

    private function capture(): WebAdminMailTransportInterface
    {
        return new class implements WebAdminMailTransportInterface {
            public array $messages = [];
            public bool $fail = false;
            public function send(WebAdminMailMessage $message): void
            {
                if ($this->fail) {
                    throw new \RuntimeException('Test failure');
                }
                $this->messages[] = $message;
            }
        };
    }

    private function worker(WebAdminMailTransportInterface $capture): \App\Core\Composer\CommerceMailDispatchCommandRuntimeInterface
    {
        return (new CommerceMailDispatchCommandRuntimeFactory(
            connectionFactoryResolver: fn() => $this->connection,
            transportResolver: static fn() => $capture
        ))->create($this->root, dirname(__DIR__, 2));
    }

    private function seedNotifications(int $count): void
    {
        $inquiry = $this->db->prepare('INSERT INTO ls_commerce_inquiries
            (public_id, operation_id, payload_sha256, locale, contact_name, email, privacy_version)
            VALUES (?, ?, ?, ?, ?, ?, ?)');
        $job = $this->db->prepare("INSERT INTO ls_commerce_inquiry_outbox
            (public_id, inquiry_id, audience, recipient_email, template_key, payload_json, available_at)
            VALUES (?, ?, 'requester', 'buyer@example.test', 'commerce.inquiry.requester', ?, '2020-01-01 00:00:00.000000')");
        for ($i = 0; $i < $count; $i++) {
            $id = CommerceInput::newUuid();
            $inquiry->execute([$id, CommerceInput::newUuid(), str_repeat('b', 64), 'es', 'QA', 'buyer@example.test', 'qa']);
            $payload = [
                'inquiry_public_id' => $id, 'locale' => 'es',
                'items' => [[
                    'product_public_id' => CommerceInput::newUuid(), 'sku' => null, 'requested_locale' => 'es',
                    'resolved_locale' => 'es', 'title' => 'Modelo', 'public_path' => '/commerce/furgonetas/modelo',
                    'cover_media_public_id' => null, 'quantity' => 1, 'unit_price_minor' => null,
                    'currency' => null, 'availability_status' => 'available',
                ]],
            ];
            $job->execute([CommerceInput::newUuid(), $this->db->lastInsertId(), json_encode($payload, JSON_THROW_ON_ERROR)]);
        }
    }

    public function testBusyQueuesAlternateAndTheRemainingQueueUsesEveryFreeSlot(): void
    {
        $this->seedNotifications(10);
        self::assertTrue($this->enqueue());
        self::assertTrue($this->enqueue(CommerceInput::newUuid()));
        $capture = $this->capture();
        $worker = $this->worker($capture);
        $report = $worker->dispatch(10);
        self::assertSame(10, $report->examined());
        self::assertSame(10, $report->sent());
        $recipient = static fn(WebAdminMailMessage $mail) => $mail->recipientEmail();
        self::assertSame(
            ['buyer@example.test', 'one@example.test', 'buyer@example.test', 'one@example.test'],
            array_map($recipient, array_slice($capture->messages, 0, 4))
        );
        self::assertSame(2, $worker->dispatch(10)->sent());
        for ($i = 0; $i < 3; $i++) {
            self::assertTrue($this->enqueue(CommerceInput::newUuid()));
        }
        self::assertSame(3, $worker->dispatch(3)->sent());
        self::assertSame(0, $worker->dispatch(10)->examined());
    }

    public function testIndependentSingleSlotWorkersChooseTheOldestReadyJobAcrossQueues(): void
    {
        $this->seedNotifications(2);
        self::assertTrue($this->enqueue());
        $this->db->exec("UPDATE ls_commerce_inquiry_reply_outbox SET available_at = '2019-01-01 00:00:00.000000'");
        self::assertTrue($this->enqueue(CommerceInput::newUuid()));
        $capture = $this->capture();
        self::assertSame(1, $this->worker($capture)->dispatch(1)->sent());
        self::assertSame('one@example.test', $capture->messages[0]->recipientEmail());
        self::assertSame(1, $this->worker($capture)->dispatch(1)->sent());
        self::assertSame('buyer@example.test', $capture->messages[1]->recipientEmail());
        self::assertSame(2, $this->worker($capture)->dispatch(2)->sent());
    }

    public function testReplayThenTwoSeparateRepliesUseTheSameWorkerAndOneRecipient(): void
    {
        self::assertTrue($this->runtime()->inquiryRepliesReady());
        self::assertTrue($this->enqueue());
        self::assertTrue($this->enqueue(message: str_replace("\n", "\r\n", self::BODY)));
        self::assertTrue($this->enqueue(CommerceInput::newUuid(), 'Segunda respuesta'));
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM ls_commerce_inquiry_reply_outbox')->fetchColumn());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM ls_commerce_inquiry_outbox')->fetchColumn());
        $capture = $this->capture();
        $worker = $this->worker($capture);
        self::assertSame(1, $worker->dispatch(1)->sent());
        self::assertCount(1, $capture->messages);
        $message = $capture->messages[0];
        self::assertSame('one@example.test', $message->recipientEmail());
        self::assertNull($message->replyTo());
        self::assertSame(self::SUBJECT, $message->subject());
        self::assertSame(self::BODY, $message->textBody());
        self::assertStringContainsString('lang="eu"', $message->htmlBody());
        self::assertStringContainsString('&lt;prueba&gt;', $message->htmlBody());
        self::assertStringNotContainsString('<prueba>', $message->htmlBody());
        self::assertSame(1, $worker->dispatch(10)->sent());
        self::assertTrue($this->enqueue());
        self::assertSame(0, $worker->dispatch(10)->examined());
        self::assertCount(2, $capture->messages);
        try {
            $this->enqueue(message: 'Changed');
            self::fail('Mismatching replay must fail.');
        } catch (CommerceConflictException $e) {
            self::assertSame(CommerceConflictException::IDEMPOTENCY_MISMATCH, $e->kind());
        }
    }

    public function testReplyToUsesOnlyTheWorkersConfiguredInquiryRecipient(): void
    {
        $path = $this->root . '/.env';
        $base = file_get_contents($path) . "MAIL_ADMIN=legacy@example.test\n";
        foreach ([
            '' => 'legacy@example.test',
            'LIQUIDSTACK_COMMERCE_INQUIRY_RECIPIENT=Shop@example.test' => 'shop@example.test',
            'LIQUIDSTACK_COMMERCE_INQUIRY_RECIPIENT=invalid' => null,
        ] as $setting => $expected) {
            self::assertTrue($this->enqueue(CommerceInput::newUuid(), 'Reply-To: input@example.test'));
            file_put_contents($path, $base . $setting . "\n");
            $capture = $this->capture();
            self::assertSame(1, $this->worker($capture)->dispatch(1)->sent());
            self::assertSame('one@example.test', $capture->messages[0]->recipientEmail());
            self::assertSame($expected, $capture->messages[0]->replyTo());
        }
    }

    public function testFailedTransportAndAddressChangesNeverRedirectDelivery(): void
    {
        self::assertTrue($this->enqueue());
        $capture = $this->capture();
        $capture->fail = true;
        $worker = $this->worker($capture);
        self::assertSame(1, $worker->dispatch(1)->retryScheduled());
        self::assertSame(0, $worker->dispatch(1)->examined());
        $capture->fail = false;
        $this->db->exec("UPDATE ls_commerce_inquiry_reply_outbox SET available_at = '2020-01-01 00:00:00.000000'");
        $this->db->exec("UPDATE ls_commerce_inquiries SET email = 'other@example.test'");
        self::assertSame(1, $worker->dispatch(1)->permanentlyFailed());
        self::assertSame([], $capture->messages);
    }

    public function testReplayingATerminalFailureReportsItWithoutRetryingTheSameOperation(): void
    {
        self::assertTrue($this->enqueue());
        $this->db->exec('UPDATE ls_commerce_inquiry_reply_outbox SET attempts = 4');
        $capture = $this->capture();
        $capture->fail = true;
        $worker = $this->worker($capture);
        self::assertSame(1, $worker->dispatch(1)->permanentlyFailed());
        foreach ([
            self::BODY => CommerceConflictException::REPLY_FAILED,
            'Other text' => CommerceConflictException::IDEMPOTENCY_MISMATCH,
        ] as $body => $kind) {
            try {
                $this->enqueue(message: $body);
                self::fail('Replay of a failed reply cannot be acknowledged.');
            } catch (CommerceConflictException $e) {
                self::assertSame($kind, $e->kind());
            }
        }
        self::assertSame(['failed'], $this->db->query('SELECT status FROM ls_commerce_inquiry_reply_outbox')->fetchAll(PDO::FETCH_COLUMN));
        $capture->fail = false;
        self::assertSame(0, $worker->dispatch(10)->examined());
        self::assertTrue($this->enqueue(CommerceInput::newUuid()));
        self::assertSame(1, $worker->dispatch(10)->sent());
    }

    public function testRechecksWebAdminAccessBothCommerceCapabilitiesAndCsrfAndRollsBackOnFailure(): void
    {
        $runtime = $this->runtime();
        self::assertFalse($runtime->queueInquiryReply(
            self::INQUIRY, self::SUBJECT, self::BODY, self::OPERATION, $this->session, 'invalid'
        ));
        foreach (['webadmin.access', 'commerce.inquiries.view', 'commerce.inquiries.manage'] as $permission) {
            $id = $this->db->query("SELECT id FROM ls_webadmin_capabilities WHERE code='$permission'")->fetchColumn();
            $this->db->exec("DELETE FROM ls_webadmin_user_capabilities WHERE capability_id=$id");
            self::assertFalse($runtime->queueInquiryReply(
                self::INQUIRY, self::SUBJECT, self::BODY, self::OPERATION, $this->session, $this->csrf
            ));
            self::assertFalse($this->db->inTransaction());
            $this->db->exec("INSERT INTO ls_webadmin_user_capabilities (user_id,capability_id) SELECT id,$id FROM ls_webadmin_users");
        }
        try {
            $runtime->queueInquiryReply(CommerceInput::newUuid(), self::SUBJECT, self::BODY, self::OPERATION, $this->session, $this->csrf);
            self::fail('Unknown inquiry must fail.');
        } catch (CommerceConflictException $e) {
            self::assertSame(CommerceConflictException::NOT_FOUND, $e->kind());
        }
        self::assertFalse($this->db->inTransaction());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM ls_commerce_inquiry_reply_outbox')->fetchColumn());
        self::assertTrue($this->enqueue());
        $this->db->exec('DELETE FROM ls_commerce_inquiries');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM ls_commerce_inquiry_reply_outbox')->fetchColumn());
    }

    public function testOptionalReplyStorageAndSmtpDoNotBlockTheExistingAdminOrWorker(): void
    {
        $env = $this->env;
        unset($this->env['LIQUIDSTACK_WEBADMIN_SMTP_HOST']);
        self::assertFalse($this->runtime()->inquiryRepliesReady());
        $this->env = $env;
        $this->db->exec('DROP TABLE ls_commerce_inquiry_reply_outbox');
        self::assertFalse($this->runtime()->inquiryRepliesReady());
        $this->db->exec("DELETE FROM ls_module_migrations WHERE migration_id='0004_commerce_inquiry_replies'");
        self::assertFalse($this->runtime()->inquiryRepliesReady());
        $this->seedNotifications(1);
        self::assertSame(1, $this->worker($this->capture())->dispatch(1)->sent());
        self::assertSame(0, $this->worker($this->capture())->dispatch(1)->examined());
        $this->expectException(CommerceException::class);
        $this->enqueue();
    }

    public function testRejectsHeaderInjectionAndOversizedText(): void
    {
        foreach ([
            ["Asunto\nBcc: other@example.test", 'x'], [str_repeat('á', 128), 'x'],
            [str_repeat('a', 181), 'x'], ['a', "\0bad"], ['a', ' '], ['a', str_repeat('a', 10001)],
        ] as [$subject, $body]) {
            try {
                new CommerceInquiryReply($subject, $body);
                self::fail('Invalid reply accepted.');
            } catch (CommerceValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
