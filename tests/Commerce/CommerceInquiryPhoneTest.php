<?php

declare(strict_types=1);

namespace Tests\Commerce;

use App\Core\Commerce\CommerceInquiryPhone;
use PHPUnit\Framework\TestCase;

final class CommerceInquiryPhoneTest extends TestCase
{
    public function testWhatsAppNeedsAnIdentifiableSpanishMobile(): void
    {
        foreach ([
            ['+34 600 111 222', null, '34600111222'],
            ['0034 (611) 111-222', null, '34611111222'],
            ['(+34) 711.111.222', 'FR', '34711111222'],
            ["+34\u{00a0}721\u{202f}111 222", null, '34721111222'],
            ['731 111 222', 'ES', '34731111222'],
            ['741111222', 'ES', '34741111222'],
        ] as [$phone, $region, $digits]) {
            self::assertSame(['tel' => '+' . $digits, 'whatsapp' => $digits],
                CommerceInquiryPhone::links($phone, $region), $phone);
        }
    }

    public function testOtherInternationalNumbersAndSpanishLandlinesOnlyAllowCalls(): void
    {
        foreach ([
            ['+34 943 111 222', '+34943111222'],
            ['844 111 222', '+34844111222'],
            ['0034 700 111 222', '+34700111222'],
            ['750 111 222', '+34750111222'],
            ['799 111 222', '+34799111222'],
            ['+33 6 11 22 33 44', '+33611223344'],
            ['0044 20 1234 5678', '+442012345678'],
        ] as [$phone, $tel]) {
            self::assertSame(['tel' => $tel, 'whatsapp' => null], CommerceInquiryPhone::links($phone, 'ES'), $phone);
        }
    }

    public function testNoGuessingNationalNumbersOrRewritingArbitraryInputAsLinks(): void
    {
        $none = ['tel' => null, 'whatsapp' => null];
        foreach ([null, 'es', 'FR'] as $region) {
            self::assertSame($none, CommerceInquiryPhone::links('600 111 222', $region));
        }
        foreach ([
            null, '', 'not specified', '112', '600 111 22', '600 111 2222', '34600111222',
            '+34 600 111 22', '+34 123 456 789', '+34 600 111 222 ext 123', '+34 600 111 222;ext=3',
            "600\n111222", "600\0 111222", '600111222/600333444', '+34+600111222', '+34 600111222#',
            'tel:+34600111222', 'javascript:123456789', '600 111 222" onclick="', '*31#600111222',
            '+0034600111222', '+33123456789123456',
        ] as $invalid) {
            self::assertSame($none, CommerceInquiryPhone::links($invalid, 'ES'), (string) $invalid);
        }
    }
}
