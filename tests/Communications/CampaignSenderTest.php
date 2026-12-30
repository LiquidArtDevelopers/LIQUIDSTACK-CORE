<?php

declare(strict_types=1);

namespace Tests\Communications;

use App\Core\Communications\CampaignSender;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Mail\WebAdminMailConfiguration as Mail;
use App\Core\WebAdmin\Mail\WebAdminMailConfigurationLoader;
use App\Core\WebAdmin\Security\SecurityKey;
use DomainException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CampaignSenderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/campaign-sender-' . bin2hex(random_bytes(12));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private static function local(): array
    {
        return [
            'RAIZ' => 'http://127.0.0.1:1329', 'DEV_MODE' => 'true',
            Mail::TRANSPORT_ENV => Mail::TRANSPORT_LOCAL_CAPTURE_SMTP,
            Mail::SMTP_HOST_ENV => '127.0.0.1', Mail::SMTP_PORT_ENV => '1027',
            Mail::FROM_ADDRESS_ENV => 'panel@example.test', Mail::FROM_NAME_ENV => 'Panel',
        ];
    }

    private static function smtp(): array
    {
        return [
            'RAIZ' => 'https://school.example.test', 'DEV_MODE' => 'false',
            'MAIL_HOST' => 'smtp.example.test', 'MAIL_PORT' => '587',
            'MAIL_USERNAME' => 'panel@example.test', 'MAIL_FROM_NAME' => 'Panel',
            'MAIL_PASSWORD' => bin2hex(random_bytes(20)),
            'LIQUIDSTACK_WEBADMIN_SECURITY_KEY' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            CampaignSender::KEY_ENV => base64_encode(random_bytes(32)),
            CampaignSender::HOSTS_ENV => 'other.example.test, extra.example.test',
        ];
    }

    private static function identity(): array
    {
        return [
            'id' => 'default', 'name' => 'Eskolako berriak', 'from' => 'NEWS@example.test',
            'reply' => 'families@example.test',
        ];
    }

    private static function account(): array
    {
        return self::identity() + [
            'host' => 'extra.example.test', 'port' => '465', 'encryption' => 'smtps',
            'username' => 'news@example.test', 'password' => bin2hex(random_bytes(20)),
        ];
    }

    private static function denied(callable $fn): string
    {
        try {
            $fn();
            self::fail('Expected a safe refusal.');
        } catch (DomainException $error) {
            self::assertNotSame('', $error->getMessage());
            return $error->getMessage();
        }
    }

    public function testLocalIdentityNeverChangesOrAuthenticatesMailpit(): void
    {
        $env = self::local();
        $sender = new CampaignSender($this->dir, $env);
        $initial = $sender->current();
        self::assertSame([
            'id' => 'default', 'name' => 'Panel', 'from' => 'panel@example.test', 'reply' => '',
            'signature' => '',
            'host' => '127.0.0.1', 'port' => 1027, 'encryption' => 'none', 'username' => '', 'local' => true,
        ], $initial);
        self::assertFileDoesNotExist($this->dir . '/' . CampaignSender::FILENAME);
        $sender->save(self::identity());
        $snapshot = (new CampaignSender($this->dir, $env))->snapshot();
        $current = $snapshot['profile'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $current['id']);
        self::assertSame('families@example.test', $current['reply']);
        $mail = $snapshot['configuration'];
        self::assertTrue($mail->isLocalCaptureSmtp());
        self::assertFalse($mail->usesSmtpAuthentication());
        self::assertSame('', $mail->smtpPassword());
        self::assertSame('127.0.0.1', $mail->smtpHost());
        self::assertSame(1027, $mail->smtpPort());
        self::assertSame('news@example.test', $mail->fromAddress());
        self::assertSame('Eskolako berriak', $mail->fromName());
        foreach (array_diff_key(self::account(), self::identity()) as $key => $value) {
            self::denied(fn() => $sender->save(['id' => $current['id'], $key => $value] + self::identity()));
        }
        self::assertSame($current, $sender->current());
        $sender->reset($current['id']);
        self::assertSame($initial, $sender->current());
    }

    public function testConcurrentEditsAndStaleResetDoNotOverwrite(): void
    {
        $one = new CampaignSender($this->dir, self::local());
        $two = new CampaignSender($this->dir, self::local());
        $one->save(self::identity());
        self::denied(fn() => $two->save(self::identity()));
        $old = $two->current()['id'];
        $one->save(['id' => $old, 'name' => 'Changed', 'from' => 'news@example.test']);
        self::denied(fn() => $two->reset($old));
        self::denied(fn() => $two->save(['id' => $old] + self::identity()));
        self::assertNotSame($old, $two->current()['id']);
        self::assertSame('Changed', $two->current()['name']);
        self::assertSame('', $two->current()['reply']);
    }

    public function testOriginalAccountIsInheritedAndNeverPersisted(): void
    {
        $env = self::smtp();
        unset($env[CampaignSender::KEY_ENV]);
        $sender = new CampaignSender($this->dir, $env);
        $profile = $sender->current();
        self::assertFalse($profile['local']);
        self::assertSame('starttls', $profile['encryption']);
        self::assertSame('panel@example.test', $profile['from']);
        $sender->save(self::identity() + $profile);
        self::assertSame('news@example.test', $sender->configuration()->fromAddress());
        self::assertSame($env['MAIL_PASSWORD'], $sender->configuration()->smtpPassword());
        $raw = file_get_contents($this->dir . '/' . CampaignSender::FILENAME);
        self::assertStringNotContainsString($env['MAIL_PASSWORD'], $raw);
        self::assertStringNotContainsString($env['MAIL_USERNAME'], $raw);
        $env['MAIL_PASSWORD'] = bin2hex(random_bytes(20));
        $new = new CampaignSender($this->dir, $env);
        self::assertSame($env['MAIL_PASSWORD'], $new->configuration()->smtpPassword());
        self::assertSame('panel@example.test', (new WebAdminMailConfigurationLoader())->load($env)->fromAddress());
        $env['LIQUIDSTACK_WEBADMIN_SECURITY_KEY'] = self::smtp()['LIQUIDSTACK_WEBADMIN_SECURITY_KEY'];
        self::denied(fn() => (new CampaignSender($this->dir, $env))->current());
    }

    public function testSignatureIsOptionalPlainTextAndPersistsAcrossEdits(): void
    {
        $sender = new CampaignSender($this->dir, self::local());
        $signature = "Eskerrik asko, <Eskola>\r\nBihar arte!\n\n" . str_repeat('ñ', 900);
        $sender->save(['signature' => $signature] + self::identity());
        $profile = (new CampaignSender($this->dir, self::local()))->current();
        self::assertSame(str_replace("\r\n", "\n", $signature), $profile['signature']);
        $sender->save(['id' => $profile['id']] + self::identity());
        self::assertSame($profile['signature'], $sender->current()['signature']);
        $exact = str_repeat('🙂', 1000);
        $sender->save(['id' => $sender->current()['id'], 'signature' => $exact] + self::identity());
        $id = $sender->current()['id'];
        foreach ([$exact . 'a', str_repeat('á', 1001), "ab\tcd", "\x00", "\u{0085}", [], null, "\xff"] as $invalid) {
            self::denied(fn() => $sender->save(['id' => $id, 'signature' => $invalid] + self::identity()));
            self::assertSame($exact, $sender->current()['signature']);
        }
        $sender->save(['id' => $id, 'signature' => ''] + self::identity());
        self::assertSame('', $sender->current()['signature']);
    }

    public function testManagedKeyAllowsEncryptedAccountAndInvalidatesItOnProjectChanges(): void
    {
        $env = self::smtp();
        unset($env[CampaignSender::KEY_ENV]);
        $env[CampaignSender::HOSTS_ENV] = [' EXTRA.Example.Test ', 'other.example.test'];
        $input = ['signature' => "Ondo izan\nEskola"] + self::account();
        $sender = new CampaignSender($this->dir, $env, static fn(): bool => true);
        $sender->save($input);
        $fresh = new CampaignSender($this->dir, $env);
        self::assertSame($input['password'], $fresh->configuration()->smtpPassword());
        self::assertSame($input['signature'], $fresh->current()['signature']);
        $raw = file_get_contents($this->dir . '/' . CampaignSender::FILENAME);
        self::assertSame('C', $raw[0]);
        foreach ([$input['password'], $env['MAIL_PASSWORD'], $env['LIQUIDSTACK_WEBADMIN_SECURITY_KEY'],
            $input['signature'], $input['username']] as $private) {
            self::assertStringNotContainsString($private, $raw);
        }
        foreach ([
            ['LIQUIDSTACK_WEBADMIN_SECURITY_KEY' => self::smtp()['LIQUIDSTACK_WEBADMIN_SECURITY_KEY']],
            [CampaignSender::KEY_ENV => base64_encode(random_bytes(32))], [CampaignSender::KEY_ENV => ''],
            ['RAIZ' => 'https://other.example.test'], ['MAIL_HOST' => 'moved.example.test'],
            ['MAIL_USERNAME' => 'another@example.test'], ['MAIL_PASSWORD' => bin2hex(random_bytes(20))],
            ['MAIL_PORT' => '465'], [CampaignSender::HOSTS_ENV => ['other.example.test']],
        ] as $change) {
            self::denied(fn() => (new CampaignSender($this->dir, $change + $env))->configuration());
        }
        self::assertSame($input['password'], $fresh->configuration()->smtpPassword());
    }

    public function testInvalidDedicatedKeyDoesNotPermitImplicitDowngradeOrContactSmtp(): void
    {
        $env = self::smtp();
        $calls = 0;
        $probe = static function () use (&$calls): bool {
            ++$calls;
            return true;
        };
        foreach (['', null, [], 'invalid', base64_encode(random_bytes(31)), $env[CampaignSender::KEY_ENV] . "\n"] as $key) {
            $sender = new CampaignSender($this->dir, [CampaignSender::KEY_ENV => $key] + $env, $probe);
            self::denied(fn() => $sender->save(self::account()));
            self::assertSame('default', $sender->current()['id']);
        }
        unset($env[CampaignSender::KEY_ENV], $env['LIQUIDSTACK_WEBADMIN_SECURITY_KEY']);
        $sender = new CampaignSender($this->dir, $env, $probe);
        self::denied(fn() => $sender->save(self::account()));
        self::assertSame(0, $calls);
    }

    public function testOriginalSignedProfileOpensWithBlankSignature(): void
    {
        $env = self::smtp();
        $sender = new CampaignSender($this->dir, $env);
        $profile = ['id' => bin2hex(random_bytes(16))] + self::identity();
        $json = json_encode($profile, JSON_THROW_ON_ERROR);
        $context = 'liquidstack/communications/sender/v1|' . $env['RAIZ'] . '|smtp';
        $key = SecurityKey::fromBase64Url($env['LIQUIDSTACK_WEBADMIN_SECURITY_KEY'])
            ->deriveToken('communications.sender', $context);
        $raw = 'I' . hash_hmac('sha256', $context . $json, $key, true) . $json;
        $path = $this->dir . '/' . CampaignSender::FILENAME;
        file_put_contents($path, $raw);
        self::assertSame($profile['id'], $sender->current()['id']);
        self::assertSame('', $sender->current()['signature']);
        self::assertSame($env['MAIL_PASSWORD'], $sender->configuration()->smtpPassword());
        self::assertSame($raw, file_get_contents($path));
    }

    public function testAnExistingDedicatedProfileOpensAndUpgradesOnSave(): void
    {
        $env = self::smtp();
        $sender = new CampaignSender($this->dir, $env);
        $account = self::account();
        $legacy = ['id' => bin2hex(random_bytes(16)), 'name' => 'Eskola', 'from' => 'news@example.test', 'reply' => '',
            'smtp' => ['host' => $account['host'], 'port' => 465, 'encryption' => 'smtps',
                'username' => $account['username'], 'password' => $account['password']]];
        $nonce = random_bytes(12);
        $cipher = openssl_encrypt(json_encode($legacy, JSON_THROW_ON_ERROR), 'aes-256-gcm',
            base64_decode($env[CampaignSender::KEY_ENV]), OPENSSL_RAW_DATA, $nonce, $tag,
            'liquidstack/communications/sender/v1|' . $env['RAIZ'] . '|smtp');
        $path = $this->dir . '/' . CampaignSender::FILENAME;
        $old = 'S' . $nonce . $tag . $cipher;
        file_put_contents($path, $old);
        self::assertSame($account['password'], $sender->configuration()->smtpPassword());
        self::assertSame('', $sender->current()['signature']);
        self::assertSame($old, file_get_contents($path));
        $without = $env;
        unset($without[CampaignSender::KEY_ENV]);
        self::denied(fn() => (new CampaignSender($this->dir, $without))->configuration());
        $sender->save(['signature' => 'Agur!'] + $sender->current());
        self::assertSame('C', file_get_contents($path)[0]);
        self::assertSame($account['password'], $sender->configuration()->smtpPassword());
        self::assertSame('Agur!', $sender->current()['signature']);
        self::denied(fn() => (new CampaignSender($this->dir, ['MAIL_HOST' => 'moved.example.test'] + $env))->configuration());
    }

    public function testDedicatedAccountIsEncryptedAndOnlyReusedForTheSameEndpoint(): void
    {
        $env = self::smtp();
        $sender = new CampaignSender($this->dir, $env, static fn(Mail $mail): bool => $mail->smtpEncryption() === 'smtps');
        $input = self::account();
        $sender->save($input);
        $another = new CampaignSender($this->dir, $env);
        $current = $another->current();
        self::assertArrayNotHasKey('password', $current);
        self::assertSame($input['host'], $another->configuration()->smtpHost());
        self::assertSame(465, $another->configuration()->smtpPort());
        self::assertSame('smtps', $another->configuration()->smtpEncryption());
        self::assertSame($input['password'], $another->configuration()->smtpPassword());
        $raw = file_get_contents($this->dir . '/' . CampaignSender::FILENAME);
        foreach ([$input['password'], $env['MAIL_PASSWORD'], $env[CampaignSender::KEY_ENV]] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $raw);
            self::assertStringNotContainsString($sensitive, json_encode($current, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString($sensitive, print_r($sender, true));
        }
        foreach ([['host' => 'other.example.test'], ['username' => 'other'], ['port' => 587, 'encryption' => 'starttls']] as $fields) {
            self::denied(fn() => $another->save($fields + $current));
        }
        $another->save(['name' => 'Albisteak', 'password' => ''] + $current);
        self::assertSame($input['password'], $sender->configuration()->smtpPassword());
        self::assertSame('Albisteak', $sender->configuration()->fromName());
        $sender->reset($sender->current()['id']);
        self::assertSame($env['MAIL_PASSWORD'], $sender->configuration()->smtpPassword());
    }

    public function testUntrustedHostsCredentialsAndHeaderInjectionAreRefused(): void
    {
        $env = self::smtp();
        $sender = new CampaignSender($this->dir, $env, static fn(Mail $mail): bool => $mail->smtpEncryption() === 'starttls');
        $input = self::account();
        foreach ([
            ['name' => "Injected\r\nCc: other@example.test"], ['name' => str_repeat('A', 121)],
            ['from' => 'bad address'], ['reply' => "ok@example.test\n"], ['reply' => ['x']],
            ['host' => 'smtp.example.test.evil.test'], ['host' => '127.0.0.1'], ['host' => 'localhost'],
            ['host' => 'smtp.example.test;extra.example.test'], ['host' => 'tls://smtp.example.test'],
            ['port' => 25], ['port' => 587], ['port' => '465x'], ['encryption' => 'none'],
            ['username' => []], ['password' => "bad\npass"], ['password' => ''], ['password' => []],
        ] as $fields) {
            $error = self::denied(fn() => $sender->save($fields + $input));
            self::assertStringNotContainsString($input['password'], $error);
            self::assertStringNotContainsString('@', $error);
            self::assertSame('default', $sender->current()['id']);
        }
        $sender->save(['host' => 'SMTP.EXAMPLE.TEST', 'port' => 587, 'encryption' => 'starttls'] + $input);
        self::assertSame('smtp.example.test', $sender->configuration()->smtpHost());
    }

    public function testChangedKeyOriginTransportOrHostPolicyFailsClosed(): void
    {
        $env = self::smtp();
        $sender = new CampaignSender($this->dir, $env, static fn(): bool => true);
        $sender->save(self::account());
        foreach ([
            [CampaignSender::KEY_ENV => self::smtp()[CampaignSender::KEY_ENV]],
            [CampaignSender::KEY_ENV => ''], [CampaignSender::HOSTS_ENV => ''],
            ['RAIZ' => 'https://other.example.test'], self::local(),
        ] as $change) {
            self::denied(fn() => (new CampaignSender($this->dir, $change + $env))->configuration());
        }
        self::assertSame('extra.example.test', $sender->configuration()->smtpHost());
    }

    public function testTamperingIsDetectedForIdentityAndCredentials(): void
    {
        $path = $this->dir . '/' . CampaignSender::FILENAME;
        foreach ([[self::local(), self::identity()], [self::smtp(), self::account()]] as [$env, $input]) {
            $sender = new CampaignSender($this->dir, $env, static fn(): bool => true);
            $sender->save($input);
            $id = $sender->current()['id'];
            $raw = file_get_contents($path);
            $raw[7] = chr(ord($raw[7]) ^ 1);
            file_put_contents($path, $raw);
            self::denied(fn() => $sender->current());
            self::denied(fn() => $sender->configuration());
            self::denied(fn() => $sender->reset($id));
            unlink($path);
        }
    }

    public function testOnlyCredentialReplacementChecksTheSecureAccountBeforeSaving(): void
    {
        $env = self::smtp();
        $calls = [];
        $probe = static function (Mail $mail) use (&$calls): bool {
            $calls[] = [$mail->smtpHost(), $mail->smtpPort(), $mail->smtpEncryption(), $mail->usesSmtpAuthentication()];
            return count($calls) === 1;
        };
        $local = new CampaignSender($this->dir, self::local(), $probe);
        $local->save(self::identity());
        $local->reset($local->current()['id']);
        $sender = new CampaignSender($this->dir, $env, $probe);
        $sender->save(self::identity() + $sender->current());
        self::assertSame([], $calls);
        $account = self::account();
        $sender->save(['id' => $sender->current()['id']] + $account);
        $sender->save(['name' => 'Erredakzioa', 'reply' => '', 'password' => ''] + $sender->current());
        $current = $sender->current();
        self::assertSame([['extra.example.test', 465, 'smtps', true]], $calls);
        self::denied(fn() => $sender->save(['password' => 'synthetic replacement'] + $current));
        self::assertCount(2, $calls);
        self::assertSame($current, $sender->current());
        self::assertSame($account['password'], $sender->configuration()->smtpPassword());
    }

    public function testProbeBudgetSurvivesNewRequestsAndSMTPFailuresAreRedacted(): void
    {
        $env = self::smtp();
        $calls = 0;
        $probe = static function (Mail $mail) use (&$calls): bool {
            ++$calls;
            throw new \RuntimeException('SMTP diagnostic ' . $mail->smtpPassword());
        };
        $input = self::account();
        for ($i = 0; $i < 6; $i++) {
            $sender = new CampaignSender($this->dir, $env, $probe);
            $message = self::denied(fn() => $sender->save($input));
            self::assertStringNotContainsString($input['password'], $message);
            self::assertStringNotContainsString('diagnostic', $message);
            self::assertSame('default', $sender->current()['id']);
        }
        self::assertCount(5, json_decode(file_get_contents($this->dir . '/' . CampaignSender::FILENAME . '.attempts'), true));
        self::assertSame(5, $calls);
        self::assertStringContainsString('cinco', $message);
        file_put_contents($this->dir . '/' . CampaignSender::FILENAME . '.attempts', json_encode([time() - 601]));
        self::denied(fn() => $sender->save($input));
        self::assertSame(6, $calls);
    }

    public function testNativeProbeDeclinesReservedTestHostBeforeDns(): void
    {
        $sender = new CampaignSender($this->dir, self::smtp());
        self::assertStringContainsString('acceso seguro', self::denied(fn() => $sender->save(self::account())));
        self::assertSame('default', $sender->current()['id']);
    }

    public function testLocalizedFormErrorsRespectThePanelLanguage(): void
    {
        $sender = new CampaignSender($this->dir, self::local());
        $invalid = static fn() => $sender->save(['id' => 'default']);
        self::assertStringContainsString('Revisa', self::denied($invalid));
        (new Filesystem())->dumpFile($this->dir . '/App/config/webadmin-brand.php',
            "<?php return ['panel_languages' => ['eu', 'es']];");
        $middleware = WebAdminUi::forProject($this->dir, '/admin', []);
        $request = Request::fromInput(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/communications']);
        $middleware($request, static function () use ($invalid): Response {
            self::assertStringContainsString('Berrikusi', self::denied($invalid));
            return new Response(200, '');
        });
        self::assertStringContainsString('Revisa', self::denied($invalid));
    }
}
