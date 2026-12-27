<?php

declare(strict_types=1);

use App\Core\Forms\ContactMessageForm;
use App\Core\Http\Request;
use PHPUnit\Framework\TestCase;

final class ContactMessageFormTest extends TestCase
{
    private const PATHS = ['eu' => '/eu/mezua', 'es' => '/es/mensaje', 'en' => '/en/message'];
    private const ORIGIN = 'https://example.test';
    private array $session = [];
    private array $deliveries = [];

    private function backend(?Closure $validate = null, bool $phone = false, string $id = 'contact'): ContactMessageForm
    {
        return new ContactMessageForm($id, self::ORIGIN, self::PATHS, function ($values, $locale) {
            $this->deliveries[] = [$values, $locale];
            return 'sent';
        }, $validate, $phone, maxAttempts: 1);
    }

    private function request(string $csrf, array $fields = [], array $headers = []): Request
    {
        return Request::fromInput(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/message'], form: $fields + [
            'locale' => 'eu', 'csrf' => $csrf, 'name' => ' Ane ', 'email' => 'ane@example.test',
            'message' => "A\r\nB", 'privacy' => '1', 'company_website' => '',
        ], headers: $headers + [
            'Origin' => self::ORIGIN, 'Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8',
            'Accept' => 'application/json', 'Sec-Fetch-Site' => 'same-origin',
        ]);
    }

    public function testNativeFallbackIsPrivateSingleUseAndTabScoped(): void
    {
        $form = $this->backend(phone: true);
        $csrf = $form->open($this->session, 'eu')['csrf'];
        $other = $form->open($this->session, 'eu')['csrf'];
        $request = $this->request($csrf, ['privacy' => '0', 'phone' => '+34 600 123 456'], ['Accept' => 'text/html']);
        $redirect = $form->submit($request, $this->session);
        self::assertSame(303, $redirect->status());
        self::assertSame('private, no-store', $redirect->headers()['Cache-Control']);
        $location = $redirect->headers()['Location'];
        self::assertMatchesRegularExpression('~^/eu/mezua\?receipt=[a-f0-9]{32}#contact$~D', $location);
        self::assertSame($location, $form->submit($request, $this->session)->headers()['Location']);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame('', $form->open($this->session, 'es', $query['receipt'])['status']);
        self::assertSame('', $form->open($this->session, 'eu')['status']);
        self::assertSame([], $this->deliveries);
        $native = $this->request($other, [], ['Accept' => 'text/html']);
        $ok = $form->submit($native, $this->session);
        self::assertNotSame($location, $ok->headers()['Location']);
        self::assertSame($ok->headers(), $form->submit($native, $this->session)->headers());
        self::assertCount(1, $this->deliveries);
        $invalid = $form->open($this->session, 'eu', $query['receipt']);
        self::assertSame(['privacy'], $invalid['errors']);
        self::assertSame('+34 600 123 456', $invalid['values']['phone']);
        self::assertSame("A\nB", $invalid['values']['message']);
        self::assertArrayNotHasKey('csrf', $invalid['values']);
        self::assertSame([], $form->open($this->session, 'eu', $query['receipt'])['values']);
        parse_str(parse_url($ok->headers()['Location'], PHP_URL_QUERY), $query);
        $sent = $form->open($this->session, 'eu', $query['receipt']);
        self::assertSame('sent', $sent['status']);
        self::assertSame([], $sent['values']);
    }

    public function testJsonValidatesBeforeHookAndDeliveryThenRotatesAndLimits(): void
    {
        $calls = [];
        $form = $this->backend(static function ($values, $locale) use (&$calls) {
            $calls[] = $locale;
            return $values['message'] === 'reject' ? ['message'] : [];
        }, true);
        $csrf = $form->open($this->session, 'eu')['csrf'];
        foreach ([
            [['name' => "\0", 'email' => 'a@', 'phone' => '123', 'message' => str_repeat('á', 2001), 'privacy' => ''],
                422, 'invalid', ['name', 'email', 'phone', 'message', 'privacy']],
            [['message' => 'reject'], 422, 'invalid', ['message']],
            [['phone' => ' '], 200, 'sent', []],
            [[], 429, 'limited', []],
        ] as [$fields, $code, $status, $errors]) {
            $response = $form->submit($this->request($csrf, $fields), $this->session);
            self::assertSame($code, $response->status());
            $result = json_decode($response->body(), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame(['status' => $status, 'errors' => $errors, 'csrf' => $result['csrf']], $result);
            self::assertNotSame($csrf, $result['csrf']);
            self::assertSame(409, $form->submit($this->request($csrf), $this->session)->status());
            $csrf = $result['csrf'];
        }
        self::assertGreaterThan(0, (int) $response->headers()['Retry-After']);
        self::assertSame(['eu', 'eu'], $calls);
        self::assertSame([[['name' => 'Ane', 'email' => 'ane@example.test', 'message' => "A\nB"], 'eu']], $this->deliveries);
    }

    public function testUntrustedEnvelopesWrongLocaleAndOtherFormsCannotDeliver(): void
    {
        $form = $this->backend();
        $csrf = $form->open($this->session, 'eu')['csrf'];
        foreach ([
            [['locale' => 'xx'], []], [['extra' => 'x'], []], [['company_website' => 'x'], []],
            [['phone' => '600123456'], []], [[], ['Origin' => 'https://invalid.test']],
            [[], ['Sec-Fetch-Site' => 'cross-site']], [[], ['Content-Type' => 'application/json']],
        ] as [$fields, $headers]) {
            $response = $form->submit($this->request($csrf, $fields, $headers), $this->session);
            self::assertSame(400, $response->status());
            self::assertNull(json_decode($response->body(), true)['csrf']);
        }
        self::assertSame(409, $form->submit($this->request($csrf, ['locale' => 'es']), $this->session)->status());
        self::assertSame(409, $this->backend(id: 'another')->submit($this->request($csrf), $this->session)->status());
        self::assertSame([], $this->deliveries);
        self::assertSame(200, $form->submit($this->request($csrf), $this->session)->status());
        self::assertCount(1, $this->deliveries);
    }

    public function testValidationAndDeliveryFailuresDoNotLeakOrRetry(): void
    {
        $form = $this->backend(static fn () => ['private-field']);
        $csrf = $form->open($this->session, 'eu')['csrf'];
        $response = $form->submit($this->request($csrf), $this->session);
        self::assertSame(503, $response->status());
        self::assertStringNotContainsString('private-field', $response->body());
        self::assertSame([], $this->deliveries);
        $form = new ContactMessageForm('contact', self::ORIGIN, self::PATHS, static fn () => throw new RuntimeException('private'));
        $request = $this->request($form->open($this->session, 'eu')['csrf']);
        $result = $form->submit($request, $this->session);
        self::assertSame(502, $result->status());
        self::assertStringNotContainsString('private', $result->body());
        self::assertSame(409, $form->submit($request, $this->session)->status());
    }

    public function testOptInSeedPreparesLocalizedPlainTextWithoutEchoingTheMessageInReceipt(): void
    {
        $factory = require dirname(__DIR__, 2) . '/stubs/App/app/_moduleContactMessage01.php';
        foreach (['es' => 'Teléfono', 'eu' => 'Telefonoa', 'en' => 'Phone'] as $locale => $label) {
            $sent = [];
            $form = $factory('form-' . $locale, self::ORIGIN, self::PATHS,
                static function ($drafts, $address, $language) use (&$sent) {
                    $sent = [$drafts, $address, $language];
                    return 'sent';
                }, phone: true);
            self::assertSame([], $sent);
            $csrf = $form->open($this->session, $locale)['csrf'];
            $response = $form->submit($this->request($csrf, [
                'locale' => $locale, 'phone' => '600123456', 'message' => 'private text',
            ]), $this->session);
            self::assertSame(200, $response->status());
            [$drafts, $address, $language] = $sent;
            self::assertSame($locale, $language);
            self::assertSame('ane@example.test', $address);
            self::assertStringContainsString($label . "\n600123456", $drafts['notification']['text']);
            self::assertStringContainsString('private text', $drafts['notification']['text']);
            self::assertStringNotContainsString('private text', $drafts['receipt']['text']);
        }
    }

    public function testExternalRedirectsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ContactMessageForm('contact', self::ORIGIN, ['es' => '//example.org/x'], static fn () => 'sent');
    }
}
