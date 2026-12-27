<?php

declare(strict_types=1);

use App\Core\Accounts\Domain\ResetMessage;
use App\Core\Mail\AccountEmail;
use App\Core\Mail\TransactionalEmail;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;

final class TransactionalEmailTest extends TestCase
{
    public function testMimeHasOneInlineLogoAndAlternativeTextWithoutNetwork(): void
    {
        $message = AccountEmail::webAdmin(
            'editor@example.test',
            'eu-ES',
            'Proiektua',
            'https://example.test/activate?token=sample',
            true
        );
        $mailer = new PHPMailer(true);
        $mailer->isSMTP();
        $mailer->isHTML();
        $mailer->CharSet = 'utf-8';
        $mailer->setFrom('sender@example.test');
        $mailer->addAddress($message->recipientEmail());
        $mailer->Subject = $message->subject();
        $mailer->Body = $message->htmlBody();
        $mailer->AltBody = $message->textBody();
        TransactionalEmail::embedLogo($mailer);
        self::assertTrue($mailer->preSend());
        $mime = $mailer->getSentMIMEMessage();
        self::assertStringContainsString('multipart/alternative', $mime);
        self::assertStringContainsString('multipart/related', $mime);
        self::assertStringContainsString('Content-Type: text/plain', $mime);
        self::assertStringContainsString('Content-Type: text/html', $mime);
        self::assertSame(1, substr_count($mime, 'Content-Type: image/png'));
        self::assertStringContainsString('Content-Disposition: inline', $mime);
        self::assertSame(1, preg_match('/src="cid:([^"]+)"/', $mailer->Body, $match));
        self::assertStringContainsString('Content-ID: <' . $match[1] . '>', $mime);
        self::assertStringContainsString('lang="eu"', $mailer->Body);
        self::assertStringContainsString('Sortu pasahitza', $mailer->Body);
        self::assertStringNotContainsString('src="http', $mailer->Body);
    }

    public function testTextAndLabelsAreEscapedWithoutLinkifyingUserInput(): void
    {
        $html = TransactionalEmail::fromText(
            'xx', 'Uno & Dos', '<b>Title</b>', "A\n<img src=x> https://example.test"
        );
        self::assertStringContainsString('lang="es"', $html);
        self::assertStringContainsString('Uno &amp; Dos', $html);
        self::assertStringContainsString('&lt;b&gt;Title&lt;/b&gt;', $html);
        self::assertStringContainsString("A<br>\n&lt;img src=x&gt;", $html);
        self::assertStringNotContainsString('<a ', $html);
        self::assertSame(1, substr_count($html, '<img '));
    }

    public function testNonWebAndUntrustedCleartextActionsAreRejected(): void
    {
        foreach (['javascript:void(0)', '//example.test', 'http://example.test', 'https://a:b@example.test',
            'https://example.test/ bad', 'https://example.test\\@example.test'] as $url) {
            try {
                TransactionalEmail::render('es', 'Example', 'Title', 'Intro', '', 'Action', $url);
                self::fail('Unsafe action accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringNotContainsString($url, $exception->getMessage());
            }
        }
    }

    public function testAccountsPreservePurposeDeadlineAndOneLinkPerPart(): void
    {
        foreach ([
            ['es', false, true, 'Confirmar mi correo'],
            ['en-US', true, false, 'Create my password'],
            ['eu', false, false, 'Sortu pasahitz berria'],
        ] as [$locale, $invitation, $registration, $label]) {
            $message = AccountEmail::create(
                new ResetMessage(
                    'user@example.test', 'User', 'test-token', new DateTimeImmutable('2026-01-02T10:00:00Z'),
                    $locale, $invitation
                ),
                'Project',
                'https://example.test/access?token=test-token&x=1',
                $registration,
                new DateTimeZone('Europe/Madrid')
            );
            self::assertStringContainsString('>' . $label . '</a>', $message->htmlBody());
            self::assertStringContainsString('test-token&amp;x=1', $message->htmlBody());
            self::assertStringContainsString('test-token&x=1', $message->textBody());
            foreach ([$message->textBody(), $message->htmlBody()] as $body) {
                self::assertSame(1, substr_count($body, 'test-token'));
                self::assertStringContainsString('11:00 CET', $body);
            }
        }
    }
}
