<?php

declare(strict_types=1);

namespace Tests\Development;

use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Development\SharedProductionHttp;
use App\Core\Http\Request;
use PHPUnit\Framework\TestCase;

final class SharedProductionHttpTest extends TestCase
{
    private const LOCAL = [
        'LIQUIDSTACK_SHARED_PRODUCTION' => '1',
        'DEV_MODE' => '1',
        'RAIZ' => 'http://localhost:1311',
    ];
    private const ID = 'b273bbcc-b6ea-4141-bac7-123456789abc';
    private const PHOTO = '/es/photos/' . self::ID . '/900.avif';
    private const AVIF = "\x00\x00\x00\x1cftypavif\x00\x00\x00\x00avifmif1miaf";

    private function bridge(): SharedProductionHttp
    {
        return new SharedProductionHttp('https://shop.example.test', commerceAliases: ['/es/photos', '/eu/photos']);
    }

    public function testInvalidOriginsAreRejected(): void
    {
        foreach (['http://example.test', 'https://localhost', 'https://127.0.0.1', 'https://user@shop.example', 'https://shop.example/path'] as $bad) {
            try {
                new SharedProductionHttp($bad);
                self::fail('Unexpected origin');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private static function request(string $uri, string $method = 'GET'): Request
    {
        return Request::fromInput(
            ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri],
            ['token' => 'test'], [], ['session' => 'test'], ['Authorization' => 'Bearer test']
        );
    }

    private static function unexpectedRead(): never
    {
        self::fail('Esta petición no debe consultar el origen remoto.');
    }

    public function testTheThreeLocalSettingsAreRequired(): void
    {
        foreach ([
            [],
            ['LIQUIDSTACK_SHARED_PRODUCTION' => '0'] + self::LOCAL,
            ['DEV_MODE' => '0'] + self::LOCAL,
        ] as $environment) {
            foreach (['/admin', self::PHOTO] as $path) {
                self::assertNull($this->bridge()->response(
                    self::request($path), $environment, self::unexpectedRead(...)
                ));
            }
        }
    }

    public function testTheLauncherMayReserveAnotherPortWithoutReopeningALocalAdmin(): void
    {
        $request = self::request('/admin/media');
        $next = 'http://localhost:1312';
        $local = ['RAIZ' => $next, 'LIQUIDSTACK_DEV_APP_ORIGIN' => $next] + self::LOCAL;
        self::assertSame(302, $this->bridge()->response($request, $local, self::unexpectedRead(...))->status());
        foreach (['http://localhost:13110', 'https://shop.example.test', 'http://localhost:99999'] as $origin) {
            $env = ['RAIZ' => $origin] + self::LOCAL;
            self::assertSame(503, $this->bridge()->response($request, $env, self::unexpectedRead(...))->status());
            self::assertNull($this->bridge()->response(self::request(self::PHOTO), $env, self::unexpectedRead(...)));
        }
    }

    public function testAdminOnlyRedirectsSafeGetPathsWithoutQueryOrReferer(): void
    {
        foreach (['/admin', '/admin/', '/admin/commerce/products/' . self::ID] as $path) {
            $response = $this->bridge()->response(
                self::request($path . '?token=test'), self::LOCAL, self::unexpectedRead(...)
            );
            self::assertSame(302, $response->status());
            self::assertSame(['https://shop.example.test' . $path], $response->headerValues('Location'));
            self::assertSame(['no-store'], $response->headerValues('Cache-Control'));
            self::assertSame(['no-referrer'], $response->headerValues('Referrer-Policy'));
        }
        foreach (['/admin/../blog', '/admin//host', '/admin/%2fhost', '/admin/route%0afoo', '/admin/a@b'] as $path) {
            $response = $this->bridge()->response(
                self::request($path), self::LOCAL, self::unexpectedRead(...)
            );
            self::assertSame(404, $response->status());
            self::assertSame([], $response->headerValues('Location'));
        }
    }

    public function testUnsupportedMethodsAreBlockedLocally(): void
    {
        foreach (['/admin/login' => 'GET', self::PHOTO => 'GET, HEAD'] as $path => $allowed) {
            foreach (['POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'HEAD'] as $method) {
                if ($method === 'HEAD' && $path === self::PHOTO) {
                    continue;
                }
                $response = $this->bridge()->response(
                    self::request($path, $method), self::LOCAL, self::unexpectedRead(...)
                );
                self::assertSame(405, $response->status());
                self::assertSame([$allowed], $response->headerValues('Allow'));
                self::assertSame([], $response->headerValues('Location'));
            }
        }
    }

    private function accounts(?string $mode = null): AccountsConfig
    {
        return new AccountsConfig(publicPaths: [
            'es' => [
                'home' => '/es/cuenta', 'login' => '/es/cuenta/acceder', 'recover' => '/es/cuenta/recuperar',
                'reset' => '/es/cuenta/restablecer', 'documents' => '/es/cuenta/documentos',
                'communications' => '/es/cuenta/avisos',
            ],
            'eu' => [
                'home' => '/gunea/', 'login' => '/gunea/sartu/', 'recover' => '/gunea/berreskuratu/',
                'reset' => '/gunea/pasahitza/', 'documents' => '/gunea/agiriak/',
                'communications' => '/gunea/oharrak/',
            ],
        ], registrationMode: $mode);
    }

    public function testOnlyConfiguredAccountPagesNavigateAndNoCredentialsAreForwarded(): void
    {
        $accounts = $this->accounts();
        $register = ['/es/cuenta/registro', '/gunea/erregistroa/'];
        $bridge = new SharedProductionHttp('https://shop.example.test', accountRegistrationPaths: $register);
        $paths = $register;
        foreach ($accounts->locales() as $locale) {
            foreach (['home', 'login', 'recover', 'documents', 'communications'] as $name) {
                $paths[] = $accounts->publicPath($locale, $name);
            }
        }
        foreach ($paths as $path) {
            $request = self::request($path . '?token=test&return=//example.test#ignored');
            $response = $bridge->response($request, self::LOCAL, self::unexpectedRead(...), $accounts);
            self::assertSame(302, $response->status());
            self::assertSame(['https://shop.example.test' . $path], $response->headerValues('Location'));
            self::assertSame(['no-referrer'], $response->headerValues('Referrer-Policy'));
            self::assertSame(['no-store'], $response->headerValues('Cache-Control'));
            self::assertSame([], $response->headerValues('Set-Cookie'));
            self::assertSame([], $response->headerValues('Authorization'));
            self::assertSame('', $response->body());
            self::assertNull($bridge->response($request, self::LOCAL, self::unexpectedRead(...)));
            self::assertNull($bridge->response($request, [], self::unexpectedRead(...), $accounts));
            self::assertSame(503, $bridge->response($request, ['RAIZ' => 'https://other.example'] + self::LOCAL,
                self::unexpectedRead(...), $accounts)->status());
        }
        foreach (['/catalogue', '/es/cuenta/otra', '/gunea/sartu/unknown', '/gunea/sartu'] as $path) {
            self::assertNull($bridge->response(self::request($path), self::LOCAL, self::unexpectedRead(...), $accounts));
        }
    }

    public function testAccountActionsAndTokenLinksNeverRedirectOrReachTheRemoteReader(): void
    {
        $bridge = new SharedProductionHttp('https://shop.example.test',
            accountRegistrationPaths: ['/es/cuenta/registro'], accountRegistrationAction: '/cuenta/registro');
        $accounts = $this->accounts('invitation');
        $base = $accounts->backendPath();
        foreach ([
            '/es/cuenta/registro', '/cuenta/registro', '/es/cuenta/restablecer?token=private',
            '/gunea/pasahitza/', $base, $base . '/action?token=private', $base . '/file?id=private',
            $base . '/login', $base . '/logout', $base . '/password/change',
        ] as $path) {
            $response = $bridge->response(self::request($path), self::LOCAL, self::unexpectedRead(...), $accounts);
            self::assertSame(404, $response->status());
            self::assertSame([], $response->headerValues('Location'));
        }
        foreach (['/es/cuenta', '/es/cuenta/registro', '/cuenta/registro', $base . '/login', $base . '/context'] as $path) {
            foreach (['POST', 'HEAD', 'DELETE', 'PUT'] as $method) {
                $response = $bridge->response(self::request($path, $method), self::LOCAL, self::unexpectedRead(...), $accounts);
                self::assertSame(405, $response->status());
                self::assertSame([], $response->headerValues('Location'));
            }
        }
        $get = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/es/cuenta'];
        foreach ([
            Request::fromInput($get, body: 'private'),
            Request::fromInput($get, form: ['password' => 'private']),
            Request::fromServer($get + ['CONTENT_LENGTH' => '12']),
            Request::fromServer($get + ['HTTP_TRANSFER_ENCODING' => 'chunked']),
            self::request('https://other.example/es/cuenta'),
        ] as $request) {
            self::assertSame(404, $bridge->response($request, self::LOCAL, self::unexpectedRead(...), $accounts)->status());
        }
        $context = $bridge->response(self::request($base . '/context'), self::LOCAL, self::unexpectedRead(...), $accounts);
        self::assertSame(200, $context->status());
        self::assertSame('{"authenticated":false,"permissions":[]}', $context->body());
        self::assertSame([], $context->headerValues('Location'));
        self::assertSame([], $context->headerValues('Set-Cookie'));
    }

    public function testRegistrationCannotIntroduceAnExternalAddress(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SharedProductionHttp('https://shop.example.test', accountRegistrationPaths: ['//other.example/join']);
    }

    public function testOnlyPublicPhotoRoutesAreEligible(): void
    {
        foreach ([
            '/', '/es/blog', '/administracion', '/_liquidstack/commerce/basket/add',
            '/_liquidstack/blog-media/private/900.avif',
            '/_liquidstack/commerce/media/' . self::ID . '/0.avif',
            '/es/photos/' . self::ID . '/2561.avif',
            '/eu/photos/' . self::ID . '/900.jpg',
            '/es/photos/../900.avif', self::PHOTO . '/extra',
            '/administer' . self::PHOTO, 'https://example.invalid' . self::PHOTO,
        ] as $path) {
            self::assertNull($this->bridge()->response(
                self::request($path), self::LOCAL, self::unexpectedRead(...)
            ), $path);
        }
    }

    public function testOnlyTheAllowedUrlAndMethodReachTheReader(): void
    {
        $file = '/' . self::ID . '/900.avif';
        $eu = '/eu/photos' . $file;
        $blog = '/_liquidstack/blog-media' . $file;
        foreach ([
            self::PHOTO => self::PHOTO,
            $eu => $eu,
            $blog => $blog,
            '/_liquidstack/commerce/media' . $file => '/_liquidstack/commerce/media' . $file,
        ] as $path => $remote) {
            foreach (['GET', 'HEAD'] as $method) {
                $calls = [];
                $response = $this->bridge()->response(
                    self::request($path . '?token=test', $method), self::LOCAL,
                    static function (...$arguments) use (&$calls): array {
                        $calls[] = $arguments;
                        return [
                            'status' => 200, 'mime' => 'image/avif', 'length' => strlen(self::AVIF),
                            'body' => self::AVIF, 'Set-Cookie' => 'test', 'Location' => '/test',
                        ];
                    }
                );
                self::assertSame([['https://shop.example.test' . $remote, $method]], $calls);
                self::assertSame(200, $response->status());
                self::assertSame($method === 'GET' ? self::AVIF : '', $response->body());
                self::assertSame([(string) strlen(self::AVIF)], $response->headerValues('Content-Length'));
                self::assertSame(['image/avif'], $response->headerValues('Content-Type'));
                self::assertSame(['same-origin'], $response->headerValues('Cross-Origin-Resource-Policy'));
                self::assertSame(['nosniff'], $response->headerValues('X-Content-Type-Options'));
                self::assertSame([], $response->headerValues('Set-Cookie'));
                self::assertSame([], $response->headerValues('Location'));
            }
        }
    }

    public function testMissingImagesAndInvalidResponsesNeverLeakRemoteContent(): void
    {
        $valid = ['status' => 200, 'mime' => 'image/avif', 'length' => strlen(self::AVIF), 'body' => self::AVIF];
        foreach ([
            null, ['status' => 302], ['status' => 500], ['status' => 404], ['mime' => 'text/html'],
            ['length' => 12_582_913], ['length' => 0], ['length' => 4],
            ['length' => -1, 'body' => '<html>error</html>'],
        ] as $override) {
            $response = $this->bridge()->response(
                self::request(self::PHOTO), self::LOCAL,
                static fn (): ?array => $override === null ? null : $override + $valid
            );
            self::assertSame(($override['status'] ?? null) === 404 ? 404 : 502, $response->status());
            self::assertSame('', $response->body());
            self::assertSame(['no-store'], $response->headerValues('Cache-Control'));
            self::assertSame([], $response->headerValues('Location'));
        }
    }
}
