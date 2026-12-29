<?php

declare(strict_types=1);

namespace Tests\Commerce;

use App\Core\Commerce\CommerceInquiryReply;
use App\Core\Commerce\Http\CommerceInquiryContactRenderer;
use PHPUnit\Framework\TestCase;

final class CommerceInquiryContactRendererTest extends TestCase
{
    public function testTheEditorAddressesOnlyTheOriginalSender(): void
    {
        $markup = CommerceInquiryContactRenderer::render(
            '/gestion/commerce/', 'id', 'a&b@example.test', '611 111 111', 'eu-ES', 'ES', 'opaque"token'
        );
        self::assertStringContainsString('action="/gestion/commerce/inquiries/reply"', $markup);
        self::assertStringContainsString('href="tel:+34611111111"', $markup);
        self::assertStringContainsString('href="https://wa.me/34611111111"', $markup);
        self::assertStringContainsString('rel="noopener noreferrer"', $markup);
        self::assertStringContainsString('a&amp;b@example.test', $markup);
        self::assertStringContainsString('name="csrf" value="opaque&quot;token"', $markup);
        self::assertStringContainsString('Zure kontsultaren erantzuna', $markup);
        self::assertStringNotContainsString('mailto:', $markup);
        self::assertDoesNotMatchRegularExpression('/name="(?:email|recipient|to|cc|bcc)"/i', $markup);
        self::assertMatchesRegularExpression('/name="operation" value="[a-f0-9-]{36}"/', $markup);
    }

    public function testUnavailableChannelsAreNotRendered(): void
    {
        $landline = CommerceInquiryContactRenderer::render(
            '/admin/commerce', 'id', 'ane@example.test', '943 000 002', 'eu', 'ES', null
        );
        self::assertStringContainsString('tel:+34943000002', $landline);
        self::assertStringNotContainsString('wa.me', $landline);
        self::assertStringNotContainsString('<form', $landline);
        self::assertStringNotContainsString('reply-queued', $landline);
        self::assertSame('', CommerceInquiryContactRenderer::render(
            '/admin/commerce', 'id', 'ane@example.test', '"><script>', 'eu', null, null
        ));
        $mail = CommerceInquiryContactRenderer::render(
            '/admin/commerce', 'id', 'ane@example.test', '', 'es', null, 'token'
        );
        self::assertStringContainsString('Responder por correo', $mail);
        self::assertStringNotContainsString('href=', $mail);
    }

    public function testRuntimeAndCatalogLocaleFormatsGiveIdenticalQueuePayloads(): void
    {
        $reply = new CommerceInquiryReply('Tema', 'Hola');
        self::assertSame($reply->payload('eu-ES'), $reply->payload('eu-es'));
        self::assertSame('eu-ES', json_decode($reply->payload('eu-es'), true, 512, JSON_THROW_ON_ERROR)['locale']);
    }
}
