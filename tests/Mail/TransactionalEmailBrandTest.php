<?php

declare(strict_types=1);

use App\Core\Accounts\Domain\ResetMessage;
use App\Core\Mail\AccountEmail;
use App\Core\Mail\TransactionalEmail;
use App\Core\Support\Paths;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;

final class TransactionalEmailBrandTest extends TestCase
{
    private string $original;
    private string $root;

    protected function setUp(): void
    {
        $this->original = Paths::projectRoot();
        $this->root = sys_get_temp_dir() . '/ls-mail-' . bin2hex(random_bytes(12));
        mkdir($this->root . '/App/config', 0700, true);
        mkdir($this->root . '/public/assets/mail', 0700, true);
        copy(dirname(__DIR__, 2) . '/src/Core/Mail/liquid-art-developers.png',
            $this->root . '/public/assets/mail/mark.png');
        Paths::setProjectRoot($this->root);
    }

    protected function tearDown(): void
    {
        Paths::setProjectRoot($this->original);
        foreach (['/App/config/transactional-email.php', '/public/assets/mail/mark.png'] as $name) {
            if (is_file($this->root . $name)) {
                unlink($this->root . $name);
            }
        }
        foreach (['/App/config', '/App', '/public/assets/mail', '/public/assets', '/public', ''] as $directory) {
            rmdir($this->root . $directory);
        }
    }

    private function configure(string $file = 'mark.png', int $width = 64): void
    {
        $options = ['logo' => $file, 'alt' => 'A & B', 'width' => $width];
        file_put_contents($this->root . '/App/config/transactional-email.php',
            '<?php return ' . var_export($options, true) . ';');
    }

    public function testTwoInlineImagesAndOneActionInBothIdentityFlows(): void
    {
        $this->configure();
        $email = 'example@example.test';
        $url = 'https://example.test/activation?token=sample-only';
        $student = new ResetMessage($email, 'User', 'sample-only', new DateTimeImmutable('+1 hour'), 'en');
        foreach ([
            AccountEmail::create($student, 'Example', $url, true),
            AccountEmail::create($student, 'Example', $url),
            AccountEmail::webAdmin($email, 'es', 'Example', $url, true),
            AccountEmail::webAdmin($email, 'eu', 'Example', $url, false),
        ] as $message) {
            $mailer = new PHPMailer(true);
            $mailer->isSMTP();
            $mailer->isHTML();
            $mailer->CharSet = 'utf-8';
            $mailer->setFrom('sender@example.test');
            $mailer->addAddress($email);
            $mailer->Subject = $message->subject();
            $mailer->Body = $message->htmlBody();
            $mailer->AltBody = $message->textBody();
            TransactionalEmail::embedLogo($mailer);
            self::assertTrue($mailer->preSend());
            $mime = $mailer->getSentMIMEMessage();
            self::assertSame(2, substr_count($mime, 'Content-Type: image/png'));
            self::assertSame(2, substr_count($mime, 'Content-Disposition: inline'));
            self::assertSame(2, preg_match_all('/src="cid:([^"]+)"/', $mailer->Body, $matches));
            self::assertCount(2, array_unique($matches[1]));
            foreach ($matches[1] as $cid) {
                self::assertStringContainsString('Content-ID: <' . $cid . '>', $mime);
            }
            self::assertStringContainsString('alt="A &amp; B" width="64" height="64"', $mailer->Body);
            self::assertStringContainsString('max-width:600px', $mailer->Body);
            self::assertStringContainsString('v:roundrect', $mailer->Body);
            self::assertStringContainsString('border-radius:26px', $mailer->Body);
            self::assertStringContainsString('line-height:52px;text-align:center', $mailer->Body);
            self::assertStringNotContainsString('src="http', $mailer->Body);
            self::assertSame(1, substr_count($mailer->Body, $url));
            self::assertSame(1, substr_count($mailer->AltBody, $url));
        }
    }

    public function testProjectLogoWithoutAnActionAndSafeFallbacks(): void
    {
        $render = static fn(): string => TransactionalEmail::fromText('es', 'A & B', 'Subject', 'Message');
        $default = $render();
        self::assertSame(1, substr_count($default, 'src="cid:'));
        $this->configure();
        self::assertSame(2, substr_count($render(), 'src="cid:'));
        self::assertStringNotContainsString('<a ', $render());
        foreach (['../mark.png', 'https://example.test/mark.png', 'mark.svg', 'missing.png'] as $file) {
            $this->configure($file);
            self::assertSame($default, $render());
        }
        $this->configure('mark.png', 500);
        self::assertSame($default, $render());
        $this->configure();
        file_put_contents($this->root . '/public/assets/mail/mark.png', 'invalid');
        self::assertSame($default, $render());
    }
}
