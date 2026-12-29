<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Media\Http;

use App\Core\WebAdmin\Http\WebAdminPageDocumentRenderer;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Media\MediaAssetPage;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use App\Core\WebAdmin\Support\UuidGeneratorInterface;

final class WebAdminMediaHtmlRenderer
{
    private readonly WebAdminShellRenderer $shellRenderer;
    private readonly UuidGeneratorInterface $requestIds;

    public function __construct(
        ?WebAdminPageDocumentRenderer $documents = null,
        ?WebAdminShellRenderer $shellRenderer = null,
        ?UuidGeneratorInterface $requestIds = null
    ) {
        $this->shellRenderer = $shellRenderer
            ?? new WebAdminShellRenderer(
                $documents ?? new WebAdminPageDocumentRenderer()
            );
        $this->requestIds = $requestIds ?? new RandomUuidV4Generator();
    }

    public function index(
        string $basePath,
        string $csrf,
        MediaAssetPage $page,
        bool $canUpload,
        ?WebAdminShellContext $shell = null,
        bool $acceptAvifSource = true,
        bool $canDelete = false
    ): string {
        $catalogRegion = $this->catalogRegionFragment(
            $basePath,
            $csrf,
            $page,
            $canDelete
        );
        $heading = WebAdminUi::text('Biblioteca de medios', 'Media liburutegia');
        $uploadHeading = WebAdminUi::text('Subir una imagen', 'Igo irudi bat');
        $sourceFormats = $acceptAvifSource
            ? WebAdminUi::text('JPEG, PNG, WebP o AVIF.', 'JPEG, PNG, WebP edo AVIF.')
            : WebAdminUi::text('JPEG, PNG o WebP.', 'JPEG, PNG edo WebP.');
        $acceptedMimes = $acceptAvifSource
            ? 'image/jpeg,image/png,image/webp,image/avif'
            : 'image/jpeg,image/png,image/webp';
        $avifAvailability = $acceptAvifSource
            ? ''
            : WebAdminUi::text(
                ' La entrada AVIF se habilitar&aacute; al completar la actualizaci&oacute;n del esquema de medios.',
                ' Multimedia-liburutegia eguneratu ondoren, AVIF irudiak ere igo ahal izango dituzu.'
            );
        $hasImages = $page->items() !== [];
        $form = $canUpload
            ? '<details class="webadminMedia__upload" data-webadmin-dialog>'
                . '<summary class="webadminAction webadminAction--primary">'
                . '<span aria-hidden="true">+</span>' . $uploadHeading . '</summary>'
                . '<div class="webadminMedia__uploadBody" data-webadmin-dialog-body>'
                . '<h2 id="media-upload-title">' . $uploadHeading . '</h2>'
                . '<p id="media-upload-help">'
                . $sourceFormats . $avifAvailability . ' '
                . WebAdminUi::text(
                    'M&aacute;ximo 12 MiB, 12.000 px por lado y 40 megap&iacute;xeles. '
                    . 'Se convertir&aacute; a AVIF y el original temporal no se conservar&aacute;.',
                    'Gehienez 12 MiB, 12.000 px alde bakoitzean eta 40 megapixel. '
                    . 'Irudia AVIF formatuan gordeko da eta jatorrizko fitxategia ezabatuko da.'
                ) . '</p>'
                . '<form method="post" enctype="multipart/form-data" action="'
                . $this->path($basePath, '/media/upload')
                . '" aria-describedby="media-upload-help" '
                . 'data-webadmin-media-processing="' . WebAdminUi::text(
                    'Procesando y guardando…', 'Prozesatzen eta gordetzen…'
                ) . '" '
                . 'data-webadmin-media-upload>'
                . '<input type="hidden" name="csrf" value="'
                . $this->escape($csrf) . '"><input type="hidden" '
                . 'name="idempotency_key" value="'
                . $this->escape($this->requestIds->generateV4())
                . '"><div><label for="media-label">'
                . WebAdminUi::text('Etiqueta interna', 'Barneko etiketa')
                . '</label><input id="media-label" name="label" '
                . 'type="text" maxlength="120" required></div>'
                . '<div class="webadminMedia__fileField"><label '
                . 'for="media-image">' . WebAdminUi::text('Imagen', 'Irudia')
                . '</label><input id="media-image" '
                . 'name="image" type="file" accept="'
                . $acceptedMimes . '" required data-webadmin-media-file>'
                . '<output class="webadminMedia__fileName" '
                . 'data-webadmin-media-file-name aria-live="polite">'
                . WebAdminUi::text('Ning&uacute;n archivo seleccionado', 'Ez da fitxategirik hautatu')
                . '</output></div>'
                . '<p id="media-text-help">' . WebAdminUi::text(
                    'El título y el texto alternativo se guardan en la biblioteca. '
                    . 'Puedes adaptarlos en cada artículo.',
                    'Izenburua eta ordezko testua liburutegian gordeko dira. '
                    . 'Artikulu bakoitzean molda ditzakezu.'
                ) . '</p>'
                . '<div><label for="media-image-title">'
                . WebAdminUi::text('Título de la imagen (opcional)', 'Irudiaren izenburua (aukerakoa)')
                . '</label><input id="media-image-title" name="title" type="text" '
                . 'maxlength="500" aria-describedby="media-text-help"></div>'
                . '<div><label for="media-image-alt">'
                . WebAdminUi::text('Texto alternativo (ALT, opcional)', 'Ordezko testua (ALT, aukerakoa)')
                . '</label><input id="media-image-alt" name="alt" type="text" '
                . 'maxlength="500" aria-describedby="media-alt-help">'
                . '<small id="media-alt-help">' . WebAdminUi::text(
                    'Describe lo importante de la imagen para quien no pueda verla.',
                    'Azaldu irudiaren alderdi nagusiak ikusi ezin duenarentzat.'
                ) . '</small></div>'
                . '<button class="webadminAction webadminAction--primary" '
                . 'type="submit" data-webadmin-media-submit>'
                . '<span data-webadmin-media-submit-label>'
                . WebAdminUi::text('Procesar y guardar', 'Prozesatu eta gorde') . '</span>'
                . '<span class="webadminLoader webadminLoader--cube" '
                . 'data-webadmin-loader hidden aria-hidden="true">'
                . '<span class="webadminLoader__cube">'
                . '<span></span><span></span><span></span></span>'
                . '<span class="webadminLoader__text">'
                . WebAdminUi::text('Procesando', 'Prozesatzen') . '</span></span>'
                . '</button>'
                . '</form></div></details>'
            : '';
        $jump = $canUpload && $hasImages
            ? '<a class="webadminAction webadminAction--secondary webadminAction--compact" '
                . 'href="#media-list-title">' . WebAdminUi::text('Ir a las im&aacute;genes', 'Joan irudietara') . ' <span aria-hidden="true">&darr;</span></a>'
            : '';
        $filter = $hasImages
            ? '<div class="webadminMedia__filter" data-webadmin-media-filter hidden>'
                . '<label for="media-filter">' . WebAdminUi::text('Filtrar por etiqueta en esta p&aacute;gina', 'Iragazi orri honetako irudiak etiketaren arabera') . '</label>'
                . '<input type="search" id="media-filter" autocomplete="off" maxlength="120" '
                . 'aria-controls="media-catalog" data-webadmin-media-filter-input>'
                . '<button class="webadminAction webadminAction--secondary webadminAction--compact" '
                . 'type="button" data-webadmin-media-filter-clear disabled>' . WebAdminUi::text('Limpiar', 'Garbitu') . '</button>'
                . '<p role="status" aria-live="polite" aria-atomic="true" data-webadmin-media-filter-status></p>'
                . '</div>'
            : '';
        $deleteFeedback = $canDelete
            ? '<p class="webadminMedia__deleteFeedback" role="status" '
                . 'aria-live="polite" tabindex="-1" '
                . 'data-webadmin-media-delete-status></p>'
            : '';
        $deleteDialog = $canDelete
            ? '<dialog class="webadminMedia__deleteDialog" '
                . 'data-webadmin-media-delete-dialog '
                . 'aria-labelledby="media-delete-title" '
                . 'aria-describedby="media-delete-description">'
                . '<h2 id="media-delete-title">Enviar imagen a cuarentena</h2>'
                . '<p id="media-delete-description">La imagen dejar&aacute; de '
                . 'aparecer en la biblioteca, pero se conservar&aacute; de forma '
                . 'recuperable. Confirma que quieres continuar con '
                . '<strong data-webadmin-media-delete-label>esta imagen</strong>.</p>'
                . '<p class="webadminMedia__deleteFeedback" role="alert" '
                . 'aria-live="assertive" '
                . 'data-webadmin-media-delete-dialog-status></p>'
                . '<div class="webadminMedia__deleteDialogActions '
                . 'webadminActionGroup">'
                . '<button class="webadminAction webadminAction--secondary" '
                . 'type="button" data-webadmin-media-delete-cancel>'
                . 'Cancelar</button><button class="webadminAction '
                . 'webadminAction--danger" type="button" '
                . 'data-webadmin-media-delete-confirm>Confirmar</button>'
                . '</div></dialog>'
            : '';

        $shell ??= new WebAdminShellContext(
            basePath: $basePath,
            logoutCsrf: null,
            activePath: '/media'
        );

        return $this->shellRenderer->render(
            $heading,
            '<article class="webadminMedia" aria-labelledby="media-title"><header><h1 id="media-title">'
            . $heading . '</h1>' . $jump . $form . '</header>'
            . '<section aria-labelledby="media-list-title"><h2 id="media-list-title" tabindex="-1">'
            . WebAdminUi::text('Im&aacute;genes disponibles', 'Irudi erabilgarriak') . '</h2>' . $filter . $deleteFeedback
            . '<div id="media-catalog">' . $catalogRegion . '</div>'
            . '</section>' . $deleteDialog . '</article>',
            $shell
        );
    }

    public function catalogRegionFragment(
        string $basePath,
        string $csrf,
        MediaAssetPage $page,
        bool $canDelete
    ): string {
        $pagination = '';
        if ($page->page() > 1) {
            $pagination .= '<a class="webadminAction webadminAction--secondary webadminAction--compact" rel="prev" href="' . $this->path(
                $basePath,
                '/media?page=' . ($page->page() - 1)
            ) . '"><span aria-hidden="true">&larr;</span>' . WebAdminUi::text('Anterior', 'Aurrekoa') . '</a>';
        }
        if ($page->hasNext()) {
            $pagination .= '<a class="webadminAction webadminAction--secondary webadminAction--compact" rel="next" href="' . $this->path(
                $basePath,
                '/media?page=' . ($page->page() + 1)
            ) . '">' . WebAdminUi::text('Siguiente', 'Hurrengoa') . '<span aria-hidden="true">&rarr;</span></a>';
        }
        if ($pagination !== '') {
            $pagination = '<nav aria-label="Paginaci&oacute;n">'
                . $pagination . '</nav>';
        }

        return '<div data-webadmin-media-catalog-region>'
            . $this->catalogFragment($basePath, $csrf, $page, $canDelete)
            . $pagination . '</div>';
    }

    public function catalogFragment(
        string $basePath,
        string $csrf,
        MediaAssetPage $page,
        bool $canDelete
    ): string {
        $cards = '';
        foreach ($page->items() as $item) {
            $source = $this->path($basePath, '/media/file') . '?'
                . http_build_query([
                    'asset' => $item['public_id'],
                    'width' => (string) $item['thumbnail_width'],
                ], '', '&amp;', PHP_QUERY_RFC3986);
            $variantItems = '';
            foreach (($item['variants'] ?? []) as $variant) {
                $variantItems .= '<li>' . (int) $variant['width']
                    . ' &times; ' . (int) $variant['height'] . ' px '
                    . '<span>(' . $this->kilobytes((int) $variant['bytes'])
                    . ')</span></li>';
            }
            if ($variantItems === '') {
                $variantItems = '<li>Informaci&oacute;n no disponible</li>';
            }
            $usageStatus = (string) ($item['usage_status'] ?? 'unknown');
            [$usageLabel, $usageModifier] = $this->usagePresentation(
                $usageStatus
            );
            $deleteAction = '';
            $assetVersion = $item['delete_version'] ?? null;
            if (
                $canDelete
                && $usageStatus === 'unused'
                && is_string($assetVersion)
                && preg_match('/\A[0-9a-f]{64}\z/', $assetVersion) === 1
            ) {
                $deleteAction = '<form method="post" action="'
                    . $this->path($basePath, '/media/delete')
                    . '" data-webadmin-media-delete-form><input type="hidden" '
                    . 'name="csrf" value="' . $this->escape($csrf) . '">'
                    . '<input type="hidden" name="asset" value="'
                    . $this->escape((string) $item['public_id']) . '">'
                    . '<input type="hidden" name="asset_version" value="'
                    . $this->escape($assetVersion) . '"><input type="hidden" '
                    . 'name="idempotency_key" value="'
                    . $this->escape($this->requestIds->generateV4()) . '">'
                    . '<input type="hidden" name="page" value="'
                    . $page->page() . '"><button class="webadminAction '
                    . 'webadminAction--danger webadminAction--compact" '
                    . 'type="submit" '
                    . 'data-webadmin-media-delete-open>'
                    . WebAdminUi::text('Enviar a cuarentena', 'Bidali berrogeialdira') . '</button></form>';
            }
            $details = '';
            foreach (['title' => WebAdminUi::text('Título', 'Izenburua'), 'alt' => 'ALT'] as $name => $term) {
                if (($item[$name] ?? '') !== '') {
                    $details .= '<div><dt>' . $term . '</dt><dd>'
                        . $this->escape((string) $item[$name]) . '</dd></div>';
                }
            }
            $cards .= '<li data-webadmin-media-card data-media-public-id="'
                . $this->escape((string) $item['public_id'])
                . '"><article><img src="' . $source . '" alt="" '
                . 'loading="lazy" decoding="async"><h3>'
                . $this->escape((string) $item['label']) . '</h3>'
                . '<p><span class="webadminShell-visuallyHidden">' . WebAdminUi::text('Estado de uso', 'Erabilera') . ' </span>'
                . '<span class="webadminMedia__usage webadminMedia__usage--'
                . $usageModifier . '">' . $usageLabel . '</span></p>'
                . '<details><summary class="webadminAction webadminAction--secondary webadminAction--compact">'
                . WebAdminUi::text('Detalles', 'Xehetasunak') . '</summary><dl>' . $details
                . '<div><dt>' . WebAdminUi::text('Dimensiones de origen', 'Jatorrizko neurriak') . '</dt><dd>'
                . (int) $item['source_width'] . ' &times; '
                . (int) $item['source_height'] . ' px</dd></div>'
                . '<div><dt>' . WebAdminUi::text('Dimensiones disponibles', 'Neurri erabilgarriak') . '</dt><dd><ul>'
                . $variantItems . '</ul></dd></div>'
                . '<div><dt>' . WebAdminUi::text('Creada', 'Sorrera-data') . '</dt><dd><time datetime="'
                . $this->escape((string) $item['created_at']) . '">'
                . $this->escape(substr((string) $item['created_at'], 0, 10))
                . '</time></dd></div></dl>' . $deleteAction . '</details>'
                . '</article></li>';
        }
        if ($cards === '') {
            $cards = '<li data-webadmin-media-empty><p>No hay im&aacute;genes '
                . 'en la biblioteca.</p></li>';
        }

        return '<ul data-webadmin-media-catalog>' . $cards . '</ul>';
    }

    public function updated(
        string $basePath,
        ?WebAdminShellContext $shell = null
    ): string
    {
        $shell ??= new WebAdminShellContext(
            basePath: $basePath,
            logoutCsrf: null,
            activePath: '/media'
        );

        $heading = WebAdminUi::text('Imagen guardada', 'Irudia gorde da');
        return $this->shellRenderer->render(
            $heading,
            '<article class="webadminMedia" aria-labelledby="media-updated-title">'
            . '<h1 id="media-updated-title">' . $heading . '</h1>'
            . '<p role="status" aria-live="polite">' . WebAdminUi::text(
                'La imagen y sus variantes AVIF se han guardado correctamente.',
                'Irudia eta haren AVIF bertsioak ondo gorde dira.'
            ) . '</p>'
            . $this->backToLibrary($basePath) . '</article>',
            $shell
        );
    }

    public function deleted(
        string $basePath,
        ?WebAdminShellContext $shell = null
    ): string {
        $shell ??= new WebAdminShellContext(
            basePath: $basePath,
            logoutCsrf: null,
            activePath: '/media'
        );

        return $this->shellRenderer->render(
            'Imagen enviada a cuarentena',
            '<article class="webadminMedia" aria-labelledby="media-deleted-title">'
            . '<h1 id="media-deleted-title">Imagen enviada a cuarentena</h1>'
            . '<p role="status">La imagen se ha retirado de la biblioteca y '
            . 'permanece conservada para una recuperaci&oacute;n operativa.</p>'
            . $this->backToLibrary($basePath) . '</article>',
            $shell
        );
    }

    private function backToLibrary(string $basePath): string
    {
        return '<a class="webadminAction webadminAction--secondary" href="'
            . $this->path($basePath, '/media')
            . '"><span aria-hidden="true">&larr;</span>'
            . WebAdminUi::text('Volver a la biblioteca', 'Itzuli liburutegira') . '</a>';
    }

    private function path(string $basePath, string $suffix): string
    {
        return $this->escape(rtrim($basePath, '/') . $suffix);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }

    private function kilobytes(int $bytes): string
    {
        return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    }

    /** @return array{string, 'used'|'unused'|'unknown'} */
    private function usagePresentation(string $status): array
    {
        return match ($status) {
            'used' => [WebAdminUi::text('Usada', 'Erabilita'), 'used'],
            'unused' => [WebAdminUi::text('Sin usar', 'Erabili gabe'), 'unused'],
            default => [WebAdminUi::text('Estado no disponible', 'Egoera ezezaguna'), 'unknown'],
        };
    }
}
