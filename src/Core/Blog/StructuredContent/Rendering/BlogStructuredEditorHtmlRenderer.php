<?php

declare(strict_types=1);

namespace App\Core\Blog\StructuredContent\Rendering;

use App\Core\Blog\BlogDraft;
use App\Core\Blog\BlogPostVariant;
use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Blog\Http\BlogLocaleHtmlRenderer;
use App\Core\Blog\StructuredContent\Document\BlogDocument;
use App\Core\Blog\StructuredContent\Document\BlogDocumentCodec;
use App\Core\Blog\StructuredContent\Document\BlogHeadingLevelPolicy;
use App\Core\Blog\StructuredContent\Document\BlogDocumentTemplateRegistry;
use App\Core\Blog\StructuredContent\Document\BlogDocumentTextProjector;
use App\Core\Blog\StructuredContent\Editing\BlogStructuredDraft;
use App\Core\Blog\StructuredContent\Editing\BlogEditorTechnicalLimitCatalog;
use App\Core\Blog\StructuredContent\Presentation\BlogHeadingPresetCatalog;
use App\Core\Blog\StructuredContent\Presentation\BlogH1ModuleCatalog;
use App\Core\Blog\StructuredContent\Presentation\BlogHeaderSelection;
use App\Core\Blog\StructuredContent\Presentation\BlogHeroCatalog;
use App\Core\Blog\Seo\BlogSeoAnalysis;
use App\Core\Blog\Tags\BlogTagService;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminContextHelp;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellContextFactory;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Media\MediaPickerReference;
use App\Core\WebAdmin\Media\Http\WebAdminMediaPickerHtmlRenderer;
use InvalidArgumentException;

/** Private, dependency-free presentation for the structured Blog editor. */
final class BlogStructuredEditorHtmlRenderer
{
    public const STYLESHEET_PATH = '/assets/modules/blog/blog-admin.css';
    public const SCRIPT_PATH = '/assets/modules/blog/blog-editor.js';
    public const MAX_MEDIA_OPTIONS = 248;
    public const MAX_CATEGORY_OPTIONS = 100;
    public const MAX_TAG_OPTIONS = BlogTagService::MAX_TAGS_PER_VARIANT;
    public const MAX_REVISION_SUMMARIES = 100;

    private static function blockLabels(): array
    {
        return [
            'paragraph' => WebAdminUi::text('Texto', 'Testua'),
            'heading' => WebAdminUi::text('Encabezado', 'Goiburua'),
            'list' => WebAdminUi::text('Lista', 'Zerrenda'),
            'callout' => WebAdminUi::text('Destacado', 'Nabarmendua'),
            'link' => WebAdminUi::text('Enlace independiente', 'Esteka independentea'),
            'image' => WebAdminUi::text('Imagen', 'Irudia'),
            'video' => WebAdminUi::text('V&iacute;deo de YouTube', 'YouTubeko bideoa'),
            'embed' => 'HTML',
            'cta' => WebAdminUi::text('Bot&oacute;n', 'Botoia'),
        ];
    }

    private readonly WebAdminShellRenderer $shellRenderer;
    private readonly BlogHeadingPresetCatalog $headingPresetCatalog;
    private readonly BlogEditorTechnicalLimitCatalog $technicalLimits;
    private readonly BlogHeadingLevelPolicy $headingLevelPolicy;
    private readonly BlogHeroCatalog $heroCatalog;
    private readonly BlogH1ModuleCatalog $h1ModuleCatalog;
    private readonly WebAdminMediaPickerHtmlRenderer $mediaPicker;

    public function __construct(
        private readonly BlogDocumentCodec $codec = new BlogDocumentCodec(),
        private readonly BlogDocumentTextProjector $projector =
            new BlogDocumentTextProjector(),
        ?WebAdminShellRenderer $shellRenderer = null,
        ?BlogHeadingPresetCatalog $headingPresetCatalog = null,
        ?BlogEditorTechnicalLimitCatalog $technicalLimits = null,
        ?BlogHeroCatalog $heroCatalog = null,
        ?BlogH1ModuleCatalog $h1ModuleCatalog = null,
        ?WebAdminMediaPickerHtmlRenderer $mediaPicker = null,
        ?BlogHeadingLevelPolicy $headingLevelPolicy = null
    ) {
        $this->shellRenderer = $shellRenderer ?? new WebAdminShellRenderer();
        $this->headingPresetCatalog = $headingPresetCatalog
            ?? BlogHeadingPresetCatalog::defaults();
        $this->technicalLimits = $technicalLimits
            ?? new BlogEditorTechnicalLimitCatalog();
        $this->heroCatalog = $heroCatalog ?? new BlogHeroCatalog();
        $this->h1ModuleCatalog = $h1ModuleCatalog
            ?? new BlogH1ModuleCatalog();
        $this->mediaPicker = $mediaPicker
            ?? new WebAdminMediaPickerHtmlRenderer();
        $this->headingLevelPolicy = $headingLevelPolicy
            ?? new BlogHeadingLevelPolicy();
    }

    /**
     * @param list<BlogEditorMediaOption> $mediaOptions
     * @param list<BlogEditorRevisionSummary> $revisionSummaries
     * @param list<BlogEditorCategoryOption> $categoryOptions
     * @param list<BlogEditorTagOption> $tagOptions
     * @param list<string> $editorStylesheets
     */
    public function render(
        string $basePath,
        #[\SensitiveParameter] string $csrf,
        BlogPostVariant $variant,
        BlogDocument $document,
        #[\SensitiveParameter] string $canonicalJson,
        array $mediaOptions = [],
        array $revisionSummaries = [],
        bool $failed = false,
        bool $canPublish = false,
        bool $canAssignCategories = false,
        ?BlogSeoAnalysis $seoAnalysis = null,
        ?string $publicPath = null,
        ?WebAdminShellContextFactory $shellFactory = null,
        #[\SensitiveParameter] ?string $sessionToken = null,
        array $categoryOptions = [],
        bool $layoutEditorReady = false,
        array $headingDefaults = [],
        ?BlogStructuredDraft $workingSnapshot = null,
        bool $privateDraftPublicationReady = false,
        int $categoryWorkspaceVersion = 0,
        bool $dummyCategoryAssigned = false,
        bool $canUploadMedia = false,
        ?BlogEditorPreviewSandboxPolicy $previewSandbox = null,
        array $editorStylesheets = [],
        bool $canAssignTags = false,
        array $tagOptions = [],
        int $tagWorkspaceVersion = 0,
        bool $canViewTags = false,
        ?BlogConfig $urlConfig = null
    ): string {
        $basePath = $this->basePath($basePath);
        $this->assertCsrfPresentation($csrf);
        $this->assertDocumentPresentation(
            $variant,
            $document,
            $canonicalJson,
            $workingSnapshot?->compatibilityDraft()
        );
        $this->assertOptions(
            $mediaOptions,
            $revisionSummaries,
            $categoryOptions,
            $tagOptions
        );
        $headingDefaults = $this->headingDefaults($headingDefaults);
        if ($categoryWorkspaceVersion < 0) {
            throw new InvalidArgumentException(
                'Invalid Blog editor category workspace version.'
            );
        }
        if ($tagWorkspaceVersion < 0) {
            throw new InvalidArgumentException(
                'Invalid Blog editor tag workspace version.'
            );
        }

        $presentationDraft = $workingSnapshot?->compatibilityDraft()
            ?? $variant->draft();
        $readOnly = $variant->status() !== BlogPostVariant::DRAFT
            && !$privateDraftPublicationReady;
        $identity = $this->identityFields($variant);
        $previewUrl = $this->query($basePath . '/editor/preview', [
            'post' => $variant->postPublicId(),
            'locale' => $variant->locale(),
        ]);
        $formId = 'blog-editor-form';
        $publicationStatus = $this->publicationStatus($variant);
        $body = '<article class="blogEditor" '
            . 'aria-labelledby="blog-editor-title">'
            . '<header class="blogEditor__workspaceHeader"><div>'
            . '<p class="blogEditor__eyebrow">Blog</p>'
            . '<h1 id="blog-editor-title">' . WebAdminUi::text('Editor de art&iacute;culos', 'Artikuluen editorea') . '</h1>'
            . '<p class="blogEditor__workspaceHelp">'
            . ($readOnly
                ? WebAdminUi::text('Consulta el contenido guardado y su vista previa.', 'Ikusi gordetako edukia eta haren aurrebista.')
                : WebAdminUi::text(
                    'Prepara el contenido, guarda tu trabajo y revisa la vista previa antes de publicar.',
                    'Prestatu edukia, gorde lana eta berrikusi aurrebista argitaratu aurretik.'
                ))
            . '</p></div><div class="blogEditor__workspaceContext">'
            . $this->entryLocale($variant->locale())
            . '<span class="blogEditor__publicationStatus" '
            . 'data-blog-editor-publication-status="'
            . $publicationStatus['value'] . '" data-blog-editor-form="'
            . $formId . '">' . $publicationStatus['label'] . '</span>'
            . '</div></header>'
            . ($readOnly
                ? '<p role="status">' . WebAdminUi::text(
                    'Retira la variante antes de modificarla o restaurar una revisi&oacute;n.',
                    'Kendu bertsioa argitalpenetik hura aldatu edo aurreko berrikuspen bat leheneratu aurretik.'
                ) . '</p>'
                : '')
            . ($failed
                ? '<p role="alert" aria-live="assertive">' . WebAdminUi::text(
                    'No se pudieron guardar los cambios. Revisa los campos y vuelve a intentarlo.',
                    'Ezin izan dira aldaketak gorde. Berrikusi eremuak eta saiatu berriro.'
                ) . '</p>'
                : '')
            . '<form id="' . $formId . '" class="blogEditor__form" '
            . 'method="post" action="'
            . $this->path($basePath . '/editor/save')
            . '" data-blog-editor data-blog-editor-readonly="'
            . ($readOnly ? 'true' : 'false')
            . '" data-blog-layout-editor-ready="'
            . ($layoutEditorReady ? 'true' : 'false')
            . '" data-blog-redaction-root="' . $this->path((substr($basePath, 0, -strlen('/blog')) ?: '/admin') . '/media')
            . '" data-blog-redaction-lang="' . WebAdminUi::language()
            . '" data-blog-heading-presets="'
            . $this->jsonAttribute(
                $this->headingPresetCatalog->toSafeArray()
            )
            . '" data-blog-heading-defaults="'
            . $this->jsonAttribute($headingDefaults)
            . '" data-blog-heading-policy="'
            . $this->jsonAttribute($this->headingLevelPolicy->toSafeArray())
            . '" data-blog-hero-catalog="'
            . $this->jsonAttribute($this->heroCatalog->toSafeArray())
            . '" data-blog-h1-module-catalog="'
            . $this->jsonAttribute($this->h1ModuleCatalog->toSafeArray())
            . '" data-blog-header-selection="'
            . $this->jsonAttribute(
                BlogHeaderSelection::forDocument(
                    $document,
                    $this->heroCatalog,
                    $this->h1ModuleCatalog
                )->toArray()
            )
            . '" data-blog-header-label="HERO'
            . '" data-blog-technical-limits="'
            . $this->jsonAttribute($this->technicalLimits->toSafeArray())
            . ($previewSandbox === null
                ? ''
                : '" data-blog-advanced-preview-style-nonce="'
                    . $this->escape($previewSandbox->styleNonce())
                    . '" data-blog-advanced-preview-csp="'
                    . $this->escape(
                        $previewSandbox->contentSecurityPolicy()
                    ))
            . '">'
            . $this->hidden('csrf', $csrf)
            . $identity
            . $this->hidden('document_json', $canonicalJson)
            . $this->documentEditor(
                $document,
                $mediaOptions,
                $readOnly
            )
            . '</form>'
            . $this->mediaDialog(
                $basePath,
                $csrf,
                $formId,
                $mediaOptions,
                $readOnly,
                $canUploadMedia
            )
            . $this->editorActionBar(
                $basePath,
                $csrf,
                $variant,
                $previewUrl,
                $formId,
                $readOnly,
                $canPublish,
                $privateDraftPublicationReady,
                $categoryWorkspaceVersion,
                $tagWorkspaceVersion
            )
            . '</article>';

        $inspector = $this->inspector(
            $basePath,
            $csrf,
            $variant,
            $document,
            $readOnly,
            $canPublish,
            $canAssignCategories,
            $seoAnalysis,
            $formId,
            $publicPath,
            $categoryOptions,
            $presentationDraft,
            $privateDraftPublicationReady,
            $categoryWorkspaceVersion,
            $dummyCategoryAssigned,
            $canAssignTags,
            $tagOptions,
            $tagWorkspaceVersion,
            $canViewTags,
            $urlConfig
        );
        $assets = new WebAdminPageAssets(
            array_merge([
                self::STYLESHEET_PATH,
                WebAdminMediaPickerHtmlRenderer::STYLESHEET_PATH,
            ], $editorStylesheets),
            [
                '/assets/modules/blog/blog-redaction.js',
                self::SCRIPT_PATH,
                WebAdminMediaPickerHtmlRenderer::SCRIPT_PATH,
            ]
        );
        if ($shellFactory !== null && $sessionToken !== null) {
            $shell = $shellFactory->create(
                $sessionToken,
                $csrf,
                '/blog/editor',
                $inspector,
                $assets
            );
        } else {
            $adminBase = substr($basePath, 0, -strlen('/blog')) ?: '/admin';
            $shell = new WebAdminShellContext(
                basePath: $adminBase,
                logoutCsrf: null,
                activePath: '/blog/editor',
                trustedInspectorHtml: $inspector,
                assets: $assets
            );
        }

        return $this->shellRenderer->render(
            WebAdminUi::text('Editor visual del Blog', 'Blogaren ikusizko editorea'),
            $body,
            $shell
        );
    }

    private function editorActionBar(
        string $basePath,
        string $csrf,
        BlogPostVariant $variant,
        string $previewUrl,
        string $formId,
        bool $readOnly,
        bool $canPublish,
        bool $privateDraftPublicationReady,
        int $categoryWorkspaceVersion,
        int $tagWorkspaceVersion
    ): string {
        $publicationStatus = $this->publicationStatus($variant);
        $html = '<div class="blogEditor__save blogEditor__actionBar '
            . 'webadminActionGroup" '
            . 'role="group" aria-label="' . WebAdminUi::text('Acciones del art&iacute;culo', 'Artikuluaren ekintzak') . '">'
            . '<a class="webadminAction webadminAction--secondary" '
            . 'data-blog-editor-preview href="' . $previewUrl
            . '">' . WebAdminUi::text('Vista previa', 'Aurrebista') . '</a><a class="webadminAction '
            . 'webadminAction--secondary" href="'
            . $this->query($basePath . '/editor/revisions', [
                'post' => $variant->postPublicId(),
                'locale' => $variant->locale(),
            ])
            . '">' . WebAdminUi::text('Revisiones', 'Berrikuspenak') . '</a><button class="webadminAction '
            . 'webadminAction--secondary" type="submit" form="' . $formId
            . '" data-blog-editor-save'
            . ($readOnly ? ' disabled' : '') . '>'
            . ($privateDraftPublicationReady
                ? WebAdminUi::text('Guardar borrador', 'Gorde zirriborroa') : WebAdminUi::text('Guardar documento', 'Gorde dokumentua'))
            . '</button>';

        if ($canPublish && !$readOnly) {
            $published = $variant->status() === BlogPostVariant::PUBLISHED;
            $publishPath = $privateDraftPublicationReady
                ? '/editor/publish'
                : '/posts/publish';
            if ($privateDraftPublicationReady || !$published) {
                $html .= '<form id="blog-editor-publish-form" method="post" '
                    . 'data-blog-editor-publish-form action="'
                    . $this->path($basePath . $publishPath) . '">'
                    . $this->hidden('csrf', $csrf)
                    . $this->identityFields($variant)
                    . ($privateDraftPublicationReady
                        ? $this->hidden(
                            'category_workspace_version',
                            (string) $categoryWorkspaceVersion
                        ) . $this->hidden(
                            'tag_workspace_version',
                            (string) $tagWorkspaceVersion
                        )
                        : '')
                    . '<button class="webadminAction '
                    . 'webadminAction--primary" type="submit">'
                    . WebAdminUi::text('Publicar', 'Argitaratu') . '</button></form>';
            }
        }

        return $html . '<p data-blog-editor-status data-blog-editor-form="'
            . $formId . '" role="status" aria-live="polite"></p>'
            . '<p class="blogEditor__publicationStatus" '
            . 'data-blog-editor-publication-status="'
            . $publicationStatus['value'] . '" data-blog-editor-form="'
            . $formId . '" aria-label="' . WebAdminUi::text('Estado del artículo', 'Artikuluaren egoera') . ': '
            . $publicationStatus['label'] . '">'
            . $publicationStatus['label'] . '</p></div>';
    }

    private function inspector(
        string $basePath,
        string $csrf,
        BlogPostVariant $variant,
        BlogDocument $document,
        bool $readOnly,
        bool $canPublish,
        bool $canAssignCategories,
        ?BlogSeoAnalysis $seoAnalysis,
        string $formId,
        ?string $publicPath,
        array $categoryOptions,
        BlogDraft $presentationDraft,
        bool $privateDraftPublicationReady,
        int $categoryWorkspaceVersion,
        bool $dummyCategoryAssigned,
        bool $canAssignTags,
        array $tagOptions,
        int $tagWorkspaceVersion,
        bool $canViewTags,
        ?BlogConfig $urlConfig
    ): string {
        return '<div class="blogEditor__inspector" data-blog-inspector '
            . 'data-blog-editor-form="' . $formId . '">'
            . '<div class="blogEditor__inspectorTabs" role="tablist" '
            . 'aria-label="' . WebAdminUi::text('Herramientas del art&iacute;culo', 'Artikuluaren tresnak') . '">'
            . '<button id="blog-editor-tab-entry" type="button" role="tab" '
            . 'aria-controls="blog-editor-panel-entry" aria-selected="true" '
            . 'data-blog-inspector-tab="entry">' . WebAdminUi::text('Entrada', 'Sarrera') . '</button>'
            . '<button id="blog-editor-tab-block" type="button" role="tab" '
            . 'aria-controls="blog-editor-panel-block" aria-selected="false" '
            . 'tabindex="-1" data-blog-inspector-tab="block">' . WebAdminUi::text('Bloque', 'Blokea') . '</button>'
            . '<button id="blog-editor-tab-seo" type="button" role="tab" '
            . 'aria-controls="blog-editor-panel-seo" aria-selected="false" '
            . 'tabindex="-1" data-blog-inspector-tab="seo">SEO</button></div>'
            . '<section id="blog-editor-panel-entry" role="tabpanel" '
            . 'class="blogEditor__inspectorPanel" '
            . 'data-blog-inspector-panel="entry" '
            . 'aria-labelledby="blog-editor-tab-entry">'
            . '<h2 id="blog-editor-entry-title">' . WebAdminUi::text('Configurar entrada', 'Konfiguratu sarrera') . '</h2>'
            . $this->entryIdentity(
                $variant,
                $presentationDraft,
                $publicPath,
                $formId,
                $urlConfig
            )
            . $this->metadata(
                $presentationDraft,
                $document,
                $readOnly,
                $formId,
                $dummyCategoryAssigned
            )
            . $this->articleIndexControl($document)
            . ($canAssignCategories
                ? $this->categoryAssignment(
                    $basePath,
                    $csrf,
                    $variant,
                    $categoryOptions,
                    $privateDraftPublicationReady,
                    $categoryWorkspaceVersion
                )
                : '')
            . (($canAssignTags || $canViewTags)
                ? ($canAssignTags
                    ? $this->tagAssignment(
                        $basePath,
                        $csrf,
                        $variant,
                        $tagOptions,
                        $tagWorkspaceVersion
                    )
                    : $this->tagReadOnly($variant, $tagOptions))
                : '')
            . $this->publicationControl(
                $basePath,
                $csrf,
                $variant,
                $canPublish,
                $privateDraftPublicationReady
            ) . '</section>'
            . '<section id="blog-editor-panel-block" role="tabpanel" '
            . 'class="blogEditor__inspectorPanel" hidden '
            . 'data-blog-inspector-panel="block" '
            . 'aria-labelledby="blog-editor-tab-block">'
            . '<div class="webadminHelpHeading"><h2 id="blog-editor-block-panel-title">'
            . WebAdminUi::text('Editar bloque', 'Editatu blokea') . '</h2>'
            . WebAdminContextHelp::steps(WebAdminUi::text('Cómo editar un bloque', 'Nola editatu bloke bat'), [
                WebAdminUi::text(
                    'Selecciona un bloque en el artículo. Editar permite cambiar su contenido y Configurar ajusta su aspecto.',
                    'Hautatu bloke bat artikuluan. «Editatu» aukerarekin edukia alda dezakezu eta «Konfiguratu» aukerarekin itxura doitu.'
                ),
                WebAdminUi::text(
                    'M significa mediano. S es pequeño, L es grande y XL es muy grande. Estas medidas también sirven para ajustar los espacios.',
                    'M neurri ertaina da. S txikia da, L handia eta XL oso handia. Neurri horiek tarteak doitzeko ere balio dute.'
                ),
                WebAdminUi::text(
                    'La anchura se mide sobre la columna de lectura. Elige 100 % para un texto normal o 40 % para un fragmento estrecho. En el móvil se adapta al espacio disponible.',
                    'Zabalera irakurketa-zutabearen arabera neurtzen da. Aukeratu % 100 testu arrunterako edo % 40 zati estu baterako. Mugikorrean, dagoen espaziora egokitzen da.'
                ),
                WebAdminUi::text(
                    'Usa dos o más títulos de nivel H2 o H3 para que el índice se cree automáticamente.',
                    'Erabili H2 edo H3 mailako bi izenburu edo gehiago aurkibidea automatikoki sortzeko.'
                ),
            ]) . '</div>'
            . '<div data-blog-block-inspector><p '
            . 'class="blogEditor__inspectorEmpty">' . WebAdminUi::text(
                'Selecciona un bloque del art&iacute;culo para editar su contenido y dise&ntilde;o.',
                'Hautatu artikuluko bloke bat edukia eta diseinua editatzeko.'
            ) . '</p></div></section>'
            . '<section id="blog-editor-panel-seo" role="tabpanel" '
            . 'class="blogEditor__inspectorPanel" hidden '
            . 'data-blog-inspector-panel="seo" '
            . 'aria-labelledby="blog-editor-tab-seo">'
            . $this->seoPanel($basePath, $seoAnalysis, $formId)
            . '</section></div>';
    }

    /** @param list<BlogEditorTagOption> $tagOptions */
    private function tagAssignment(
        string $basePath,
        string $csrf,
        BlogPostVariant $variant,
        array $tagOptions,
        int $tagWorkspaceVersion
    ): string {
        [$items, $names] = $this->tagItems($tagOptions);
        $inputId = 'blog-editor-tags-csv';
        $helpId = 'blog-editor-tags-help';
        $statusId = 'blog-editor-tags-status';

        return '<div class="blogEditor__tags" '
            . 'aria-labelledby="blog-editor-tags-title">'
            . '<div class="webadminHelpHeading"><h3 id="blog-editor-tags-title">'
            . WebAdminUi::text('Etiquetas', 'Etiketak') . '</h3>'
            . $this->entryLocale($variant->locale())
            . WebAdminContextHelp::steps(WebAdminUi::text('Cómo usar las etiquetas', 'Nola erabili etiketak'), [
                WebAdminUi::text(
                    'Las etiquetas se guardan para el idioma de esta versión del artículo.',
                    'Etiketak artikuluaren bertsio honen hizkuntzan gordetzen dira.'
                ),
                WebAdminUi::text(
                    'Al quitar una etiqueta de esta versión, los demás artículos la conservan.',
                    'Bertsio honetatik etiketa bat kentzen baduzu, beste artikuluek etiketa hori izaten jarraituko dute.'
                ),
            ])
            . '</div><form method="post" action="'
            . $this->path($basePath . '/tags/assign') . '" '
            . 'data-blog-tag-assignment-form>'
            . $this->hidden('csrf', $csrf)
            . $this->hidden('post', $variant->postPublicId())
            . $this->hidden('locale', $variant->locale())
            . $this->hidden('lock_version', (string) $variant->lockVersion())
            . $this->hidden(
                'tag_workspace_version',
                (string) $tagWorkspaceVersion
            )
            . '<label for="' . $inputId . '">' . WebAdminUi::text('A&ntilde;adir etiquetas', 'Gehitu etiketak') . '</label>'
            . '<input id="' . $inputId . '" name="tags" type="text" '
            . 'dir="auto" '
            . 'value="' . $this->escape(implode(', ', $names)) . '" '
            . 'maxlength="' . BlogTagService::MAX_CSV_BYTES . '" '
            . 'autocomplete="off" aria-describedby="' . $helpId . ' '
            . $statusId . '" data-blog-tag-csv>'
            . '<p id="' . $helpId . '" class="blogEditor__fieldHelp">'
            . WebAdminUi::text('Hasta ', 'Gehienez ') . BlogTagService::MAX_TAGS_PER_VARIANT
            . WebAdminUi::text(' etiquetas separadas por comas.', ' etiketa, komaz bereizita.') . '</p>'
            . '<ul class="blogEditor__tagList" data-blog-tag-list '
            . 'aria-label="' . WebAdminUi::text('Etiquetas asignadas', 'Esleitutako etiketak') . '">' . $items . '</ul>'
            . '<button class="webadminAction webadminAction--secondary" type="submit">' . WebAdminUi::text('Guardar etiquetas', 'Gorde etiketak') . '</button>'
            . '<p id="' . $statusId . '" data-blog-tag-assignment-status '
            . 'role="status" aria-live="polite"></p></form></div>';
    }

    /** @param list<BlogEditorTagOption> $tagOptions */
    private function tagReadOnly(
        BlogPostVariant $variant,
        array $tagOptions
    ): string {
        [$items] = $this->tagItems($tagOptions);

        return '<div class="blogEditor__tags" data-blog-tag-readonly '
            . 'aria-labelledby="blog-editor-tags-title">'
            . '<div class="webadminHelpHeading"><h3 id="blog-editor-tags-title">'
            . WebAdminUi::text('Etiquetas', 'Etiketak') . '</h3>'
            . $this->entryLocale($variant->locale()) . '</div>'
            . '<p>' . WebAdminUi::text('Vista de solo lectura.', 'Irakurtzeko soilik.') . '</p>'
            . '<ul class="blogEditor__tagList" '
            . 'aria-label="' . WebAdminUi::text('Etiquetas asignadas', 'Esleitutako etiketak') . '">' . $items . '</ul></div>';
    }

    /**
     * @param list<BlogEditorTagOption> $tagOptions
     * @return array{string, list<string>}
     */
    private function tagItems(array $tagOptions): array
    {
        $items = '';
        $names = [];
        foreach ($tagOptions as $option) {
            $names[] = $option->name();
            $items .= '<li data-blog-tag data-blog-tag-slug="'
                . $this->escape($option->slug()) . '"><span dir="auto">'
                . $this->escape($option->name()) . '</span></li>';
        }
        if ($items === '') {
            $items = '<li data-blog-tag-empty>' . WebAdminUi::text('No hay etiquetas asignadas.', 'Ez dago esleitutako etiketarik.') . '</li>';
        }

        return [$items, $names];
    }

    private function entryIdentity(
        BlogPostVariant $variant,
        BlogDraft $draft,
        ?string $publicPath,
        string $formId,
        ?BlogConfig $urlConfig
    ): string {
        $publicationStatus = $this->publicationStatus($variant);
        $path = $publicPath === null ? '' : rtrim($publicPath, '/');
        $slug = $draft->slug();
        $articlePath = $slug === null ? null : $urlConfig?->articlePath($variant->locale(), $slug);
        $trailingSlash = str_ends_with($urlConfig?->publicIndexPath($variant->locale()) ?? '', '/');
        $url = $articlePath ?? ($path === ''
            ? WebAdminUi::text('Se completará al guardar un slug.', 'Sluga gordetzean osatuko da.')
            : $path . ($slug === null ? '/…' : '/' . $slug));

        return '<dl class="blogEditor__entryIdentity" data-blog-entry-identity '
            . 'data-blog-public-slug="' . $this->escape($slug ?? '') . '" '
            . 'data-blog-article-path="' . $this->escape($articlePath ?? '') . '" '
            . 'data-blog-trailing-slash="' . ($trailingSlash ? '1' : '0') . '" '
            . 'data-blog-public-base="' . $this->escape($path) . '">'
            . '<div><dt>' . WebAdminUi::text('Idioma', 'Hizkuntza') . '</dt>'
            . '<dd>' . $this->entryLocale($variant->locale())
            . '</dd></div><div><dt>' . WebAdminUi::text('Estado', 'Egoera') . '</dt><dd '
            . 'data-blog-editor-publication-status="'
            . $publicationStatus['value'] . '" data-blog-editor-form="'
            . $formId . '">' . $publicationStatus['label']
            . '</dd></div><div><dt>' . WebAdminUi::text('Ruta p&uacute;blica', 'Helbide publikoa') . '</dt><dd><code '
            . 'data-blog-public-url>' . $this->escape($url)
            . '</code></dd></div></dl>';
    }

    private function entryLocale(string $locale): string
    {
        return '<span class="blogEditor__entryLocale">'
            . BlogLocaleHtmlRenderer::badge($locale) . '</span>';
    }

    /** @return array{value: string, label: string} */
    private function publicationStatus(BlogPostVariant $variant): array
    {
        return match ($variant->status()) {
            BlogPostVariant::DRAFT => [
                'value' => BlogPostVariant::DRAFT,
                'label' => WebAdminUi::text('Borrador', 'Zirriborroa'),
            ],
            BlogPostVariant::PUBLISHED => [
                'value' => BlogPostVariant::PUBLISHED,
                'label' => WebAdminUi::text('Publicado', 'Argitaratuta'),
            ],
        };
    }

    /** @param list<BlogEditorCategoryOption> $categoryOptions */
    private function categoryAssignment(
        string $basePath,
        string $csrf,
        BlogPostVariant $variant,
        array $categoryOptions,
        bool $privateDraftPublicationReady,
        int $categoryWorkspaceVersion
    ): string {
        $locale = $variant->locale();
        $choices = '';
        foreach ($categoryOptions as $option) {
            $inputId = 'blog-editor-category-' . $option->publicId();
            $choices .= '<label for="' . $inputId . '"><input id="'
                . $inputId . '" type="checkbox" name="categories[]" value="'
                . $this->escape($option->publicId()) . '"'
                . ($option->assigned() ? ' checked' : '') . '> '
                . $this->escape($option->name()) . '</label>';
        }
        if ($choices === '') {
            $choices = '<p data-blog-category-empty>' . WebAdminUi::text(
                'No hay categor&iacute;as disponibles en este idioma.',
                'Ez dago kategoriarik hizkuntza honetan.'
            ) . '</p>';
        }

        $categoryBasePath = $this->path($basePath . '/categories');

        return '<div class="blogEditor__categories" '
            . 'aria-labelledby="blog-editor-categories-title" '
            . 'data-blog-category-tools data-blog-category-endpoint="'
            . $categoryBasePath . '" data-blog-category-locale="'
            . $this->escape($locale) . '">'
            . '<div class="webadminHelpHeading"><h3 id="blog-editor-categories-title">'
            . WebAdminUi::text('Categor&iacute;as', 'Kategoriak') . '</h3>'
            . $this->entryLocale($locale)
            . WebAdminContextHelp::steps(WebAdminUi::text('Cómo elegir las categorías', 'Nola aukeratu kategoriak'), [
                WebAdminUi::text(
                    'La bandera indica en qué idioma se muestran las categorías. Aquí se conserva el idioma del artículo.',
                    'Banderak kategoriak zer hizkuntzatan ageri diren adierazten du. Hemen artikuluaren hizkuntza ez da aldatzen.'
                ),
                WebAdminUi::text(
                    'Marca las opciones que correspondan y pulsa «Guardar categorías».',
                    'Markatu dagozkion aukerak eta sakatu «Gorde kategoriak».'
                ),
            ]) . '</div>'
            . '<form method="post" action="'
            . $this->path($basePath . '/categories/assign') . '" '
            . 'data-blog-category-assignment-form '
            . 'data-blog-category-locale="' . $this->escape($locale) . '">'
            . $this->hidden('csrf', $csrf)
            . $this->hidden('post', $variant->postPublicId())
            . ($privateDraftPublicationReady
                ? $this->hidden('locale', $variant->locale())
                    . $this->hidden(
                        'lock_version',
                        (string) $variant->lockVersion()
                    )
                    . $this->hidden(
                        'category_workspace_version',
                        (string) $categoryWorkspaceVersion
                    )
                : '')
            . '<fieldset><legend>' . WebAdminUi::text('Asignaci&oacute;n del art&iacute;culo', 'Artikuluaren kategoriak') . '</legend>'
            . '<div class="blogEditor__categoryChoices">' . $choices
            . '</div></fieldset><button class="webadminAction webadminAction--secondary" type="submit">' . WebAdminUi::text('Guardar categor&iacute;as', 'Gorde kategoriak')
            . '</button><p data-blog-category-assignment-status role="status" '
            . 'aria-live="polite"></p></form>'
            . '<form method="post" action="' . $categoryBasePath
            . '/create" class="blogEditor__categoryQuick" '
            . 'data-blog-category-quick-form>'
            . $this->hidden('csrf', $csrf)
            . $this->hidden('category', '')
            . $this->hidden('locale', $locale)
            . '<label for="blog-editor-category-quick-name">' . WebAdminUi::text('A&ntilde;adir nueva categor&iacute;a', 'Gehitu kategoria berria') . '</label><div><input '
            . 'id="blog-editor-category-quick-name" name="name" '
            . 'type="text" autocomplete="off" required><button '
            . 'class="webadminAction webadminAction--secondary webadminAction--compact" type="submit">' . WebAdminUi::text('A&ntilde;adir', 'Gehitu') . '</button></div><p '
            . 'data-blog-category-quick-status role="status" '
            . 'aria-live="polite"></p></form>'
            . '<button type="button" class="blogEditor__categoryManagerOpen webadminAction webadminAction--secondary" '
            . 'data-blog-category-manager-open>' . WebAdminUi::text('Gestionar categor&iacute;as', 'Kudeatu kategoriak') . '</button>'
            . '<dialog class="blogEditor__categoryDialog" '
            . 'data-blog-category-manager aria-labelledby="'
            . 'blog-editor-category-manager-title"><div '
            . 'class="blogEditor__categoryDialogShell"><header><div><p '
            . 'class="blogEditor__categoryDialogEyebrow">' . WebAdminUi::text('Idioma', 'Hizkuntza') . ' '
            . $this->entryLocale($locale) . '</p><h3 id="'
            . 'blog-editor-category-manager-title">' . WebAdminUi::text('Gestionar categor&iacute;as', 'Kudeatu kategoriak')
            . '</h3></div><button type="button" '
            . 'class="webadminAction webadminAction--secondary webadminAction--compact" data-blog-category-manager-close aria-label="' . WebAdminUi::text('Cerrar gestor', 'Itxi kudeatzailea') . '">'
            . '&times;</button></header><form method="post" action="'
            . $categoryBasePath . '/create" '
            . 'data-blog-category-manager-create>'
            . $this->hidden('csrf', $csrf)
            . $this->hidden('category', '')
            . $this->hidden('locale', $locale)
            . '<div class="blogEditor__categoryManagerFields"><label>' . WebAdminUi::text('Nombre', 'Izena')
            . '<input name="name" type="text" autocomplete="off" required>'
            . '</label><label>Slug <span>' . WebAdminUi::text('(opcional)', '(aukerakoa)') . '</span><input name="slug" '
            . 'type="text" inputmode="url" autocomplete="off" '
            . 'pattern="[a-z0-9]+(?:-[a-z0-9]+)*"></label><button '
            . 'class="webadminAction webadminAction--primary" type="submit">' . WebAdminUi::text('Crear categor&iacute;a', 'Sortu kategoria') . '</button></div></form><div '
            . 'data-blog-category-manager-list aria-live="polite"></div><p '
            . 'data-blog-category-manager-status role="status" '
            . 'aria-live="polite"></p></div></dialog><noscript><p><a class="webadminAction webadminAction--secondary" href="'
            . $this->query($basePath . '/categories', ['locale' => $locale])
            . '">' . WebAdminUi::text('Gestionar categor&iacute;as', 'Kudeatu kategoriak') . '</a></p></noscript></div>';
    }

    private function articleIndexControl(BlogDocument $document): string
    {
        if ($document->version() !== BlogDocument::LAYOUT_VERSION) {
            return '';
        }

        // The editor writes this setting into document_json, never as a second form field.
        return '<fieldset class="blogEditor__robots"><legend>'
            . WebAdminUi::text('Lectura', 'Irakurketa') . '</legend>'
            . '<label for="blog-editor-show-index"><input id="blog-editor-show-index" '
            . 'type="checkbox" data-blog-show-index disabled'
            . ($document->showIndex() ? ' checked' : '')
            . ' aria-describedby="blog-editor-show-index-help"> '
            . WebAdminUi::text('Mostrar el índice del artículo', 'Erakutsi artikuluaren aurkibidea')
            . '</label><p id="blog-editor-show-index-help" role="note">'
            . WebAdminUi::text(
                'En la vista de lectura, el índice aparece si hay al menos dos títulos H2 o H3.',
                'Irakurketa-ikuspegian, aurkibidea agertzeko H2 edo H3 mailako bi izenburu behar dira gutxienez.'
            ) . '</p></fieldset>';
    }

    private function templateControl(
        BlogDocument $document,
        bool $readOnly,
        string $formId
    ): string {
        $options = '';
        foreach ([
            BlogDocumentTemplateRegistry::ARTICLE_BASIC =>
                WebAdminUi::text('Sin imagen destacada (compatible)', 'Irudi nabarmenik gabe (bateragarria)'),
            BlogDocumentTemplateRegistry::ARTICLE_HERO00 =>
                WebAdminUi::text('Hero 00 &middot; tarjeta transl&uacute;cida', 'Hero 00 &middot; Txartel zeharrargia'),
            BlogDocumentTemplateRegistry::ARTICLE_HERO06 =>
                WebAdminUi::text('Hero 06 &middot; inmersivo centrado', 'Hero 06 &middot; Erdian eta pantaila osoan'),
            BlogDocumentTemplateRegistry::ARTICLE_COVER =>
                WebAdminUi::text('Hero 07 &middot; compacto', 'Hero 07 &middot; Trinkoa'),
        ] as $key => $label) {
            $options .= '<option value="' . $key . '"'
                . ($document->template() === $key ? ' selected' : '')
                . '>' . $label . '</option>';
        }

        return '<div class="blogEditor__template" '
            . 'data-blog-header-settings><label '
            . 'class="blogEditor__templateFallbackLabel" '
            . 'for="blog-editor-template">' . WebAdminUi::text('Cabecera del art&iacute;culo', 'Artikuluaren goiburua') . '</label><select '
            . 'id="blog-editor-template" form="' . $formId . '" '
            . 'data-blog-template-select'
            . ($readOnly ? ' disabled' : '') . '>' . $options
            . '</select><div data-blog-header-controls></div></div>';
    }

    private function seoPanel(
        string $basePath,
        ?BlogSeoAnalysis $analysis,
        string $formId
    ): string {
        $endpoint = $this->path($basePath . '/editor/seo-analysis');
        if ($analysis === null) {
            return '<section class="blogEditor__seo" '
                . 'aria-labelledby="blog-editor-seo-panel-title" '
                . 'data-blog-seo-panel data-blog-editor-form="' . $formId
                . '" data-blog-seo-endpoint="'
                . $endpoint . '"><h2 id="blog-editor-seo-panel-title">'
                . WebAdminUi::text('Revisi&oacute;n SEO editorial', 'SEO berrikuspen editoriala') . '</h2><p>' . WebAdminUi::text(
                    'Los avisos son orientativos: nunca bloquean el guardado ni la publicaci&oacute;n.',
                    'Oharrak orientagarriak dira. Ez dute edukia gordetzea edo argitaratzea eragozten.'
                )
                . '</p><p data-blog-seo-live role="status" aria-live="polite">'
                . WebAdminUi::text('Pendiente de analizar el contenido guardado.', 'Gordetako edukia aztertzeke dago.') . '</p>'
                . '<div data-blog-seo-results></div></section>';
        }

        $payload = $analysis->toArray();

        return '<section class="blogEditor__seo" '
            . 'aria-labelledby="blog-editor-seo-panel-title" '
            . 'data-blog-seo-panel data-blog-editor-form="' . $formId
            . '" data-blog-seo-endpoint="'
            . $endpoint . '"><h2 id="blog-editor-seo-panel-title">'
            . WebAdminUi::text('Revisi&oacute;n SEO editorial', 'SEO berrikuspen editoriala') . '</h2><p>' . WebAdminUi::text(
                'Los avisos son orientativos: nunca bloquean el guardado ni la publicaci&oacute;n.',
                'Oharrak orientagarriak dira. Ez dute edukia gordetzea edo argitaratzea eragozten.'
            )
            . '</p><p data-blog-seo-live role="status" aria-live="polite">'
            . WebAdminUi::text('An&aacute;lisis del contenido guardado.', 'Gordetako edukiaren azterketa.') . '</p><div '
            . 'data-blog-seo-results>' . $this->seoResults($payload)
            . '</div></section>';
    }

    /** @param array<string, mixed> $payload */
    private function seoResults(array $payload): string
    {
        $summary = is_array($payload['summary'] ?? null)
            ? $payload['summary']
            : [];
        $html = '<div class="blogEditor__seoSummary" '
            . 'aria-label="' . WebAdminUi::text('Resumen SEO', 'SEO laburpena') . '"><span data-status="good">' . WebAdminUi::text('Bien: ', 'Ongi: ')
            . (int) ($summary['good'] ?? 0) . '</span><span '
            . 'data-status="review">' . WebAdminUi::text('Revisar: ', 'Berrikusteko: ')
            . (int) ($summary['review'] ?? 0) . '</span><span '
            . 'data-status="pending">' . WebAdminUi::text('Pendiente: ', 'Egiteko: ')
            . (int) ($summary['pending'] ?? 0) . '</span></div>';

        $preview = is_array($payload['serp_preview'] ?? null)
            ? $payload['serp_preview']
            : [];
        $html .= '<article class="blogEditor__serp" '
            . 'aria-labelledby="blog-editor-serp-title"><h3 '
            . 'id="blog-editor-serp-title">' . WebAdminUi::text('Vista previa SERP', 'Bilaketa-emaitzaren aurrebista') . ' ('
            . $this->escape((string) ($preview['locale'] ?? ''))
            . ')</h3><p class="blogEditor__serpTitle">'
            . $this->escape((string) ($preview['title'] ?? ''))
            . '</p><p class="blogEditor__serpUrl">'
            . $this->escape((string) ($preview['url'] ?? ''))
            . '</p><p>'
            . $this->escape((string) ($preview['description'] ?? ''))
            . '</p></article><ul class="blogEditor__seoChecks">';

        $checks = is_array($payload['checks'] ?? null)
            ? $payload['checks']
            : [];
        foreach ($checks as $check) {
            if (!is_array($check)) {
                continue;
            }
            $status = (string) ($check['status'] ?? 'pending');
            if (!in_array($status, ['good', 'review', 'pending'], true)) {
                $status = 'pending';
            }
            $html .= '<li data-status="' . $status . '"><p><strong>'
                . $this->escape((string) ($check['status_label'] ?? ''))
                . ': ' . $this->escape((string) ($check['label'] ?? ''))
                . '</strong></p><p>'
                . $this->escape((string) ($check['message'] ?? ''))
                . '</p></li>';
        }
        $html .= '</ul>';

        $competitors = is_array($payload['competing_pages'] ?? null)
            ? $payload['competing_pages']
            : [];
        if ($competitors !== []) {
            $html .= '<details class="blogEditor__seoCompetition"><summary>'
                . WebAdminUi::text('URLs a revisar', 'Berrikusi beharreko URLak') . '</summary><ul>';
            foreach ($competitors as $competitor) {
                if (!is_array($competitor)) {
                    continue;
                }
                $html .= '<li><code>'
                    . $this->escape((string) ($competitor['url'] ?? ''))
                    . '</code> &mdash; '
                    . $this->escape((string) ($competitor['h1'] ?? ''))
                    . ' ('
                    . (($competitor['match'] ?? '') === 'complete'
                        ? WebAdminUi::text('coincidencia completa', 'bat-etortze osoa')
                        : WebAdminUi::text('coincidencia parcial', 'bat-etortze partziala'))
                    . ')</li>';
            }
            $html .= '</ul></details>';
        }

        return $html;
    }

    private function publicationControl(
        string $basePath,
        string $csrf,
        BlogPostVariant $variant,
        bool $canPublish,
        bool $privateDraftPublicationReady
    ): string {
        if (!$canPublish) {
            return '';
        }

        $published = $variant->status() === BlogPostVariant::PUBLISHED;
        if (!$published) {
            return '';
        }

        return '<section class="blogEditor__publication" '
            . 'aria-labelledby="blog-editor-publication-title">'
            . '<h2 id="blog-editor-publication-title">' . WebAdminUi::text('Publicaci&oacute;n', 'Argitalpena') . '</h2>'
            . ($privateDraftPublicationReady
                ? '<p>' . WebAdminUi::text(
                    'La versi&oacute;n p&uacute;blica permanece intacta hasta pulsar Publicar en la barra inferior.',
                    'Bertsio publikoa ez da aldatuko beheko barran «Argitaratu» sakatu arte.'
                ) . '</p>'
                : '')
            . '<form method="post" action="'
            . $this->path($basePath . '/posts/unpublish')
            . '">' . $this->hidden('csrf', $csrf)
            . $this->identityFields($variant)
            . '<button type="submit">' . WebAdminUi::text('Retirar publicaci&oacute;n', 'Kendu argitalpena') . '</button>'
            . '</form></section>';
    }

    private function metadata(
        BlogDraft $draft,
        BlogDocument $document,
        bool $readOnly,
        string $formId,
        bool $dummyCategoryAssigned
    ): string {
        $readonly = $readOnly ? ' readonly' : '';
        $form = ' form="' . $formId . '"';

        $h1Feedback = 'blog-editor-h1-feedback';
        $slugFeedback = 'blog-editor-slug-feedback';
        $titleFeedback = 'blog-editor-seo-title-feedback';
        $descriptionFeedback = 'blog-editor-description-feedback';
        $excerptFeedback = 'blog-editor-excerpt-feedback';
        $robots = $draft->robotsPreferences();
        $robotsDisabled = $readOnly || $dummyCategoryAssigned;
        $robotsHelp = 'blog-editor-robots-help';
        $h1Advice = WebAdminUi::text('Recomendaci&oacute;n SEO orientativa: 20&ndash;80 caracteres.', 'SEO gomendioa: 20&ndash;80 karaktere.');
        $slugAdvice = WebAdminUi::text('Recomendaci&oacute;n SEO orientativa: hasta 75 caracteres.', 'SEO gomendioa: gehienez 75 karaktere.');
        $titleAdvice = WebAdminUi::text('Recomendaci&oacute;n SEO orientativa: 30&ndash;65 caracteres.', 'SEO gomendioa: 30&ndash;65 karaktere.');
        $descriptionAdvice = WebAdminUi::text('Recomendaci&oacute;n SEO orientativa: 120&ndash;160 caracteres.', 'SEO gomendioa: 120&ndash;160 karaktere.');
        $excerptAdvice = WebAdminUi::text('Este texto acompa&ntilde;a al art&iacute;culo en sus listados.', 'Testu hau artikuluarekin batera agertzen da zerrendetan.');

        return '<div class="blogEditor__metadata" '
            . 'aria-labelledby="blog-editor-metadata-title">'
            . '<h3 id="blog-editor-metadata-title" class="webadmin-srOnly">' . WebAdminUi::text('Informaci&oacute;n del art&iacute;culo', 'Artikuluaren informazioa') . '</h3>'
            . '<p id="blog-editor-h1-help" class="webadmin-srOnly">' . WebAdminUi::text(
                'El H1 pertenece al art&iacute;culo y nunca forma parte de sus bloques.',
                'H1 izenburua artikuluarena da eta ez da blokeen parte.'
            ) . '</p><div '
            . 'class="blogEditor__metadataGrid">'
            . '<div>' . $this->metadataLabel(
                'blog-editor-h1',
                WebAdminUi::text('Título del artículo (H1)', 'Artikuluaren izenburua (H1)'),
                WebAdminUi::text(
                    'Este es el título principal. Escríbelo una sola vez. Para los apartados del artículo utiliza H2 o H3.',
                    'Hau da izenburu nagusia. Idatzi behin bakarrik. Artikuluko ataletarako, erabili H2 edo H3.'
                ),
                $h1Advice
            ) . '<input '
            . 'id="blog-editor-h1" name="h1" type="text"' . $form
            . ' data-blog-limit-scope="entry" data-blog-limit-field="h1"'
            . ' value="'
            . $this->escape($draft->h1())
            . '" aria-describedby="blog-editor-h1-help ' . $h1Feedback
            . '" aria-invalid="false" required' . $readonly . '>'
            . $this->metadataFeedback(
                $h1Feedback,
                'h1',
                BlogDraft::MAX_H1_BYTES,
                $h1Advice
            ) . '</div>'
            . $this->templateControl($document, $readOnly, $formId)
            . '<div>' . $this->metadataLabel(
                'blog-editor-slug',
                WebAdminUi::text('Dirección del artículo', 'Artikuluaren helbidea'),
                WebAdminUi::text(
                    'Escribe la última parte de la dirección con minúsculas sin acentos, números y guiones entre palabras.',
                    'Idatzi helbidearen azken zatia letra xehez, azenturik gabe. Zenbakiak ere erabil ditzakezu. Bereizi hitzak marratxoz.'
                ),
                $slugAdvice
            ) . '<input '
            . 'id="blog-editor-slug" name="slug" type="text"' . $form
            . ' data-blog-limit-scope="entry" data-blog-limit-field="slug"'
            . ' pattern="[a-z0-9]+(?:-[a-z0-9]+)*" value="'
            . $this->escape($draft->slug() ?? '')
            . '" autocapitalize="none" spellcheck="false" aria-describedby="'
            . $slugFeedback . '" aria-invalid="false"' . $readonly . '>'
            . $this->metadataFeedback(
                $slugFeedback,
                'slug',
                BlogDraft::MAX_SLUG_BYTES,
                $slugAdvice
            ) . '</div>'
            . '<div>' . $this->metadataLabel(
                'blog-editor-seo-title',
                WebAdminUi::text('Título en buscadores', 'Bilatzaileetako izenburua'),
                WebAdminUi::text(
                    'Resume el tema de la noticia. Este título puede aparecer en los resultados de búsqueda.',
                    'Laburbildu albistearen gaia. Izenburu hau bilaketa-emaitzetan ager daiteke.'
                ),
                $titleAdvice
            )
            . '<input id="blog-editor-seo-title" name="seo_title" '
            . 'type="text"' . $form
            . ' data-blog-limit-scope="entry" data-blog-limit-field="seo_title"'
            . ' value="' . $this->escape($draft->seoTitle() ?? '') . '"'
            . ' aria-describedby="' . $titleFeedback
            . '" aria-invalid="false"' . $readonly . '>'
            . $this->metadataFeedback(
                $titleFeedback,
                'seo_title',
                BlogDraft::MAX_SEO_TITLE_BYTES,
                $titleAdvice
            ) . '</div>'
            . '<div>' . $this->metadataLabel(
                'blog-editor-description',
                WebAdminUi::text('Descripción en buscadores', 'Bilatzaileetako deskribapena'),
                WebAdminUi::text(
                    'Cuenta en una o dos frases qué encontrará quien abra la noticia desde el buscador.',
                    'Azaldu esaldi batean edo bitan zer aurkituko duen albistea bilatzailetik irekitzen duenak.'
                ),
                $descriptionAdvice
            )
            . '<textarea id="blog-editor-description" '
            . 'name="meta_description"' . $form
            . ' data-blog-limit-scope="entry" data-blog-limit-field="meta_description"'
            . ' aria-describedby="' . $descriptionFeedback
            . '" aria-invalid="false"'
            . $readonly . '>'
            . $this->escape($draft->metaDescription() ?? '')
            . '</textarea>' . $this->metadataFeedback(
                $descriptionFeedback,
                'meta_description',
                BlogDraft::MAX_META_DESCRIPTION_BYTES,
                $descriptionAdvice
            ) . '</div>'
            . '<div class="blogEditor__metadataWide">' . $this->metadataLabel(
                'blog-editor-excerpt',
                WebAdminUi::text('Extracto', 'Laburpena'),
                WebAdminUi::text(
                    'Destaca la idea principal sin repetir el título.',
                    'Nabarmendu ideia nagusia izenburua errepikatu gabe.'
                ),
                $excerptAdvice
            ) . '<textarea '
            . 'id="blog-editor-excerpt" name="excerpt"' . $form
            . ' data-blog-limit-scope="entry" data-blog-limit-field="excerpt"'
            . ' aria-describedby="' . $excerptFeedback
            . '" aria-invalid="false"' . $readonly . '>'
            . $this->escape($draft->excerpt() ?? '')
            . '</textarea>' . $this->metadataFeedback(
                $excerptFeedback,
                'excerpt',
                BlogDraft::MAX_EXCERPT_BYTES,
                $excerptAdvice
            ) . '</div></div>'
            . '<fieldset class="blogEditor__robots" '
            . 'data-blog-robots-controls data-blog-dummy-category="'
            . ($dummyCategoryAssigned ? 'true' : 'false') . '">'
            . '<legend>' . WebAdminUi::text('Visibilidad en buscadores', 'Ikusgarritasuna bilatzaileetan') . '</legend>'
            . '<input type="hidden" name="robots_index" value="0"'
            . $form . '><label for="blog-editor-robots-index">'
            . '<input id="blog-editor-robots-index" name="robots_index" '
            . 'type="checkbox" value="1"' . $form
            . ($robots->index() && !$dummyCategoryAssigned ? ' checked' : '')
            . ($robotsDisabled ? ' disabled' : '')
            . ' aria-describedby="' . $robotsHelp . '"> Index</label>'
            . '<input type="hidden" name="robots_follow" value="0"'
            . $form . '><label for="blog-editor-robots-follow">'
            . '<input id="blog-editor-robots-follow" name="robots_follow" '
            . 'type="checkbox" value="1"' . $form
            . ($robots->follow() && !$dummyCategoryAssigned ? ' checked' : '')
            . ($robotsDisabled ? ' disabled' : '')
            . ' aria-describedby="' . $robotsHelp . '"> Follow</label>'
            . '<p id="' . $robotsHelp . '" role="note">'
            . ($dummyCategoryAssigned
                ? WebAdminUi::text('La categor&iacute;a interna de pruebas fuerza ', 'Barneko proba-kategoriak aukera hau ezartzen du: ')
                    . '<strong>noindex,nofollow</strong>' . WebAdminUi::text(
                        '. Estos controles permanecen bloqueados mientras est&eacute; asignada.',
                        '. Kontrol hauek blokeatuta egongo dira kategoria esleituta dagoen bitartean.'
                    )
                : WebAdminUi::text(
                    'Index permite mostrar la entrada en buscadores; Follow permite seguir sus enlaces.',
                    'Index aukerak sarrera bilatzaileetan erakusteko aukera ematen du eta Follow aukerak estekak jarraitzekoa.'
                ))
            . '</p></fieldset></div>';
    }

    private function metadataLabel(string $id, string $label, string $hint, string $advice): string
    {
        return '<div class="webadminHelpHeading"><label for="' . $id . '">'
            . $this->escape($label) . '</label>'
            . WebAdminContextHelp::steps($label, [
                $hint,
                html_entity_decode($advice, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ]) . '</div>';
    }

    private function metadataFeedback(
        string $id,
        string $field,
        int $limit,
        string $advice
    ): string {
        return '<p id="' . $id . '" class="blogEditor__fieldFeedback" '
            . 'data-blog-field-feedback="' . $field . '" '
            . 'data-blog-technical-limit="' . $limit . '" '
            . 'aria-live="polite"><span class="webadmin-srOnly">' . $advice . '</span></p>';
    }

    /** @param list<BlogEditorMediaOption> $mediaOptions */
    private function documentEditor(
        BlogDocument $document,
        array $mediaOptions,
        bool $readOnly
    ): string {
        $mediaCatalog = '';
        foreach ($mediaOptions as $option) {
            $mediaCatalog .= '<option value="'
                . $this->escape($option->publicId()) . '"'
                . ($option->thumbnailUrl() === null
                    ? ''
                    : ' data-thumbnail-url="'
                        . $this->escape($option->thumbnailUrl()) . '"')
                . '>'
                . $this->escape($option->label()) . '</option>';
        }

        $summary = '';
        if ($document->version() === BlogDocument::LAYOUT_VERSION) {
            $summary = '<p data-blog-empty-state>' . WebAdminUi::text('Preparando el lienzo visual&hellip;', 'Edizio-eremua prestatzen&hellip;') . '</p>';
        } else {
            foreach ($document->blocks() as $position => $block) {
                $label = $position === 0
                    && ($block['type'] ?? null) === 'image'
                    && ($block['display'] ?? null) === 'cover'
                        ? 'HERO'
                        : (self::blockLabels()[$block['type']] ?? null);
                if ($label === null) {
                    throw new InvalidArgumentException(
                        'Invalid Blog editor document presentation.'
                    );
                }
                $summary .= '<div data-blog-static-block data-block-id="'
                    . $this->escape($block['id']) . '">' . WebAdminUi::text('Bloque', 'Blokea') . ' '
                    . ($position + 1) . ': ' . $label . '</div>';
            }
        }
        if ($summary === '') {
            $summary = '<p data-blog-empty-state>' . WebAdminUi::text(
                'El documento todav&iacute;a no contiene bloques.',
                'Dokumentuak ez du blokerik oraindik.'
            ) . '</p>';
        }

        $buttons = '';
        foreach (self::blockLabels() as $type => $label) {
            if (in_array(
                $type,
                ['heading', 'list', 'callout', 'link'],
                true
            )) {
                continue;
            }
            $disabled = $readOnly
                || ($type === 'image' && $mediaOptions === []);
            $addLabel = $type === 'embed' || ($type === 'video' && WebAdminUi::language() === 'eu')
                ? $label : lcfirst($label);
            $buttons .= '<button type="button" data-blog-add-block="'
                . $type . '"' . ($disabled ? ' disabled' : '')
                . '>' . WebAdminUi::text('A&ntilde;adir', 'Gehitu') . ' ' . $addLabel . '</button>';
        }

        return '<section class="blogEditor__document" '
            . 'aria-labelledby="blog-editor-document-title">'
            . '<h2 id="blog-editor-document-title">' . WebAdminUi::text('Vista del art&iacute;culo', 'Artikuluaren ikuspegia') . '</h2>'
            . '<p class="blogEditor__canvasHelp">' . WebAdminUi::text(
                'Texto re&uacute;ne p&aacute;rrafos, encabezados H2-H6, listas, citas y destacados. El H1 permanece en los datos de la entrada.',
                'Testuak paragrafoak, H2-H6 izenburuak, zerrendak, aipuak eta nabarmenduak biltzen ditu. H1 izenburua sarreraren datuetan dago.'
            ) . '</p>'
            . '<select id="blog-editor-media-catalog" '
            . 'data-blog-media-catalog hidden aria-hidden="true" '
            . 'tabindex="-1">' . $mediaCatalog . '</select>'
            . '<div class="blogEditor__canvas" data-blog-block-list '
            . 'data-max-blocks="' . BlogDocument::MAX_BLOCKS . '">'
            . $summary . '</div>'
            . '<div class="blogEditor__blockToolbar" role="group" '
            . 'aria-label="Continuar construyendo">'
            . '<p>' . WebAdminUi::text('A&ntilde;adir al final', 'Gehitu amaieran') . '</p>' . $buttons . '</div>'
            . '<noscript><p role="status">' . WebAdminUi::text(
                'Sin JavaScript se conservan los bloques actuales sin cambios; los metadatos siguen siendo editables.',
                'JavaScript gabe egungo blokeak bere horretan mantenduko dira. Metadatuak editatu daitezke.'
            ) . '</p></noscript></section>';
    }

    /** @param list<BlogEditorMediaOption> $mediaOptions */
    private function mediaDialog(
        string $basePath,
        #[\SensitiveParameter] string $csrf,
        string $formId,
        array $mediaOptions,
        bool $readOnly,
        bool $canUploadMedia
    ): string {
        if ($readOnly) {
            return '';
        }

        $references = [];
        foreach ($mediaOptions as $option) {
            $references[] = new MediaPickerReference(
                $option->publicId(),
                $option->label(),
                $option->thumbnailUrl()
            );
        }
        $adminBase = substr($basePath, 0, -strlen('/blog')) ?: '/admin';

        return $this->mediaPicker->dialog(
            $adminBase,
            $csrf,
            $formId,
            $references,
            $canUploadMedia
        );
    }

    private function identityFields(BlogPostVariant $variant): string
    {
        return $this->hidden('post', $variant->postPublicId())
            . $this->hidden('locale', $variant->locale())
            . $this->hidden('lock_version', (string) $variant->lockVersion());
    }

    private function hidden(string $name, string $value): string
    {
        return '<input type="hidden" name="' . $name . '" value="'
            . $this->escape($value) . '">';
    }

    private function assertDocumentPresentation(
        BlogPostVariant $variant,
        BlogDocument $document,
        string $canonicalJson,
        ?BlogDraft $presentationDraft = null
    ): void {
        $expected = $this->codec->encode($document);
        $projected = $this->projector->project($document);
        $storedBody = ($presentationDraft ?? $variant->draft())->bodyText();
        if (
            !hash_equals($expected, $canonicalJson)
            || (
                !hash_equals($storedBody, $projected)
                && !hash_equals(
                    $this->normalizeLegacyBodyText($storedBody),
                    $projected
                )
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog editor document presentation.'
            );
        }
    }

    private function normalizeLegacyBodyText(string $bodyText): string
    {
        $bodyText = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $bodyText);
        $paragraphs = preg_split('/\n[ ]*\n+/u', trim($bodyText));
        if (!is_array($paragraphs)) {
            throw new InvalidArgumentException(
                'Invalid Blog editor document presentation.'
            );
        }

        return implode("\n\n", array_values(array_filter(
            array_map('trim', $paragraphs),
            static fn (string $paragraph): bool => $paragraph !== ''
        )));
    }

    /**
     * @param list<BlogEditorMediaOption> $mediaOptions
     * @param list<BlogEditorRevisionSummary> $revisionSummaries
     * @param list<BlogEditorCategoryOption> $categoryOptions
     * @param list<BlogEditorTagOption> $tagOptions
     */
    private function assertOptions(
        array $mediaOptions,
        array $revisionSummaries,
        array $categoryOptions,
        array $tagOptions
    ): void {
        if (
            !array_is_list($mediaOptions)
            || count($mediaOptions) > self::MAX_MEDIA_OPTIONS
            || !array_is_list($revisionSummaries)
            || count($revisionSummaries) > self::MAX_REVISION_SUMMARIES
            || !array_is_list($categoryOptions)
            || count($categoryOptions) > self::MAX_CATEGORY_OPTIONS
            || !array_is_list($tagOptions)
            || count($tagOptions) > self::MAX_TAG_OPTIONS
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog editor presentation options.'
            );
        }

        $mediaIds = [];
        foreach ($mediaOptions as $option) {
            if (
                !$option instanceof BlogEditorMediaOption
                || isset($mediaIds[$option->publicId()])
            ) {
                throw new InvalidArgumentException(
                    'Invalid Blog editor presentation options.'
                );
            }
            $mediaIds[$option->publicId()] = true;
        }

        $revisionIds = [];
        $revisionNumbers = [];
        foreach ($revisionSummaries as $summary) {
            if (
                !$summary instanceof BlogEditorRevisionSummary
                || isset($revisionIds[$summary->revisionPublicId()])
                || isset($revisionNumbers[$summary->revisionNumber()])
            ) {
                throw new InvalidArgumentException(
                    'Invalid Blog editor presentation options.'
                );
            }
            $revisionIds[$summary->revisionPublicId()] = true;
            $revisionNumbers[$summary->revisionNumber()] = true;
        }

        $categoryIds = [];
        foreach ($categoryOptions as $option) {
            if (
                !$option instanceof BlogEditorCategoryOption
                || isset($categoryIds[$option->publicId()])
            ) {
                throw new InvalidArgumentException(
                    'Invalid Blog editor presentation options.'
                );
            }
            $categoryIds[$option->publicId()] = true;
        }

        $tagSlugs = [];
        $previousSlug = null;
        foreach ($tagOptions as $option) {
            if (
                !$option instanceof BlogEditorTagOption
                || isset($tagSlugs[$option->slug()])
                || ($previousSlug !== null
                    && strcmp($previousSlug, $option->slug()) >= 0)
            ) {
                throw new InvalidArgumentException(
                    'Invalid Blog editor presentation options.'
                );
            }
            $tagSlugs[$option->slug()] = true;
            $previousSlug = $option->slug();
        }
    }

    private function assertCsrfPresentation(string $csrf): void
    {
        if (
            $csrf === ''
            || strlen($csrf) > 512
            || preg_match('//u', $csrf) !== 1
            || preg_match('/\p{Cc}/u', $csrf) === 1
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog editor security presentation.'
            );
        }
    }

    private function basePath(string $basePath): string
    {
        $basePath = rtrim($basePath, '/');
        if (
            $basePath === ''
            || strlen($basePath) > 512
            || !str_starts_with($basePath, '/')
            || str_starts_with($basePath, '//')
            || str_contains($basePath, '//')
            || str_contains($basePath, '\\')
            || str_contains($basePath, '?')
            || str_contains($basePath, '#')
            || preg_match('/\s/u', $basePath) === 1
            || preg_match('/%(?![0-9A-Fa-f]{2})/', $basePath) === 1
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog editor base path.'
            );
        }

        $decoded = $basePath;
        $stable = false;
        for ($pass = 0; $pass < 8; ++$pass) {
            if (preg_match('/%(?:2f|5c)/i', $decoded) === 1) {
                throw new InvalidArgumentException(
                    'Invalid Blog editor base path.'
                );
            }
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                $stable = true;
                break;
            }
            $decoded = $next;
        }
        if (
            !$stable
            || preg_match('//u', $decoded) !== 1
            || preg_match('/\p{Cc}/u', $decoded) === 1
            || str_contains($decoded, '//')
            || str_contains($decoded, '\\')
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog editor base path.'
            );
        }
        foreach (explode('/', $decoded) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new InvalidArgumentException(
                    'Invalid Blog editor base path.'
                );
            }
        }

        return $basePath;
    }

    /** @param array<string, string> $parameters */
    private function query(string $path, array $parameters): string
    {
        return $this->escape(
            $path . '?' . http_build_query(
                $parameters,
                '',
                '&',
                PHP_QUERY_RFC3986
            )
        );
    }

    private function path(string $path): string
    {
        return $this->escape($path);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, array<string, string>>
     */
    private function headingDefaults(array $values): array
    {
        $fallback = [
            'preset' => $this->headingPresetCatalog->defaultKey(),
            'font_size' => 'default',
            'font_weight' => 'default',
            'text_color' => 'default',
            'text_align' => 'start',
        ];
        if ($values === []) {
            return array_fill_keys(
                ['h2', 'h3', 'h4', 'h5', 'h6'],
                $fallback
            );
        }
        $keys = array_keys($values);
        sort($keys, SORT_STRING);
        if ($keys !== ['h2', 'h3', 'h4', 'h5', 'h6']) {
            throw new InvalidArgumentException(
                'Invalid Blog heading defaults presentation.'
            );
        }
        foreach ($values as $level => $preference) {
            if (!is_array($preference)) {
                throw new InvalidArgumentException(
                    'Invalid Blog heading defaults presentation.'
                );
            }
            $preferenceKeys = array_keys($preference);
            sort($preferenceKeys, SORT_STRING);
            if (
                $preferenceKeys !== [
                    'font_size',
                    'font_weight',
                    'preset',
                    'text_align',
                    'text_color',
                ]
                || !is_string($preference['preset'] ?? null)
                || !$this->headingPresetCatalog->isAllowed(
                    $preference['preset']
                )
                || !in_array(
                    $preference['font_size'] ?? null,
                    ['default', 'small', 'large', 'xlarge'],
                    true
                )
                || !in_array(
                    $preference['font_weight'] ?? null,
                    ['default', 'regular', 'medium', 'semibold', 'bold'],
                    true
                )
                || !in_array(
                    $preference['text_color'] ?? null,
                    [
                        'default',
                        'color00',
                        'color01',
                        'color02',
                        'color03',
                        'color04',
                        'color05',
                    ],
                    true
                )
                || !in_array(
                    $preference['text_align'] ?? null,
                    ['start', 'center', 'end', 'justify'],
                    true
                )
            ) {
                throw new InvalidArgumentException(
                    'Invalid Blog heading defaults presentation.'
                );
            }
        }

        /** @var array<string, array<string, string>> $values */
        return $values;
    }

    /** @param array<mixed> $value */
    private function jsonAttribute(array $value): string
    {
        return $this->escape((string) json_encode(
            $value,
            JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
        ));
    }

    private function escape(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
            'UTF-8'
        );
    }
}
