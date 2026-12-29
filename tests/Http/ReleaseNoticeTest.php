<?php

declare(strict_types=1);

use App\Core\Http\ReleaseNotice;
use App\Core\Http\Request;
use App\Core\Http\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ReleaseNoticeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/release-notice-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/public/.vite', 0700, true);
        mkdir($this->root . '/App/config', 0700, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    private function notice(string $id = 'deployment-a'): ReleaseNotice
    {
        return new ReleaseNotice($this->root, ['LIQUIDSTACK_RELEASE_ID' => $id]);
    }

    private function request(string $name = 'check.js', string $method = 'GET'): Request
    {
        return Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/_liquidstack/release/' . $name]);
    }

    public function testSameOriginProbeIsReadOnlyAndNeverEchoesTheReleaseId(): void
    {
        $notice = $this->notice();
        $check = $notice->asset($this->request());
        self::assertSame(200, $check->status());
        $version = $check->headerValues('X-LiquidStack-Release')[0];
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $version);
        self::assertStringContainsString('lsCurrent="' . $version . '"', $check->body());
        self::assertStringNotContainsString('deployment-a', $check->body());
        self::assertStringContainsString('no-store', $check->headerValues('Cache-Control')[0]);
        self::assertSame([], $check->headerValues('Set-Cookie'));
        self::assertSame(['same-origin'], $check->headerValues('Cross-Origin-Resource-Policy'));
        self::assertSame('', $notice->asset($this->request('check.js', 'HEAD'))->body());
        self::assertNull($notice->asset($this->request('check.js', 'POST')));
        self::assertNull($notice->asset($this->request('index.php')));
        self::assertNull($notice->asset($this->request('../config.php')));
        foreach (['notice.js', 'notice.css'] as $name) {
            $asset = $notice->asset($this->request($name));
            self::assertSame(200, $asset->status());
            self::assertNotEmpty($asset->body());
        }
    }

    public function testPageKeepsSessionHeadersAndNonceAndDistinguishesPublicAndPrivate(): void
    {
        $body = '<html lang="eu"><head><title>Test</title></head><body>content</body></html>';
        $headers = ['Content-Type'=>'text/html; charset=UTF-8', 'Cache-Control'=>'private, no-store',
            'Content-Security-Policy'=>"default-src 'self'; script-src 'nonce-abc123' 'strict-dynamic' 'self'",
            'Set-Cookie'=>['first=X', 'second=Y']];
        $notice = $this->notice();
        $page = $notice->page(new Response(200, $body, $headers));
        self::assertSame($headers['Set-Cookie'], $page->headerValues('Set-Cookie'));
        self::assertSame([$headers['Content-Security-Policy']], $page->headerValues('Content-Security-Policy'));
        self::assertSame(['private, no-store'], $page->headerValues('Cache-Control'));
        self::assertStringContainsString('nonce="abc123"', $page->body());
        $version = $notice->asset($this->request())->headerValues('X-LiquidStack-Release')[0];
        self::assertStringContainsString('notice.js?v=' . $version, $page->body());
        self::assertStringContainsString('notice.css?v=' . $version, $page->body());
        self::assertStringContainsString('data-ls-release="' . $version . '"', $page->body());
        self::assertStringNotContainsString('data-ls-manual', $page->body());
        self::assertSame($page, $notice->page($page));
        self::assertStringContainsString('data-ls-manual', $notice->page(new Response(200, $body,
            $headers + ['X-Robots-Tag' => 'noindex, nofollow']))->body());
        self::assertStringContainsString('data-ls-manual', $notice->page(new Response(200,
            str_replace('</head>', '<meta name="robots" content="noindex"></head>', $body), $headers))->body());
    }

    public function testDefaultLanguageFollowsSiteSettingsIndependentOfThePage(): void
    {
        $view = new Response(200, '<html lang="fr"><head></head><body></body></html>', ['Content-Type'=>'text/html']);
        $render = fn(array $env) => (new ReleaseNotice($this->root, $env + ['LIQUIDSTACK_RELEASE_ID'=>'a']))->page($view)->body();
        self::assertStringContainsString('data-ls-default-lang="es"', $render([]));
        file_put_contents($this->root . '/App/config/langs.php', '<?php return ["eu", "es"];');
        self::assertStringContainsString('data-ls-default-lang="eu"', $render([]));
        self::assertStringContainsString('data-ls-default-lang="en"', $render(['LANG_DEFAULT'=>'EN_GB']));
        self::assertStringContainsString('data-ls-default-lang="fr"', $render(['LANG_DEFAULT'=>'fr-FR']));
        self::assertStringNotContainsString('onclick', $render(['LANG_DEFAULT'=>'fr" onclick="boom']));
    }

    public function testDoesNotRewritePartialsStreamsErrorsOrNonHtml(): void
    {
        $body = '<html><head></head><body>...</body></html>';
        $headers = ['Content-Type'=>'text/html'];
        foreach ([new Response(404, $body, $headers), new Response(200, '<p>Part</p>', $headers),
            new Response(200, $body, ['Content-Type'=>'application/pdf']),
            new Response(200, $body, $headers + ['Content-Disposition'=>'attachment']),
            new Response(200, $body, $headers + ['Content-Length'=>(string) strlen($body)]),
            new Response(200, $body, $headers + ['ETag'=>'"fixed"'])] as $response) {
            self::assertSame($response, $this->notice()->page($response));
        }
    }

    public function testReleaseDirectoryOrMarkerTracksOnlyTheActivatedWorkflowRun(): void
    {
        self::assertSame(['Thu, 01 Jan 1970 00:00:00 GMT'], $this->notice()->asset($this->request())->headerValues('Expires'));
        $revision = fn(string $root) => (new ReleaseNotice($root, []))->asset($this->request())
            ->headerValues('X-LiquidStack-Release')[0];
        $first = str_repeat('a', 40) . '-12345-1';
        $next = str_repeat('b', 40) . '-12345-2';
        $dir = $this->root . '/releases/' . $first;
        mkdir($dir, 0700, true);
        file_put_contents($this->root . '/.release', $first . "\n");
        self::assertSame(substr(hash('sha256', $first), 0, 16), $revision($dir));
        self::assertSame($revision($dir), $revision($this->root));
        file_put_contents($this->root . '/.release', $next);
        self::assertNotSame($revision($dir), $revision($this->root));
        file_put_contents($dir . '/.release', $next);
        self::assertSame(substr(hash('sha256', $first), 0, 16), $revision($dir));
    }

    public function testManifestFallbackHonorsThePublicRoot(): void
    {
        $revision = fn() => (new ReleaseNotice($this->root, ['DOCUMENT_ROOT'=>$this->root . '/www']))
            ->asset($this->request())->headerValues('X-LiquidStack-Release')[0];
        mkdir($this->root . '/www/.vite', 0700, true);
        $file = $this->root . '/www/.vite/manifest.json';
        file_put_contents($file, '{}');
        $initial = $revision();
        file_put_contents($file, '{"v":1}');
        self::assertNotSame($initial, $revision());
    }

    public function testChangesOnlyWhenDeploymentChangesAndPausesDuringPromotion(): void
    {
        $id = fn(string $release) => $this->notice($release)->asset($this->request())->headerValues('X-LiquidStack-Release')[0];
        $initial = $id('a');
        self::assertSame($initial, $id('a'));
        self::assertNotSame($initial, $id('b'));
        file_put_contents($this->root . '/public/.vite/manifest.json', '{}');
        self::assertSame($initial, $id('a'));
        $file = $this->root . '/App/config/deployment-revision.php';
        file_put_contents($file, '<?php return null;');
        self::assertSame(204, $this->notice()->asset($this->request())->status());
        file_put_contents($file, '<?php return "ready";');
        self::assertSame($id('a'), $id('b'));
    }
}
