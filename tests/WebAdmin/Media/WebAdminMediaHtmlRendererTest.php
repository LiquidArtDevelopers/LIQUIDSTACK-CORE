<?php

declare(strict_types=1);

namespace Tests\WebAdmin\Media;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Media\Http\WebAdminMediaHtmlRenderer;
use App\Core\WebAdmin\Media\MediaAssetPage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class WebAdminMediaHtmlRendererTest extends TestCase
{
    public function testIndexKeepsH1H2H3HierarchyAndEscapesAssetData(): void
    {
        $html = (new WebAdminMediaHtmlRenderer())->index(
            '/admin',
            'csrf-secret',
            new MediaAssetPage([[
                'public_id' => '12345678-1234-4234-8234-123456789abc',
                'label' => '<Portada & principal>',
                'alt' => 'Foto <de prueba>',
                'title' => 'Biblioteca & aula',
                'source_width' => 1600,
                'source_height' => 900,
                'created_at' => '2026-08-02T00:00:00+00:00',
                'thumbnail_width' => 480,
                'usage_status' => 'used',
                'variants' => [
                    ['width' => 480, 'height' => 270, 'bytes' => 12_345],
                    ['width' => 1600, 'height' => 900, 'bytes' => 180_000],
                ],
            ]], 1, false),
            true
        );

        self::assertStringContainsString('<dt>ALT</dt><dd>Foto &lt;de prueba&gt;</dd>', $html);
        self::assertStringContainsString('<dt>Título</dt><dd>Biblioteca &amp; aula</dd>', $html);
        self::assertSame(1, substr_count($html, '<h1'));
        self::assertSame(2, substr_count($html, '<h2'));
        self::assertSame(1, substr_count($html, '<h3'));
        self::assertMatchesRegularExpression(
            '/<h1[^>]*>.*?<section[^>]*><h2[^>]*>.*?<ul[^>]*>'
                . '.*?<li[^>]*><article>.*?<h3>/s',
            $html
        );
        self::assertStringContainsString(
            '<h3>&lt;Portada &amp; principal&gt;</h3>',
            $html
        );
        self::assertStringNotContainsString(
            '<h2>&lt;Portada &amp; principal&gt;</h2>',
            $html
        );
        self::assertStringContainsString('enctype="multipart/form-data"', $html);
        self::assertStringContainsString('href="#media-list-title"', $html);
        self::assertStringContainsString('id="media-list-title" tabindex="-1"', $html);
        self::assertStringContainsString(
            '<details class="webadminMedia__upload" data-webadmin-dialog>'
            . '<summary class="webadminAction webadminAction--primary">'
            . '<span aria-hidden="true">+</span>Subir una imagen</summary>'
            . '<div class="webadminMedia__uploadBody" data-webadmin-dialog-body>'
            . '<h2 id="media-upload-title">Subir una imagen</h2>',
            $html
        );
        self::assertSame(1, substr_count($html, 'data-webadmin-dialog>'));
        self::assertSame(1, substr_count($html, 'data-webadmin-media-upload>'));
        self::assertStringNotContainsString('ALT y title se asignan al utilizarla', $html);
        self::assertStringContainsString('Título de la imagen (opcional)', $html);
        self::assertStringContainsString('Texto alternativo (ALT, opcional)', $html);
        foreach (['alt', 'title'] as $name) {
            self::assertSame(1, substr_count($html, 'for="media-image-' . $name . '"'));
            self::assertMatchesRegularExpression(
                '/<input id="media-image-' . $name . '" name="' . $name
                . '" type="text" maxlength="500" aria-describedby="[^"]+">/',
                $html
            );
        }
        self::assertStringContainsString('</form></div></details></header>', $html);
        self::assertStringContainsString(
            '<details><summary class="webadminAction webadminAction--secondary webadminAction--compact">'
            . 'Detalles</summary><dl>',
            $html
        );
        self::assertStringContainsString('data-webadmin-media-filter hidden', $html);
        self::assertStringContainsString('Filtrar por etiqueta en esta p&aacute;gina', $html);
        self::assertStringContainsString('aria-controls="media-catalog"', $html);
        self::assertStringContainsString('id="media-catalog"', $html);
        self::assertStringContainsString('aria-atomic="true" data-webadmin-media-filter-status', $html);
        self::assertStringContainsString(
            'accept="image/jpeg,image/png,image/webp,image/avif"',
            $html
        );
        self::assertStringContainsString('JPEG, PNG, WebP o AVIF', $html);
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit" data-webadmin-media-submit>',
            $html
        );
        self::assertStringContainsString('Dimensiones disponibles', $html);
        self::assertStringContainsString('480 &times; 270 px', $html);
        self::assertStringContainsString('(12,1 KB)', $html);
        self::assertStringContainsString('Estado de uso', $html);
        self::assertStringContainsString(
            'webadminMedia__usage--used">Usada</span>',
            $html
        );
        self::assertStringContainsString(
            'el original temporal no se conservar&aacute;',
            $html
        );
        self::assertStringContainsString('value="csrf-secret"', $html);
        self::assertMatchesRegularExpression(
            '/name="idempotency_key" value="[0-9a-f-]{36}"/',
            $html
        );
        foreach ([
            'data-webadmin-media-upload',
            'data-webadmin-media-file',
            'data-webadmin-media-file-name',
            'Ning&uacute;n archivo seleccionado',
            'data-webadmin-media-submit',
            'data-webadmin-loader hidden aria-hidden="true"',
        ] as $contract) {
            self::assertStringContainsString($contract, $html);
        }
        self::assertStringNotContainsString(
            'Volver a la gesti&oacute;n web',
            $html
        );
    }

    public function testBasqueUploadUsesLocalizedLabelsAndSubmissionStatus(): void
    {
        $root = sys_get_temp_dir() . '/webadmin-upload-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem();
        try {
            $filesystem->dumpFile(
                $root . '/App/config/webadmin-brand.php',
                "<?php return ['panel_languages' => ['eu','es']];"
            );
            $locale = WebAdminUi::forProject($root, '/gestion', []);
            self::assertNotNull($locale);
            $renderer = new WebAdminMediaHtmlRenderer();
            $request = Request::fromInput(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/gestion/media']);
            $response = $locale($request, static fn () => new Response(200, $renderer->index(
                '/gestion', 'csrf-secret', new MediaAssetPage([], 1, false), true
            )));
            foreach ([
                'Igo irudi bat', 'Irudiaren izenburua (aukerakoa)', 'Ordezko testua (ALT, aukerakoa)',
                'Ez da fitxategirik hautatu', 'Prozesatu eta gorde', 'Prozesatzen eta gordetzen…',
            ] as $text) {
                self::assertStringContainsString($text, $response->body());
            }
            $success = $locale($request, static fn () => new Response(200, $renderer->updated('/gestion')));
            self::assertStringContainsString('Irudia gorde da', $success->body());
            self::assertStringContainsString('Itzuli liburutegira', $success->body());
        } finally {
            $filesystem->remove($root);
        }
    }

    public function testUploadFormIsOmittedWithoutUploadCapability(): void
    {
        $html = (new WebAdminMediaHtmlRenderer())->index(
            '/gestion',
            'csrf-secret',
            new MediaAssetPage([], 1, false),
            false
        );

        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('data-webadmin-dialog', $html);
        self::assertStringNotContainsString('csrf-secret', $html);
        self::assertStringContainsString('No hay im&aacute;genes', $html);
        self::assertStringNotContainsString('data-webadmin-media-filter', $html);
        self::assertStringNotContainsString('href="#media-list-title"', $html);
    }

    public function testAvifIsNotOfferedUntilItsSchemaMigrationIsReady(): void
    {
        $html = (new WebAdminMediaHtmlRenderer())->index(
            '/admin',
            'csrf-secret',
            new MediaAssetPage([], 1, false),
            true,
            null,
            false
        );

        self::assertStringContainsString(
            'accept="image/jpeg,image/png,image/webp"',
            $html
        );
        self::assertStringNotContainsString('image/avif', $html);
        self::assertStringContainsString('<details class="webadminMedia__upload" data-webadmin-dialog>', $html);
        self::assertStringContainsString(
            'entrada AVIF se habilitar&aacute;',
            $html
        );
    }

    public function testDeleteIsOfferedOnlyForACompleteUnusedProjection(): void
    {
        $version = str_repeat('a', 64);
        $items = [];
        foreach ([
            ['12345678-1234-4234-8234-123456789abc', 'unused', $version],
            ['22345678-1234-4234-8234-123456789abc', 'used', $version],
            ['32345678-1234-4234-8234-123456789abc', 'unknown', $version],
            ['42345678-1234-4234-8234-123456789abc', 'unused', null],
        ] as [$publicId, $usage, $deleteVersion]) {
            $items[] = [
                'public_id' => $publicId,
                'label' => 'Imagen ' . $usage,
                'source_width' => 1600,
                'source_height' => 900,
                'created_at' => '2026-08-02T00:00:00+00:00',
                'thumbnail_width' => 480,
                'usage_status' => $usage,
                'delete_version' => $deleteVersion,
                'variants' => [
                    ['width' => 480, 'height' => 270, 'bytes' => 12_345],
                ],
            ];
        }

        $html = (new WebAdminMediaHtmlRenderer())->index(
            '/admin',
            'csrf-secret',
            new MediaAssetPage($items, 1, false),
            false,
            null,
            true,
            true
        );

        self::assertSame(
            1,
            substr_count($html, 'data-webadmin-media-delete-form')
        );
        self::assertStringContainsString(
            'name="asset" value="12345678-1234-4234-8234-123456789abc"',
            $html
        );
        self::assertStringNotContainsString(
            'name="asset" value="22345678-1234-4234-8234-123456789abc"',
            $html
        );
        self::assertStringContainsString(
            'data-webadmin-media-delete-dialog',
            $html
        );
        self::assertStringContainsString(
            'class="webadminMedia__deleteDialogActions webadminActionGroup"',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--secondary" '
                . 'type="button" data-webadmin-media-delete-cancel>',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--danger" '
                . 'type="button" data-webadmin-media-delete-confirm>',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--danger '
                . 'webadminAction--compact" type="submit" '
                . 'data-webadmin-media-delete-open>',
            $html
        );
        self::assertStringContainsString('aria-labelledby="media-delete-title"', $html);
        self::assertStringContainsString('aria-live="polite" tabindex="-1"', $html);

        $withoutCapability = (new WebAdminMediaHtmlRenderer())->index(
            '/admin',
            'csrf-secret',
            new MediaAssetPage([$items[0]], 1, false),
            false
        );
        self::assertStringNotContainsString(
            'data-webadmin-media-delete-form',
            $withoutCapability
        );
        self::assertStringNotContainsString(
            'data-webadmin-media-delete-dialog',
            $withoutCapability
        );
        self::assertStringContainsString('data-webadmin-media-filter hidden', $withoutCapability);
        self::assertStringNotContainsString('href="#media-list-title"', $withoutCapability);
        self::assertStringNotContainsString('<form', $withoutCapability);

        $fragment = (new WebAdminMediaHtmlRenderer())->catalogRegionFragment(
            '/gestion', 'csrf-secret', new MediaAssetPage($items, 2, true), true
        );
        self::assertStringNotContainsString('data-webadmin-media-filter', $fragment);
        self::assertSame(2, substr_count($fragment, '<a class="webadminAction webadminAction--secondary webadminAction--compact" rel='));
        self::assertStringContainsString('rel="prev" href="/gestion/media?page=1"', $fragment);
        self::assertStringContainsString('rel="next" href="/gestion/media?page=3"', $fragment);
    }

    public function testMediaCompletionActionsReturnToTheConfiguredLibrary(): void
    {
        $renderer = new WebAdminMediaHtmlRenderer();
        foreach ([$renderer->updated('/gestion'), $renderer->deleted('/gestion')] as $html) {
            self::assertStringContainsString(
                '<a class="webadminAction webadminAction--secondary" href="/gestion/media">'
                . '<span aria-hidden="true">&larr;</span>Volver a la biblioteca</a>',
                $html
            );
        }
    }

    public function testPageFilterMatchesLabelsAndSurvivesCatalogReplacement(): void
    {
        $process = new Process([
            'node',
            __DIR__.'/fixtures/webadmin-media-library-harness.mjs',
            dirname(__DIR__, 3).'/modules/webadmin/published/assets/webadmin.js',
        ]);
        $process->run();
        if ($process->getExitCode() === 9009) {
            self::markTestSkipped('Node.js no está disponible.');
        }
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
    }
}
