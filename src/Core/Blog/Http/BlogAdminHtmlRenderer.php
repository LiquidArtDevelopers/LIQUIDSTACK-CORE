<?php

declare(strict_types=1);

namespace App\Core\Blog\Http;

use App\Core\Blog\Admin\BlogAdminCatalogQuery;
use App\Core\Blog\Analytics\BlogArticleAnalyticsSummary;
use App\Core\Blog\BlogDraft;
use App\Core\Blog\BlogPostSummary;
use App\Core\Blog\BlogPostVariant;
use App\Core\Blog\BlogService;
use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Blog\Seo\BlogSeoScore;
use App\Core\Blog\Seo\BlogUrlResolution;
use App\Core\WebAdmin\Http\WebAdminContextHelp;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Profile\WebAdminPublicProfile;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use App\Core\WebAdmin\Support\UuidGeneratorInterface;
use InvalidArgumentException;

final class BlogAdminHtmlRenderer
{
    private const STATUS_DELETED = 'deleted';

    private readonly WebAdminShellRenderer $shellRenderer;
    private readonly BlogPublicationDateFormatter $dateFormatter;
    private readonly UuidGeneratorInterface $requestIds;

    public function __construct(
        ?WebAdminShellRenderer $shellRenderer = null,
        ?BlogPublicationDateFormatter $dateFormatter = null,
        ?UuidGeneratorInterface $requestIds = null
    ) {
        $this->shellRenderer = $shellRenderer ?? new WebAdminShellRenderer();
        $this->dateFormatter = $dateFormatter
            ?? new BlogPublicationDateFormatter();
        $this->requestIds = $requestIds ?? new RandomUuidV4Generator();
    }

    /**
     * @param list<BlogPostSummary> $summaries
     * @param array<string, string> $publicPaths
     * @param array<string, BlogArticleAnalyticsSummary>
     *     $analyticsByLocalization
     * @param array<string, list<string>> $localesByPost
     * @param array<string, BlogSeoScore> $seoScoresByLocalization
     * @param array<string,array{asset:string,width:int}> $thumbnails
     */
    public function index(
        string $basePath,
        array $summaries,
        bool $canEdit,
        int $offset = 0,
        bool $hasNext = false,
        bool $canPublish = false,
        bool $canViewMedia = false,
        ?WebAdminShellContext $shell = null,
        array $publicPaths = [],
        string $csrf = '',
        bool $canDelete = false,
        bool $canDuplicate = false,
        array $analyticsByLocalization = [],
        bool $showAnalytics = false,
        int $analyticsPeriodDays = 30,
        ?BlogAdminCatalogQuery $catalogQuery = null,
        array $localesByPost = [],
        bool $canAddLocalization = false,
        ?WebAdminPublicProfile $viewerProfile = null,
        array $seoScoresByLocalization = [],
        bool $canBulkPublish = false,
        bool $canManageRobots = false,
        ?BlogConfig $urlConfig = null,
        array $thumbnails = []
    ): string {
        if (
            $offset < 0
            || $offset > BlogService::MAX_LIST_OFFSET
            || count($summaries) > 50
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog pagination presentation.'
            );
        }
        $catalogQuery ??= new BlogAdminCatalogQuery(offset: $offset);
        if (
            $catalogQuery->offset() !== $offset
            || $offset % $catalogQuery->pageSize() !== 0
            || count($summaries) > $catalogQuery->pageSize()
            || (
                $catalogQuery->locale() !== null
                && !array_key_exists($catalogQuery->locale(), $publicPaths)
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog catalog presentation.'
            );
        }
        if (!in_array($analyticsPeriodDays, [7, 30, 90], true)) {
            throw new InvalidArgumentException(
                'Invalid Blog analytics period presentation.'
            );
        }
        $bulkOptions = $this->bulkActionOptions(
            $canDelete,
            $canPublish,
            $canBulkPublish,
            $canDuplicate,
            $canAddLocalization,
            $canManageRobots
        );
        $bulkEnabled = $summaries !== []
            && $csrf !== ''
            && $bulkOptions !== '';
        $rows = '';
        foreach ($summaries as $summary) {
            if (!$summary instanceof BlogPostSummary) {
                throw new InvalidArgumentException(
                    'Invalid Blog summary presentation.'
                );
            }
            $preview = $this->pathWithQuery(
                $basePath,
                $canViewMedia ? '/editor/preview' : '/posts/preview',
                [
                    'post' => $summary->postPublicId(),
                    'locale' => $summary->locale(),
                ]
            );
            $isPublished = $summary->status()
                === BlogPostVariant::PUBLISHED;
            $publicPath = $publicPaths[$summary->locale()] ?? null;
            $slug = $summary->slug();
            if (
                $isPublished
                && is_string($publicPath)
                && $slug !== null
            ) {
                $canonical = $urlConfig?->articlePath($summary->locale(), $slug);
                $viewHref = $canonical === null
                    ? $this->publicArticlePath($publicPath, $slug)
                    : $this->escape($canonical);
                $viewLabel = WebAdminUi::text('Vista web', 'Ikusi webgunean');
            } else {
                $viewHref = $preview;
                $viewLabel = $canViewMedia
                    ? WebAdminUi::text('Vista previa', 'Aurrebista')
                    : WebAdminUi::text('Lectura textual del contenido guardado', 'Gordetako edukia testu gisa irakurri');
            }
            $isPrivatePreview = hash_equals($preview, $viewHref);
            $isImmersivePreview = $isPrivatePreview && $canViewMedia;
            $viewLinkAttributes = '';
            if ($isImmersivePreview) {
                $viewLinkAttributes = ' data-blog-private-preview '
                    . 'data-blog-preview-title="'
                    . $this->escape($summary->h1()) . '"';
            } elseif (!$isPrivatePreview) {
                // Public output is separate; keep WebAdmin open.
                $viewLinkAttributes = ' target="_blank" rel="noopener"';
            }
            $rowTitleId = 'blog-row-title-'
                . $summary->localizationPublicId();
            $actions = '<a class="blogAdminPage__action '
                . 'blogAdminPage__action--view webadminAction webadminAction--secondary" href="' . $viewHref . '"'
                . $viewLinkAttributes
                . ' title="' . $this->escape($viewLabel) . '"'
                . ' aria-label="' . $this->escape($viewLabel) . '"'
                . ' aria-describedby="'
                . $rowTitleId . '">' . $this->actionIcon('view', $viewLabel)
                . '</a>';
            $heading = '<span id="' . $rowTitleId . '">'
                . $this->escape($summary->h1()) . '</span>';
            $canOpenEditor = $canEdit && $canViewMedia;
            $quickPanel = '';
            if ($canOpenEditor) {
                $edit = $this->pathWithQuery($basePath, '/editor', [
                    'post' => $summary->postPublicId(),
                    'locale' => $summary->locale(),
                ]);
                $editLabel = WebAdminUi::text('Editar', 'Editatu');
                $heading = '<a class="blogAdminPage__editTitle webadminAction webadminAction--secondary" href="' . $edit
                    . '" title="' . $this->escape($summary->h1()) . '">' . $heading . '</a>';
                $actions .= '<a class="blogAdminPage__action blogAdminPage__action--edit '
                    . 'webadminAction webadminAction--secondary" href="' . $edit
                    . '" title="' . $editLabel . '" aria-label="' . $editLabel
                    . '" aria-describedby="' . $rowTitleId . '">'
                    . $this->actionIcon('edit', $editLabel) . '</a>';
                if ($csrf !== '') {
                    $quickId = 'blog-quick-' . $summary->localizationPublicId();
                    $quickLabel = WebAdminUi::text('Edición rápida', 'Edizio azkarra');
                    $quickUrl = $this->pathWithQuery($basePath, '/posts/quick-edit', [
                        'post' => $summary->postPublicId(),
                        'locale' => $summary->locale(),
                    ]);
                    $actions .= '<button type="button" class="blogAdminPage__action blogAdminPage__action--quick '
                        . 'webadminAction webadminAction--secondary" hidden data-blog-quick-edit="' . $quickUrl
                        . '" aria-expanded="false" aria-controls="' . $quickId . '" title="' . $quickLabel
                        . '" aria-label="' . $quickLabel . '" aria-describedby="' . $rowTitleId . '">'
                        . $this->actionIcon('quick', $quickLabel) . '</button>';
                    $quickPanel = '<section class="blogAdminPage__quickPanel" id="' . $quickId
                        . '" aria-label="' . $quickLabel . '" aria-describedby="' . $rowTitleId
                        . '" hidden></section>';
                }
            } else {
                $actions .= '<span class="blogAdminPage__readOnly">'
                    . WebAdminUi::text('Solo lectura', 'Irakurtzeko soilik') . '</span>';
            }
            if (!$isPublished && $canPublish && $slug !== null) {
                $urlManager = $this->pathWithQuery(
                    $basePath,
                    '/posts/url',
                    [
                        'post' => $summary->postPublicId(),
                        'locale' => $summary->locale(),
                    ]
                );
                // Keep the optional draft URL action at the leading edge, also in tab order.
                $actions = '<a class="blogAdminPage__action '
                    . 'blogAdminPage__action--url webadminAction webadminAction--secondary" href="' . $urlManager
                    . '" title="' . WebAdminUi::text('Estado URL', 'URLaren egoera') . '" aria-label="' . WebAdminUi::text('Estado URL', 'URLaren egoera')
                    . '" aria-describedby="' . $rowTitleId
                    . '">' . $this->actionIcon('url', WebAdminUi::text('Estado URL', 'URLaren egoera')) . '</a>'
                    . $actions;
            }
            if (
                ($canDuplicate || $canAddLocalization)
                && $canEdit
                && $canViewMedia
                && $csrf !== ''
            ) {
                $actions .= $this->languageCopyFlow(
                    $basePath,
                    $csrf,
                    $summary,
                    $publicPaths,
                    $localesByPost[$summary->postPublicId()]
                        ?? [$summary->locale()],
                    $canDuplicate,
                    $canAddLocalization
                );
            }
            if (
                $canDelete
                && !$isPublished
                && $csrf !== ''
            ) {
                $actions .= $this->variantActionForm(
                    $basePath,
                    '/posts/trash',
                    $csrf,
                    $summary,
                    WebAdminUi::text('Borrar', 'Ezabatu'),
                    'blogAdminPage__action--delete',
                    'trash'
                );
            } elseif ($canPublish && $isPublished && $csrf !== '') {
                $actions .= $this->variantActionForm(
                    $basePath,
                    '/posts/unpublish',
                    $csrf,
                    $summary,
                    WebAdminUi::text('Retirar', 'Argitalpena kendu'),
                    'blogAdminPage__action--retire',
                    'unpublish'
                );
            } elseif ($canDelete && $isPublished) {
                $actions .= '<span class="blogAdminPage__action '
                    . 'blogAdminPage__action--disabled" aria-disabled="true" '
                    . 'title="' . WebAdminUi::text('Borrar: retira primero', 'Ezabatzeko, kendu lehenik argitalpena') . '" '
                    . 'aria-label="' . WebAdminUi::text('Borrar: retira primero', 'Ezabatzeko, kendu lehenik argitalpena') . '" '
                    . 'aria-describedby="' . $rowTitleId . '">'
                    . $this->actionIcon('delete', WebAdminUi::text('Borrar: retira primero', 'Ezabatzeko, kendu lehenik argitalpena'))
                    . '</span>';
            }
            $actions = '<div class="blogAdminPage__rowActions">' . $actions . '</div>';

            $metric = null;
            $analyticsDetails = '';
            if ($showAnalytics) {
                $metric = $analyticsByLocalization[
                    $summary->localizationPublicId()
                ] ?? null;
                if (
                    $metric !== null
                    && !$metric instanceof BlogArticleAnalyticsSummary
                ) {
                    throw new InvalidArgumentException(
                        'Invalid Blog analytics presentation.'
                    );
                }
                $analyticsDetails = $this->analyticsDetails($metric);
            }
            $seoScore = $seoScoresByLocalization[
                $summary->localizationPublicId()
            ] ?? null;
            if ($seoScore !== null && !$seoScore instanceof BlogSeoScore) {
                throw new InvalidArgumentException(
                    'Invalid Blog SEO score presentation.'
                );
            }
            $bulkCell = '';
            if ($bulkEnabled) {
                $bulkValue = implode('|', [
                    $summary->postPublicId(),
                    $summary->locale(),
                    (string) $summary->lockVersion(),
                    $this->requestIds->generateV4(),
                ]);
                $bulkCell = '<label class="blogAdminPage__bulkSelect"><input '
                    . 'type="checkbox" name="items[]" form="blog-admin-bulk-form" '
                    . 'value="' . $this->escape($bulkValue) . '" '
                    . 'aria-label="' . WebAdminUi::text('Seleccionar ', 'Hautatu ') . $this->escape($summary->h1())
                    . '" aria-describedby="' . $rowTitleId
                    . '" data-blog-bulk-item></label>';
            }
            $picture = $canViewMedia ? $this->rowPicture(
                $basePath,
                $thumbnails[$summary->localizationPublicId()] ?? null
            ) : '';
            $metrics = '<div class="blogAdminPage__quickMetrics">'
                . '<span class="blogAdminPage__quickMetric">SEO '
                . ($seoScore === null ? '&mdash;' : '<span class="blogAdminPage__seoScore blogAdminPage__seoScore--'
                    . $this->escape($seoScore->band()) . '">' . $seoScore->percentage() . '%</span>') . '</span>'
                . ($showAnalytics ? '<span class="blogAdminPage__quickMetric">'
                    . WebAdminUi::text('Vistas', 'Ikustaldiak') . ' <strong>'
                    . ($metric?->pageViews() ?? '&mdash;') . '</strong></span>' : '')
                . $this->robotsCell($summary) . '</div>';
            $detailsLabel = $showAnalytics
                ? WebAdminUi::text('Detalles y métricas', 'Xehetasunak eta metrikak')
                : WebAdminUi::text('Detalles', 'Xehetasunak');
            $detailsTitle = htmlentities($detailsLabel, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $rows .= '<li class="blogAdminPage__post">'
                . $this->postSummary(
                    $summary,
                    $bulkCell . $picture . '<div class="blogAdminPage__identity"><h2>' . $heading . '</h2>'
                        . $this->authorSummary($summary) . '</div>',
                    $actions,
                    $viewerProfile,
                    $summary->status(),
                    $metrics
                )
                . '<details class="blogAdminPage__postDetails">'
                . '<summary class="blogAdminPage__action blogAdminPage__action--metrics"'
                . ' title="' . $detailsTitle . '" aria-label="' . $detailsTitle
                . '" aria-describedby="' . $rowTitleId . '">'
                . $this->actionIcon('metrics', $detailsLabel) . '</summary><dl>'
                . '<div><dt>' . WebAdminUi::text('Autor', 'Egilea') . '</dt><dd>' . $this->authorCell($summary) . '</dd></div>'
                . '<div><dt>' . WebAdminUi::text('Categor&iacute;as', 'Kategoriak') . '</dt><dd>' . $this->categoryCell($summary)
                . '</dd></div><div class="blogAdminPage__scoreDetail"><dt>SEO</dt><dd>' . $this->seoScoreCell($seoScore)
                . '</dd></div>'
                . $analyticsDetails . '</dl></details>' . $quickPanel . '</li>';
        }
        $create = $canEdit && $canViewMedia
            ? '<p class="blogAdminPage__primaryAction"><a class="'
                . 'webadminAction webadminAction--primary" href="'
                . $this->path($basePath, '/posts/new')
                . '">' . WebAdminUi::text('Crear art&iacute;culo', 'Sortu artikulua') . '</a></p>'
            : '';
        $trash = $canDelete
            ? '<p class="blogAdminPage__trashLink"><a '
                . 'class="webadminAction webadminAction--secondary" href="'
                . $this->path($basePath, '/trash')
                . '">' . WebAdminUi::text('Ver papelera', 'Ikusi zakarrontzia') . '</a></p>'
            : '';
        $filter = $this->catalogFilter(
            $basePath,
            $catalogQuery,
            $publicPaths,
            $showAnalytics,
            $analyticsPeriodDays
        );
        $preservedQuery = $catalogQuery->queryParameters();
        if ($showAnalytics) {
            $preservedQuery['period'] = (string) $analyticsPeriodDays;
        }
        $bulkToolbar = $bulkEnabled
            ? $this->bulkToolbar(
                $basePath,
                $csrf,
                $bulkOptions,
                $publicPaths
            )
            : '';
        $bulkHeader = $bulkEnabled
            ? '<label class="blogAdminPage__bulkSelect"><input '
                . 'type="checkbox" data-blog-bulk-select-all '
                . 'aria-label="' . WebAdminUi::text(
                    'Seleccionar todos los art&iacute;culos visibles',
                    'Hautatu ikusgai dauden artikulu guztiak'
                ) . '">' . WebAdminUi::text('Todos', 'Guztiak') . '</label>'
            : '';

        return $this->page(
            WebAdminUi::text('Art&iacute;culos del Blog', 'Blogeko artikuluak'),
            '<article class="blogAdminPage blogAdminPage--index" '
            . 'aria-labelledby="blog-admin-title">'
            . '<header class="blogAdminPage__workspaceHeader">'
            . '<p class="blogAdminPage__eyebrow">' . WebAdminUi::text('Contenido · Blog', 'Edukiak · Bloga') . '</p>'
            . '<div class="blogAdminPage__catalogTitle"><h1 id="blog-admin-title">' . WebAdminUi::text('Art&iacute;culos del Blog', 'Blogeko artikuluak') . '</h1>'
            . WebAdminContextHelp::steps(WebAdminUi::text('Ayuda de artículos', 'Artikuluei buruzko laguntza'), [
                WebAdminUi::text(
                    'Busca por título o dirección y filtra por idioma o estado. Cada fila corresponde a una versión del artículo.',
                    'Bilatu izenburuaren edo helbidearen arabera eta iragazi hizkuntza edo egoera erabiliz. Errenkada bakoitza artikuluaren bertsio bat da.'
                ),
                WebAdminUi::text(
                    'La marca verde indica que el artículo está publicado. El triángulo ámbar señala un borrador. Pulsa el ojo para leerlo.',
                    'Marka berdeak artikulua argitaratuta dagoela adierazten du. Hiruki horiak zirriborroa dela adierazten du. Sakatu begia irakurtzeko.'
                ),
                WebAdminUi::text(
                    'Junto al título aparece el nombre visible de quien creó el artículo. Abre los detalles para ver las categorías y las métricas completas.',
                    'Izenburuaren ondoan artikulua sortu duenaren izena ageri da. Ireki xehetasunak kategoriak eta metrika guztiak ikusteko.'
                ),
                WebAdminUi::text(
                    'El porcentaje SEO resume las comprobaciones editoriales. Index indica si se permite indexar esta versión y Follow, si se permite seguir sus enlaces.',
                    'SEO ehunekoak egiaztapenen emaitza laburbiltzen du. Index aukerak bertsio hau indexatzeko baimena adierazten du, eta Follow aukerak, estekei jarraitzekoa.'
                ),
                WebAdminUi::text(
                    'Para borrar un artículo publicado, retíralo primero. Solo los borradores se pueden mover a la papelera.',
                    'Argitaratutako artikulu bat ezabatzeko, kendu lehenik argitalpena. Zirriborroak soilik eraman daitezke zakarrontzira.'
                ),
            ]) . '</div>'
            . '<div class="blogAdminPage__headerActions">' . $create
            . $trash . '</div></header>'
            . $this->shellRenderer->blogTabs($shell)
            . '<div class="blogAdminPage__catalogPanel">'
            . $filter
            . '<p data-blog-admin-filter-status role="status" '
            . 'aria-live="polite" hidden></p>'
            . '<div id="blog-admin-results" data-blog-admin-results '
            . 'data-blog-admin-result-count="' . count($summaries) . '">'
            . ($rows === ''
                ? $this->emptyCatalog($catalogQuery, $create !== '')
                : '<div class="blogAdminPage__listTools">'
                . $bulkHeader . $bulkToolbar
                . $this->sorting($basePath, $catalogQuery, $preservedQuery)
                . '</div><div role="region" aria-label="' . WebAdminUi::text('Variantes editoriales', 'Artikuluen bertsioak') . '" tabindex="-1">'
                . '<ul class="blogAdminPage__posts" role="list">' . $rows . '</ul></div>')
            . $this->pagination(
                $basePath,
                $offset,
                $hasNext,
                $preservedQuery,
                $catalogQuery->pageSize()
            )
            . '</div></div>'
            . '</article>',
            $basePath,
            '/blog',
            $shell
        );
    }

    /**
     * @param list<array{title: string, locale: string, state: string, message: string, href: ?string, link_label: ?string}> $results
     */
    public function bulkResults(
        string $basePath,
        string $actionLabel,
        array $results,
        ?WebAdminShellContext $shell = null
    ): string {
        if ($results === [] || count($results) > BlogAdminRequestPolicy::MAX_BULK_ITEMS) {
            throw new InvalidArgumentException(
                'Invalid Blog bulk result presentation.'
            );
        }
        $items = '';
        $successful = 0;
        foreach ($results as $result) {
            if (
                !is_array($result)
                || !is_string($result['title'] ?? null)
                || !is_string($result['locale'] ?? null)
                || !is_string($result['state'] ?? null)
                || !in_array($result['state'], ['success', 'warning', 'error'], true)
                || !is_string($result['message'] ?? null)
                || !array_key_exists('href', $result)
                || !array_key_exists('link_label', $result)
                || ($result['href'] !== null
                    && (!is_string($result['href'])
                        || !str_starts_with($result['href'], '/')))
                || ($result['link_label'] !== null
                    && !is_string($result['link_label']))
            ) {
                throw new InvalidArgumentException(
                    'Invalid Blog bulk result presentation.'
                );
            }
            if ($result['state'] === 'success') {
                ++$successful;
            }
            $link = $result['href'] === null
                ? ''
                : '<a class="webadminAction webadminAction--secondary" href="' . $this->escape($result['href']) . '">'
                    . $this->escape((string) $result['link_label']) . '</a>';
            $items .= '<li class="blogAdminPage__bulkResult '
                . 'blogAdminPage__bulkResult--' . $result['state'] . '">'
                . '<strong>' . $this->escape($result['title']) . '</strong> '
                . BlogLocaleHtmlRenderer::badge($result['locale'])
                . '<p>' . $this->escape($result['message']) . '</p>'
                . $link . '</li>';
        }

        return $this->page(
            'Resultado de acciones masivas',
            '<article class="blogAdminPage" '
            . 'aria-labelledby="blog-bulk-results-title">'
            . '<h1 id="blog-bulk-results-title">'
            . $this->escape($actionLabel) . '</h1>'
            . '<p role="status">' . $successful . ' de ' . count($results)
            . ' variantes completadas sin incidencias.</p>'
            . '<ul class="blogAdminPage__bulkResults">' . $items . '</ul>'
            . $this->backToBlog($basePath) . '</article>',
            $basePath,
            '/blog',
            $shell
        );
    }

    private function emptyCatalog(BlogAdminCatalogQuery $query, bool $canCreate): string
    {
        if ($query->hasFilters()) {
            $heading = WebAdminUi::text('No hay art&iacute;culos que coincidan con los filtros.', 'Ez dago iragazkiekin bat datorren artikulurik.');
            $hint = WebAdminUi::text('Prueba con otro t&iacute;tulo o limpia los filtros.', 'Saiatu beste izenburu batekin edo garbitu iragazkiak.');
        } elseif ($query->offset() > 0) {
            $heading = WebAdminUi::text('No hay art&iacute;culos en esta p&aacute;gina.', 'Ez dago artikulurik orrialde honetan.');
            $hint = WebAdminUi::text('Vuelve a la p&aacute;gina anterior.', 'Itzuli aurreko orrialdera.');
        } else {
            $heading = WebAdminUi::text('No hay art&iacute;culos.', 'Ez dago artikulurik.');
            $hint = $canCreate
                ? WebAdminUi::text('Pulsa «Crear art&iacute;culo» para empezar un borrador.', 'Sakatu «Sortu artikulua» zirriborro bat hasteko.')
                : WebAdminUi::text(
                    'Aqu&iacute; aparecer&aacute;n los art&iacute;culos que puedas consultar.',
                    'Hemen agertuko dira kontsulta ditzakezun artikuluak.'
                );
        }

        return '<div class="blogAdminPage__empty" role="region" tabindex="-1" '
            . 'aria-labelledby="blog-empty-title"><h2 id="blog-empty-title">'
            . $heading . '</h2><p>' . $hint . '</p></div>';
    }

    private function bulkActionOptions(
        bool $canDelete,
        bool $canPublish,
        bool $canBulkPublish,
        bool $canDuplicate,
        bool $canAddLocalization,
        bool $canManageRobots
    ): string {
        $options = '';
        $append = static function (
            string $value,
            string $label
        ) use (&$options): void {
            $options .= '<option value="' . $value . '">' . $label
                . '</option>';
        };
        if ($canBulkPublish) {
            $append(BlogAdminRequestPolicy::BULK_PUBLISH, WebAdminUi::text('Publicar', 'Argitaratu'));
        }
        if ($canPublish) {
            $append(
                BlogAdminRequestPolicy::BULK_UNPUBLISH,
                WebAdminUi::text('Pasar a borrador', 'Zirriborro bihurtu')
            );
        }
        if ($canDuplicate) {
            $append(BlogAdminRequestPolicy::BULK_DUPLICATE, WebAdminUi::text('Duplicar', 'Bikoiztu'));
        }
        if ($canAddLocalization) {
            $append(
                BlogAdminRequestPolicy::BULK_ADD_LOCALE,
                WebAdminUi::text('A&ntilde;adir idioma', 'Gehitu hizkuntza')
            );
        }
        if ($canManageRobots) {
            $append(
                BlogAdminRequestPolicy::BULK_ROBOTS,
                WebAdminUi::text('Cambiar Index / Follow', 'Aldatu Index / Follow')
            );
        }
        if ($canDelete) {
            $append(
                BlogAdminRequestPolicy::BULK_TRASH,
                WebAdminUi::text('Mover borradores a la papelera', 'Eraman zirriborroak zakarrontzira')
            );
        }

        return $options;
    }

    /** @param array<string, string> $publicPaths */
    private function bulkToolbar(
        string $basePath,
        string $csrf,
        string $actionOptions,
        array $publicPaths
    ): string {
        return '<details class="blogAdminPage__bulkActions">'
            . '<summary class="webadminAction webadminAction--secondary webadminAction--compact">' . WebAdminUi::text('Acciones en lote', 'Taldeko ekintzak') . ' <span class="blogAdminPage__bulkCount" '
            . 'role="status" aria-live="polite">(<strong data-blog-bulk-count>0</strong>'
            . '<span class="webadmin-srOnly">' . WebAdminUi::text(' seleccionados', ' hautatuta') . '</span>)</span></summary>'
            . '<form id="blog-admin-bulk-form" '
            . 'class="blogAdminPage__bulkToolbar" method="post" action="'
            . $this->path($basePath, '/posts/bulk')
            . '" data-blog-bulk-form>'
            . $this->csrfInput($csrf)
            . '<div><label for="blog-bulk-action">' . WebAdminUi::text('Acci&oacute;n para la selecci&oacute;n', 'Hautatutakoen ekintza') . '</label><select id="blog-bulk-action" '
            . 'name="action" data-blog-bulk-action>' . $actionOptions
            . '</select></div>'
            . '<div data-blog-bulk-locale>'
            . BlogLocaleHtmlRenderer::choices(
                $publicPaths,
                'blog-bulk-locale',
                WebAdminUi::text('Idioma que se añadirá', 'Gehitu beharreko hizkuntza'),
                selected: array_key_first($publicPaths),
                name: 'destination_locale'
            ) . '</div>'
            . '<fieldset data-blog-bulk-robots><legend>' . WebAdminUi::text('Directivas robots', 'Roboten jarraibideak') . '</legend><div><label for="blog-bulk-index">'
            . WebAdminUi::text('Indexaci&oacute;n', 'Indexazioa') . '</label><select id="blog-bulk-index" '
            . 'name="robots_index"><option value="1">Index</option>'
            . '<option value="0">Noindex</option></select></div>'
            . '<div><label for="blog-bulk-follow">' . WebAdminUi::text('Seguimiento', 'Jarraipena') . '</label>'
            . '<select id="blog-bulk-follow" name="robots_follow">'
            . '<option value="1">Follow</option><option value="0">'
            . 'Nofollow</option></select></div></fieldset>'
            . '<button class="webadminAction '
            . 'webadminAction--primary" type="submit" '
            . 'data-blog-bulk-submit>' . WebAdminUi::text('Aplicar acci&oacute;n', 'Aplikatu ekintza') . '</button>'
            . '</form></details>';
    }

    /** @param list<BlogPostSummary> $summaries */
    public function trash(
        string $basePath,
        array $summaries,
        int $offset,
        bool $hasNext,
        string $csrf,
        ?WebAdminShellContext $shell = null,
        ?WebAdminPublicProfile $viewerProfile = null
    ): string {
        if (
            $offset < 0
            || $offset > BlogService::MAX_LIST_OFFSET
            || $offset % BlogService::DEFAULT_LIST_LIMIT !== 0
            || count($summaries) > BlogService::DEFAULT_LIST_LIMIT
            || $csrf === ''
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog trash presentation.'
            );
        }

        $rows = '';
        foreach ($summaries as $summary) {
            if (!$summary instanceof BlogPostSummary) {
                throw new InvalidArgumentException(
                    'Invalid Blog trash summary presentation.'
                );
            }
            $restore = $this->variantActionForm(
                $basePath,
                '/posts/restore',
                $csrf,
                $summary,
                'Restaurar',
                'blogAdminPage__action--edit'
            );
            $rows .= '<li class="blogAdminPage__post">'
                . $this->postSummary(
                    $summary,
                    '<h2 id="blog-row-title-' . $summary->localizationPublicId()
                        . '">' . $this->escape($summary->h1()) . '</h2>',
                    '<div class="blogAdminPage__rowActions">' . $restore . '</div>',
                    $viewerProfile,
                    self::STATUS_DELETED
                ) . '</li>';
        }
        return $this->page(
            'Papelera del Blog',
            '<article class="blogAdminPage blogAdminPage--index" '
            . 'aria-labelledby="blog-trash-title">'
            . '<h1 id="blog-trash-title">Papelera del Blog</h1>'
            . '<p>Los borradores eliminados no se muestran en la web ni en '
            . 'el listado editorial y pueden recuperarse desde aqu&iacute;.</p>'
            . ($rows === ''
                ? '<p class="blogAdminPage__empty">La papelera est&aacute; vac&iacute;a.</p>'
                : '<ul class="blogAdminPage__posts" role="list" '
                . 'aria-label="Borradores eliminados">' . $rows . '</ul>')
            . $this->paginationForPath(
                $basePath . '/trash',
                $offset,
                $hasNext
            )
            . $this->backToBlog($basePath)
            . '</article>',
            $basePath,
            '/blog/trash',
            $shell
        );
    }

    /** @param array{asset:string,width:int}|null $thumbnail */
    private function rowPicture(string $basePath, ?array $thumbnail): string
    {
        $image = '';
        if ($thumbnail !== null) {
            $url = $this->pathWithQuery($this->webAdminBasePath($basePath), '/media/file', [
                'asset' => $thumbnail['asset'],
                'width' => (string) $thumbnail['width'],
            ]);
            $image = '<img src="' . $url . '" width="72" height="54" alt="" loading="lazy" decoding="async">';
        }
        return '<span class="blogAdminPage__cover" aria-hidden="true">'
            . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" width="23" height="23">'
            . '<rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="2"/>'
            . '<path d="m4 18 5-4 3 2 4-5 5 5"/></svg>' . $image . '</span>';
    }

    private function postSummary(
        BlogPostSummary $summary,
        string $heading,
        string $actions,
        ?WebAdminPublicProfile $viewerProfile,
        string $status,
        string $metrics = ''
    ): string {
        return '<div class="blogAdminPage__postMain">'
            . '<div class="blogAdminPage__postHeading">' . $heading . '</div>'
            . '<div class="blogAdminPage__postMeta">'
            . BlogLocaleHtmlRenderer::badge($summary->locale())
            . $this->postStatus($status)
            . '<span><span class="webadmin-srOnly">' . WebAdminUi::text('Actualizado', 'Eguneratuta') . ' </span>'
            . $this->escape($this->adminDate($summary->updatedAt(), $viewerProfile))
            . '</span></div>' . $metrics . $actions . '</div>';
    }

    private function adminDate(
        \DateTimeImmutable $date,
        ?WebAdminPublicProfile $viewerProfile
    ): string {
        // An installation without WebAdmin profile preferences keeps the
        // additive legacy presentation. Once the profile feature exists,
        // its explicit IANA zone (or its visible UTC fallback) is canonical.
        if ($viewerProfile === null) {
            return $date->format('Y-m-d H:i');
        }

        return $this->dateFormatter->formatCompactDate(
            $date,
            'es',
            $viewerProfile
        );
    }

    private function publicArticlePath(string $publicPath, string $slug): string
    {
        return $this->escape(
            rtrim($publicPath, '/') . '/' . rawurlencode($slug)
        );
    }

    private function variantActionForm(
        string $basePath,
        string $suffix,
        string $csrf,
        BlogPostSummary $summary,
        string $label,
        string $modifier,
        ?string $confirmation = null
    ): string {
        if (
            $confirmation !== null
            && !in_array($confirmation, ['trash', 'unpublish'], true)
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog action confirmation presentation.'
            );
        }
        $attributes = $confirmation === null
            ? ''
            : ' data-blog-confirm-form data-blog-confirm-action="'
                . $confirmation . '" data-blog-title="'
                . $this->escape($summary->h1()) . '"';

        return '<form class="blogAdminPage__inlineAction" method="post" '
            . 'action="' . $this->path($basePath, $suffix) . '"'
            . $attributes . '>'
            . $this->csrfInput($csrf)
            . '<input type="hidden" name="post" value="'
            . $this->escape($summary->postPublicId()) . '">'
            . '<input type="hidden" name="locale" value="'
            . $this->escape($summary->locale()) . '">'
            . '<input type="hidden" name="lock_version" value="'
            . $summary->lockVersion() . '">'
            . '<button class="blogAdminPage__action ' . $modifier
            . ' webadminAction webadminAction--'
            . ($confirmation === 'trash' ? 'danger' : 'secondary')
            . '" type="submit" title="' . $this->escape($label)
            . '" aria-label="' . $this->escape($label)
            . '" aria-describedby="blog-row-title-'
            . $summary->localizationPublicId() . '">'
            . $this->actionIcon(
                $confirmation === 'trash'
                    ? 'delete'
                    : ($confirmation === 'unpublish' ? 'retire' : 'restore'),
                $label
            )
            . '</button></form>';
    }

    /**
     * @param array<string, string> $publicPaths
     * @param list<string> $existingLocales
     */
    private function languageCopyFlow(
        string $basePath,
        string $csrf,
        BlogPostSummary $summary,
        array $publicPaths,
        array $existingLocales,
        bool $canDuplicate,
        bool $canAddLocalization
    ): string {
        if (!array_is_list($existingLocales)) {
            throw new InvalidArgumentException(
                'Invalid Blog aggregate locale presentation.'
            );
        }
        $existing = [];
        foreach ($existingLocales as $locale) {
            if (
                !is_string($locale)
                || preg_match(
                    '/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/',
                    $locale
                ) !== 1
                || isset($existing[$locale])
            ) {
                throw new InvalidArgumentException(
                    'Invalid Blog aggregate locale presentation.'
                );
            }
            $existing[$locale] = true;
        }
        $existing[$summary->locale()] = true;

        $flowId = $summary->localizationPublicId();
        $titleId = 'blog-language-title-' . $flowId;
        $descriptionId = 'blog-language-description-' . $flowId;
        $outcomeId = 'blog-language-outcome-' . $flowId;
        $options = '';
        $enabledOptions = 0;
        foreach ($publicPaths as $locale => $publicPath) {
            if (
                !is_string($locale)
                || preg_match(
                    '/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/',
                    $locale
                ) !== 1
                || !is_string($publicPath)
            ) {
                throw new InvalidArgumentException(
                    'Invalid Blog language copy presentation.'
                );
            }
            $label = BlogLocalePresentation::label($locale);
            $isIndependentPost = $locale === $summary->locale();
            $alreadyExists = isset($existing[$locale]);
            $enabled = $isIndependentPost
                ? $canDuplicate
                : (!$alreadyExists && $canAddLocalization);
            if ($enabled) {
                $enabledOptions++;
            }
            if ($isIndependentPost) {
                $help = $enabled
                    ? WebAdminUi::text(
                        'Crea otro art&iacute;culo independiente y conserva las categor&iacute;as actuales.',
                        'Beste artikulu bat sortzen du, uneko kategoriak mantenduta.'
                    )
                    : WebAdminUi::text(
                        'La copia independiente requiere permiso para conservar las categor&iacute;as actuales.',
                        'Kopia independentea egiteko, uneko kategoriak mantentzeko baimena behar da.'
                    );
                $outcome = WebAdminUi::text('Se creará un artículo independiente en ', 'Artikulu independente bat sortuko da. Hizkuntza: ')
                    . $label . WebAdminUi::text('. La publicación actual no cambiará.', '. Uneko argitalpena ez da aldatuko.');
                $submitLabel = WebAdminUi::text('Crear artículo independiente', 'Sortu artikulu independentea');
            } elseif ($alreadyExists) {
                $help = WebAdminUi::text(
                    'Ya existe una variante activa o en la Papelera; rest&aacute;urala si procede.',
                    'Bertsio bat aktibo dago edo zakarrontzian dago. Behar izanez gero, leheneratu.'
                );
                $outcome = WebAdminUi::text(
                    'Este idioma ya tiene una variante activa o en la Papelera.',
                    'Hizkuntza honetako bertsioa aktibo dago edo zakarrontzian dago.'
                );
                $submitLabel = WebAdminUi::text('Variante ya existente', 'Bertsioa badago');
            } else {
                $help = $enabled
                    ? WebAdminUi::text('A&ntilde;ade una variante privada al art&iacute;culo actual.', 'Bertsio pribatu bat gehitzen dio uneko artikuluari.')
                    : WebAdminUi::text('No tienes permiso para a&ntilde;adir esta variante.', 'Ez duzu bertsio hau gehitzeko baimenik.');
                $outcome = WebAdminUi::text('Se añadirá una variante privada en ', 'Bertsio pribatu bat gehituko da. Hizkuntza: ')
                    . $label . WebAdminUi::text('. La publicación actual no cambiará.', '. Uneko argitalpena ez da aldatuko.');
                $submitLabel = WebAdminUi::text('Añadir ', 'Gehitu ') . $label;
            }
            $helpId = 'blog-language-help-' . $flowId . '-'
                . str_replace('-', '_', $locale);
            $nameId = 'blog-language-name-' . $flowId . '-'
                . str_replace('-', '_', $locale);
            $operationId = $this->requestIds->generateV4();
            $state = $isIndependentPost ? 'source' : ($alreadyExists ? 'existing' : 'missing');
            $options .= '<label class="blogAdminPage__languageOption" '
                . 'data-translation="' . $state . '" title="' . $this->escape($label) . '">'
                . '<input type="radio" name="destination_locale" value="'
                . $this->escape($locale) . '" required aria-labelledby="'
                . $nameId . '" aria-describedby="' . $helpId
                . '" data-blog-language-outcome="'
                . $this->escape($outcome) . '" '
                . 'data-blog-language-submit-label="'
                . $this->escape($submitLabel) . '" '
                . 'data-blog-language-operation-id="'
                . $this->escape($operationId) . '"'
                . ($enabled ? '' : ' disabled') . '>'
                . BlogLocaleHtmlRenderer::badge($locale, $nameId)
                . '<small id="' . $helpId . '">' . $help . '</small>'
                . '</label>';
        }
        if ($enabledOptions === 0) {
            return '';
        }

        return '<details class="blogAdminPage__languageFlow" '
            . 'data-blog-language-flow>'
            . '<summary class="blogAdminPage__action '
            . 'blogAdminPage__action--duplicate webadminAction webadminAction--secondary" '
            . 'title="' . WebAdminUi::text('Duplicar o a&ntilde;adir idioma', 'Bikoiztu edo gehitu hizkuntza') . '" '
            . 'aria-label="' . WebAdminUi::text('Duplicar o a&ntilde;adir idioma', 'Bikoiztu edo gehitu hizkuntza') . '" '
            . 'aria-describedby="blog-row-title-'
            . $summary->localizationPublicId() . '">'
            . $this->actionIcon('duplicate', WebAdminUi::text('Duplicar o añadir idioma', 'Bikoiztu edo gehitu hizkuntza'))
            . '</summary>'
            . '<div class="blogAdminPage__languagePanel" '
            . 'data-blog-language-panel>'
            . '<h2 id="' . $titleId . '">' . WebAdminUi::text('Duplicar o a&ntilde;adir idioma', 'Bikoiztu edo gehitu hizkuntza') . '</h2>'
            . '<p id="' . $descriptionId . '">' . WebAdminUi::text(
                'Elige un destino. Siempre se crear&aacute; un borrador privado nuevo; el contenido publicado y su historial no se modifican.',
                'Aukeratu helburua. Zirriborro pribatu berri bat sortuko da. Argitaratutako edukia eta haren historia ez dira aldatuko.'
            ) . '</p>'
            . '<form method="post" action="'
            . $this->path($basePath, '/posts/duplicate') . '" '
            . 'aria-describedby="' . $descriptionId . ' ' . $outcomeId . '" '
            . 'data-blog-language-form>'
            . $this->csrfInput($csrf)
            . '<input type="hidden" name="post" value="'
            . $this->escape($summary->postPublicId()) . '">'
            . '<input type="hidden" name="locale" value="'
            . $this->escape($summary->locale()) . '">'
            . '<input type="hidden" name="lock_version" value="'
            . $summary->lockVersion() . '">'
            . '<input type="hidden" name="operation_id" value="'
            . $this->escape($this->requestIds->generateV4()) . '" '
            . 'data-blog-language-operation>'
            . '<fieldset><legend>' . WebAdminUi::text('Idioma de destino', 'Helburuko hizkuntza') . '</legend>'
            . '<div class="blogAdminPage__languageOptions">' . $options
            . '</div></fieldset>'
            . '<p id="' . $outcomeId . '" role="status" aria-live="polite" '
            . 'data-blog-language-outcome-status>' . WebAdminUi::text(
                'Selecciona un idioma para confirmar el destino.',
                'Hautatu hizkuntza bat helburua berresteko.'
            ) . '</p>'
            . '<div class="blogAdminPage__languageActions '
            . 'webadminActionGroup">'
            . '<button class="webadminAction webadminAction--secondary" '
            . 'type="button" hidden data-blog-language-close>'
            . WebAdminUi::text('Cancelar', 'Utzi') . '</button>'
            . '<button class="webadminAction webadminAction--primary" '
            . 'type="submit" data-blog-language-submit>' . WebAdminUi::text('Crear borrador', 'Sortu zirriborroa') . '</button></div></form></div></details>';
    }

    /** @param array<string, string> $preservedQuery */
    private function sorting(
        string $basePath,
        BlogAdminCatalogQuery $query,
        array $preservedQuery
    ): string {
        $labels = [
            BlogAdminCatalogQuery::SORT_TITLE => WebAdminUi::text('T&iacute;tulo', 'Izenburua'),
            BlogAdminCatalogQuery::SORT_LOCALE => WebAdminUi::text('Idioma', 'Hizkuntza'),
            BlogAdminCatalogQuery::SORT_STATUS => WebAdminUi::text('Estado', 'Egoera'),
            BlogAdminCatalogQuery::SORT_AUTHOR => WebAdminUi::text('Autor', 'Egilea'),
            BlogAdminCatalogQuery::SORT_ROBOTS => 'Index / Follow',
            BlogAdminCatalogQuery::SORT_UPDATED => WebAdminUi::text('Actualizado', 'Eguneratuta'),
        ];
        $links = '';
        foreach ($labels as $sort => $label) {
            $links .= $this->sortLink($basePath, $label, $sort, $query, $preservedQuery);
        }

        $ascending = $query->direction() === BlogAdminCatalogQuery::DIRECTION_ASC;
        return '<details class="blogAdminPage__sorting"><summary class="webadminAction webadminAction--secondary webadminAction--compact">' . WebAdminUi::text('Ordenar por ', 'Ordenatu honen arabera: ')
            . $labels[$query->sort()] . ' <span aria-hidden="true">'
            . ($ascending ? '&#8593;' : '&#8595;') . '</span>'
            . '<span class="webadmin-srOnly">'
            . ($ascending ? WebAdminUi::text(' ascendente', ' gorantz') : WebAdminUi::text(' descendente', ' beherantz'))
            . '</span></summary><div>' . $links . '</div></details>';
    }

    /** @param array<string, string> $preservedQuery */
    private function sortLink(
        string $basePath,
        string $label,
        string $sort,
        BlogAdminCatalogQuery $query,
        array $preservedQuery
    ): string {
        $active = $query->sort() === $sort;
        $direction = $active
            ? ($query->direction() === BlogAdminCatalogQuery::DIRECTION_ASC
                ? BlogAdminCatalogQuery::DIRECTION_DESC
                : BlogAdminCatalogQuery::DIRECTION_ASC)
            : ($sort === BlogAdminCatalogQuery::SORT_UPDATED
                || $sort === BlogAdminCatalogQuery::SORT_ROBOTS
                    ? BlogAdminCatalogQuery::DIRECTION_DESC
                    : BlogAdminCatalogQuery::DIRECTION_ASC);
        $parameters = $preservedQuery;
        unset($parameters['offset']);
        $parameters['sort'] = $sort;
        $parameters['dir'] = $direction;
        $ascending = $direction === BlogAdminCatalogQuery::DIRECTION_ASC;
        $title = WebAdminUi::text('Ordenar por ', 'Ordenatu honen arabera: ') . html_entity_decode($label, ENT_QUOTES | ENT_HTML5)
            . ($ascending ? WebAdminUi::text(' ascendente', ' gorantz') : WebAdminUi::text(' descendente', ' beherantz'));

        return '<a class="blogAdminPage__sort webadminAction webadminAction--secondary webadminAction--compact" href="'
            . $this->pathWithQuery($basePath, '', $parameters)
            . '" data-blog-admin-sort title="' . $this->escape($title)
            . '" aria-label="' . $this->escape($title) . '"'
            . ($active ? ' aria-current="true"' : '') . '>'
            . '<span>' . $label . '</span><span aria-hidden="true">'
            . ($ascending ? '&#8593;' : '&#8595;') . '</span></a>';
    }

    /** @param array<string, string> $publicPaths */
    private function catalogFilter(
        string $basePath,
        BlogAdminCatalogQuery $query,
        array $publicPaths,
        bool $showAnalytics,
        int $periodDays
    ): string {
        $statusOptions = '<option value=""'
            . ($query->status() === null ? ' selected' : '')
            . '>' . WebAdminUi::text('Todos', 'Guztiak') . '</option>';
        foreach ([
            BlogPostVariant::DRAFT => WebAdminUi::text('Borrador', 'Zirriborroa'),
            BlogPostVariant::PUBLISHED => WebAdminUi::text('Publicado', 'Argitaratuta'),
        ] as $status => $label) {
            $statusOptions .= '<option value="' . $status . '"'
                . ($query->status() === $status ? ' selected' : '') . '>'
                . $label . '</option>';
        }

        $analyticsField = '';
        $analyticsNotices = '';
        if ($showAnalytics) {
            $periodOptions = '';
            foreach ([7, 30, 90] as $days) {
                $periodOptions .= '<option value="' . $days . '"'
                    . ($days === $periodDays ? ' selected' : '') . '>'
                    . $days . WebAdminUi::text(' d&iacute;as', ' egun') . '</option>';
            }
            $analyticsField = '<div><label for="blog-analytics-period">'
                . WebAdminUi::text('M&eacute;tricas', 'Metrikak') . '</label>'
                . '<select id="blog-analytics-period" name="period">'
                . $periodOptions . '</select></div>';
            $analyticsNotices = '<details class="blogAdminPage__help">'
                . '<summary>' . WebAdminUi::text('C&oacute;mo se miden las visitas', 'Nola neurtzen dira bisitak?') . '</summary>'
                . '<p class="blogAdminPage__analyticsNotice">'
                . WebAdminUi::text(
                    'Datos propios de visitantes que han aceptado la medici&oacute;n anal&iacute;tica. La identificaci&oacute;n es seud&oacute;nima por navegador; no se guarda la IP.',
                    'Neurketa analitikoa onartu duten bisitarien datuak dira. Nabigatzaile bakoitza ezizen batez identifikatzen da. IP helbidea ez da gordetzen.'
                ) . '</p>'
                . '<p class="blogAdminPage__analyticsNotice" '
                . 'id="blog-analytics-bounce-help"><strong>' . WebAdminUi::text('Rebote del Blog', 'Blogeko errebotea') . ':</strong>' . WebAdminUi::text(
                    ' sesiones de entrada sin m&aacute;s de 10 segundos de interacci&oacute;n ni una segunda p&aacute;gina vista.',
                    ' gehienez 10 segundoz elkarreragin duten eta bigarren orrialderik ikusi ez duten sarrerako saioak.'
                ) . '</p></details>';
        }

        $pageSizeOptions = '';
        foreach (BlogAdminCatalogQuery::pageSizes() as $pageSize) {
            $pageSizeOptions .= '<option value="' . $pageSize . '"'
                . ($query->pageSize() === $pageSize ? ' selected' : '') . '>'
                . $pageSize . '</option>';
        }

        return '<form id="blog-admin-filter-form" '
            . 'class="blogAdminPage__analyticsFilter" method="get" '
            . 'action="' . $this->path($basePath, '') . '" '
            . 'data-blog-admin-filter-form>'
            . '<div><label for="blog-admin-search">' . WebAdminUi::text(
                'Buscar por t&iacute;tulo o slug',
                'Bilatu izenburuaren edo slugaren arabera'
            ) . '</label><input id="blog-admin-search" '
            . 'type="search" name="q" value="'
            . $this->escape($query->search() ?? '') . '" minlength="'
            . BlogAdminCatalogQuery::MIN_SEARCH_CHARACTERS . '" maxlength="'
            . BlogAdminCatalogQuery::MAX_SEARCH_CHARACTERS . '" '
            . 'autocomplete="off" aria-controls="blog-admin-results" '
            . 'data-blog-admin-live-search></div>'
            . '<div><label for="blog-admin-status">' . WebAdminUi::text('Estado', 'Egoera') . '</label>'
            . '<select id="blog-admin-status" name="status" '
            . 'aria-controls="blog-admin-results">' . $statusOptions
            . '</select></div>'
            . BlogLocaleHtmlRenderer::choices(
                $publicPaths,
                'blog-admin-locale',
                WebAdminUi::text('Idioma', 'Hizkuntza'),
                selected: $query->locale(),
                filter: true,
                showPaths: false
            )
            . '<div><label for="blog-admin-page-size">' . WebAdminUi::text('Por p&aacute;gina', 'Orrialdeko') . '</label>'
            . '<select id="blog-admin-page-size" '
            . 'name="per_page" aria-controls="blog-admin-results">'
            . $pageSizeOptions . '</select></div>'
            . '<input type="hidden" name="sort" value="'
            . $this->escape($query->sort()) . '">'
            . '<input type="hidden" name="dir" value="'
            . $this->escape($query->direction()) . '">'
            . $analyticsField
            . '<div class="blogAdminPage__filterActions">'
            . '<button class="webadminAction webadminAction--primary" '
            . 'type="submit">' . WebAdminUi::text('Aplicar filtros', 'Aplikatu iragazkiak') . '</button>'
            . '<a class="webadminAction webadminAction--secondary" href="'
            . $this->path($basePath, '')
            . '" data-blog-admin-filter-reset>' . WebAdminUi::text('Limpiar filtros', 'Garbitu iragazkiak') . '</a></div></form>'
            . '<div class="blogAdminPage__guides">'
            . '<details class="blogAdminPage__help"><summary>'
            . WebAdminUi::text('Publicar, retirar y recuperar art&iacute;culos', 'Artikuluak argitaratu, kendu eta berreskuratu') . '</summary>'
            . '<p><strong>' . WebAdminUi::text('Retirar', 'Argitalpena kendu') . '</strong>' . WebAdminUi::text(
                ' despublica y conserva contenido, revisiones y opci&oacute;n de republicar. ',
                ' aukerak edukia, berrikuspenak eta berriz argitaratzeko aukera gordetzen ditu. '
            )
            . '<strong>' . WebAdminUi::text('Borrar', 'Ezabatu') . '</strong>' . WebAdminUi::text(
                ' solo mueve un borrador a una papelera recuperable.',
                ' aukerak zirriborroa zakarrontzira eramaten du eta gero berreskura daiteke.'
            ) . '</p></details>'
            . $analyticsNotices . '</div>';
    }

    private function analyticsDetails(?BlogArticleAnalyticsSummary $metric): string
    {
        if ($metric === null) {
            return '<div><dt>' . WebAdminUi::text('M&eacute;tricas', 'Metrikak') . '</dt><dd>' . WebAdminUi::text('Sin datos', 'Daturik ez') . '</dd></div>';
        }

        $bounce = $metric->landingSessions() === 0
            ? '<span aria-label="' . WebAdminUi::text('Sin sesiones de entrada', 'Ez dago sarrerako saiorik') . '">&mdash;</span>'
            : $this->escape(number_format(
                $metric->bounceRatePercentage(),
                1,
                ',',
                ''
            )) . '%';

        return '<div><dt>' . WebAdminUi::text('Vistas', 'Ikustaldiak') . '</dt><dd>' . $metric->pageViews() . '</dd></div>'
            . '<div><dt>' . WebAdminUi::text('Visitantes únicos', 'Bisitari bakarrak') . '</dt><dd>' . $metric->uniqueVisitors() . '</dd></div>'
            . '<div><dt>' . WebAdminUi::text('Habituales', 'Ohiko bisitariak') . '</dt><dd>' . $metric->returningVisitors() . '</dd></div>'
            . '<div><dt>' . WebAdminUi::text('Interacci&oacute;n media', 'Batez besteko interakzioa') . '</dt><dd>'
            . $this->formatDuration($metric->averageEngagementMilliseconds())
            . '</dd></div><div><dt aria-describedby="blog-analytics-bounce-help">'
            . WebAdminUi::text('Rebote del Blog', 'Blogeko errebotea') . '</dt><dd>' . $bounce . '</dd></div>';
    }

    private function authorSummary(BlogPostSummary $summary): string
    {
        $label = WebAdminUi::text('Autor', 'Egilea');
        $name = $this->authorCell($summary);
        return '<span class="blogAdminPage__postAuthor" title="' . $label . ': ' . $name . '">'
            . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
            . 'stroke-width="1.8" stroke-linecap="round" aria-hidden="true">'
            . '<circle cx="12" cy="7" r="4"/><path d="M4.5 21v-2a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v2"/></svg>'
            . '<span class="webadmin-srOnly">' . $label . ' </span>'
            . '<span class="blogAdminPage__authorName">' . $name . '</span></span>';
    }

    private function authorCell(BlogPostSummary $summary): string
    {
        $name = trim($summary->authorName() ?? '');
        return $name === '' ? WebAdminUi::text('Sin nombre', 'Izenik gabe') : $this->escape($name);
    }

    private function categoryCell(BlogPostSummary $summary): string
    {
        $items = '';
        foreach ($summary->categoryNames() as $categoryName) {
            $items .= '<li>' . $this->escape($categoryName) . '</li>';
        }

        return $items === ''
            ? '<span aria-label="' . WebAdminUi::text('Sin categor&iacute;as', 'Kategoriarik gabe') . '">&mdash;</span>'
            : '<ul class="blogAdminPage__categoryStack">' . $items . '</ul>';
    }

    private function robotsCell(BlogPostSummary $summary): string
    {
        $preferences = $summary->robotsPreferences();

        return '<ul class="blogAdminPage__robots" '
            . 'aria-label="' . WebAdminUi::text('Directivas para robots', 'Roboten jarraibideak') . '"><li>'
            . '<span aria-hidden="true">Index</span>' . $this->booleanStatusIcon('Index', $preferences->index())
            . '</li><li><span aria-hidden="true">Follow</span>'
            . $this->booleanStatusIcon('Follow', $preferences->follow())
            . '</li></ul>';
    }

    private function seoScoreCell(?BlogSeoScore $score): string
    {
        if ($score === null) {
            return '<span class="blogAdminPage__seoUnavailable" '
                . 'aria-label="' . WebAdminUi::text('Puntuaci&oacute;n SEO no disponible', 'SEO puntuazioa ez dago erabilgarri') . '">'
                . '&mdash;</span>';
        }

        $band = $score->band();
        if (!in_array($band, [
            BlogSeoScore::BAND_RED,
            BlogSeoScore::BAND_ORANGE,
            BlogSeoScore::BAND_GREEN,
        ], true)) {
            throw new InvalidArgumentException(
                'Invalid Blog SEO score band presentation.'
            );
        }

        $percentage = $score->percentage();
        $label = WebAdminUi::text($score->label(), match ($band) {
            BlogSeoScore::BAND_GREEN => 'Ona',
            BlogSeoScore::BAND_ORANGE => 'Hobetzeko modukoa',
            default => 'Baxua',
        });
        $valueText = sprintf(
            WebAdminUi::text(
                'SEO editorial: %d%%, %d de %d comprobaciones correctas, %s',
                'SEO editoriala: %1$d%%, %3$d egiaztapenetatik %2$d zuzen, %4$s'
            ),
            $percentage,
            $score->goodChecks(),
            $score->totalChecks(),
            $label
        );

        return '<span class="blogAdminPage__seoScore '
            . 'blogAdminPage__seoScore--' . $band . '" role="meter" '
            . 'aria-label="' . WebAdminUi::text('Puntuaci&oacute;n SEO', 'SEO puntuazioa') . '" aria-valuemin="0" '
            . 'aria-valuemax="100" aria-valuenow="' . $percentage . '" '
            . 'aria-valuetext="' . $this->escape($valueText) . '">'
            . $percentage . '%</span>';
    }

    private function booleanStatusIcon(string $label, bool $enabled): string
    {
        $state = $enabled ? WebAdminUi::text('activado', 'aktibatuta') : WebAdminUi::text('desactivado', 'desaktibatuta');
        $accessible = $label . ' ' . $state;
        $drawing = $enabled
            ? '<path d="m5 12 4 4L19 6"/>'
            : '<path d="m6 6 12 12M18 6 6 18"/>';

        return '<span class="blogAdminPage__statusIcon '
            . ($enabled
                ? 'blogAdminPage__statusIcon--enabled'
                : 'blogAdminPage__statusIcon--disabled')
            . '" title="' . $this->escape($accessible) . '" '
            . 'aria-label="' . $this->escape($accessible) . '">'
            . '<svg viewBox="0 0 24 24" width="20" height="20" '
            . 'fill="none" stroke="currentColor" stroke-width="2.4" '
            . 'stroke-linecap="round" stroke-linejoin="round" '
            . 'focusable="false" aria-hidden="true">' . $drawing . '</svg>'
            . '<span class="webadmin-srOnly">'
            . $this->escape($accessible) . '</span></span>';
    }

    private function actionIcon(string $icon, string $label): string
    {
        $drawing = match ($icon) {
            'view' => '<path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/>'
                . '<circle cx="12" cy="12" r="2.5"/>',
            'edit' => '<path d="m4 20 4.5-1 10-10a2.1 2.1 0 0 0-3-3l-10 10L4 20Z"/>'
                . '<path d="m14.5 7.5 3 3"/>',
            'metrics' => '<path d="M3 3v18h18M8 16v-5m5 5V5m5 11V8"/>',
            'quick' => '<path d="M3 7h3m5 0h10M3 17h10m5 0h3"/>'
                . '<circle cx="8.5" cy="7" r="2.5"/><circle cx="15.5" cy="17" r="2.5"/>',
            'url' => '<path d="M10 13a5 5 0 0 0 7.5.5l2-2a5 5 0 0 0-7-7l-1 1"/>'
                . '<path d="M14 11a5 5 0 0 0-7.5-.5l-2 2a5 5 0 0 0 7 7l1-1"/>',
            'duplicate' => '<rect x="8" y="8" width="11" height="11" rx="1.5"/>'
                . '<path d="M16 8V5.5A1.5 1.5 0 0 0 14.5 4h-9A1.5 1.5 0 0 0 4 5.5v9A1.5 1.5 0 0 0 5.5 16H8"/>',
            'delete' => '<path d="M4 7h16M9 7V4h6v3M7 7l1 13h8l1-13M10 11v5M14 11v5"/>',
            'retire' => '<path d="M3 3l18 18M10.5 5.2A10.5 10.5 0 0 1 12 5c6.5 0 10 7 10 7a18 18 0 0 1-3 4.1M6.2 6.2C3.5 8 2 12 2 12s3.5 7 10 7c1 0 2-.2 2.8-.5M9.9 9.9a3 3 0 0 0 4.2 4.2"/>',
            'restore' => '<path d="M4 8V4m0 0h4M4 4l4 4a7 7 0 1 1-2 7"/>',
            default => throw new InvalidArgumentException(
                'Invalid Blog action icon.'
            ),
        };

        return '<svg viewBox="0 0 24 24" width="20" height="20" '
            . 'fill="none" stroke="currentColor" stroke-width="1.9" '
            . 'stroke-linecap="round" stroke-linejoin="round" '
            . 'focusable="false" aria-hidden="true">' . $drawing . '</svg>'
            . '<span class="webadmin-srOnly">' . $this->escape($label)
            . '</span>';
    }

    private function formatDuration(int $milliseconds): string
    {
        $seconds = intdiv(max(0, $milliseconds), 1000);
        if ($seconds < 60) {
            return $seconds . ' s';
        }

        return intdiv($seconds, 60) . ' min '
            . str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT)
            . ' s';
    }

    /** @param array<string, string> $localePublicPaths */
    public function createForm(
        string $basePath,
        string $csrf,
        array $localePublicPaths,
        ?string $postPublicId = null,
        bool $failed = false,
        ?WebAdminShellContext $shell = null
    ): string {
        $title = $postPublicId === null
            ? WebAdminUi::text('Crear art&iacute;culo', 'Artikulua sortu')
            : WebAdminUi::text('A&ntilde;adir variante de idioma', 'Beste hizkuntza bat gehitu');
        return $this->page(
            $title,
            '<article class="blogAdminPage blogAdminPage--create" '
            . 'aria-labelledby="blog-create-title">'
            . '<header class="blogAdminPage__header"><div>'
            . '<p class="blogAdminPage__eyebrow">Blog</p>'
            . '<div class="webadminHelpHeading"><h1 id="blog-create-title">' . $title . '</h1>'
            . WebAdminContextHelp::steps(WebAdminUi::text('Cómo crear un artículo', 'Artikulua nola sortu'), [
                WebAdminUi::text('Elige el idioma y escribe el título. Al crear el borrador se abre el editor y el artículo todavía es privado.',
                    'Aukeratu hizkuntza eta idatzi izenburua. Zirriborroa sortzean editorea irekiko da, eta artikulua pribatua izango da oraindik.'),
                WebAdminUi::text('Añade el texto, las imágenes y el resumen. Selecciona las categorías que describen el tema.',
                    'Gehitu testua, irudiak eta laburpena. Aukeratu gaiari dagozkion kategoriak.'),
                WebAdminUi::text('El slug es la última parte de la dirección, por ejemplo, salida-al-monte. Comprueba la vista previa antes de publicar.',
                    'Sluga helbidearen azken zatia da, adibidez, mendi-irteera. Begiratu aurrebista argitaratu aurretik.'),
            ]) . '</div><p>' . WebAdminUi::text(
                'Empieza por el idioma y un t&iacute;tulo. El contenido se prepara en un borrador antes de publicarse.',
                'Hasteko, aukeratu hizkuntza eta idatzi izenburua. Edukia zirriborro batean prestatuko duzu argitaratu aurretik.'
            ) . '</p></div></header>'
            . '<ol class="blogAdminPage__steps" '
            . 'aria-label="' . WebAdminUi::text('Proceso de publicaci&oacute;n', 'Argitaratzeko urratsak') . '">'
            . '<li aria-current="step"><span>1</span> ' . WebAdminUi::text('T&iacute;tulo e idioma', 'Izenburua eta hizkuntza') . '</li>'
            . '<li><span>2</span> ' . WebAdminUi::text('Contenido', 'Edukia') . '</li>'
            . '<li><span>3</span> ' . WebAdminUi::text('Revisar y publicar', 'Berrikusi eta argitaratu') . '</li></ol>'
            . $this->formError($failed)
            . '<form method="post" action="'
            . $this->path($basePath, '/posts/create') . '">'
            . $this->csrfInput($csrf)
            . '<input type="hidden" name="post" value="'
            . $this->escape($postPublicId ?? '') . '">'
            . BlogLocaleHtmlRenderer::choices(
                $localePublicPaths,
                'blog-locale',
                WebAdminUi::text('Idioma y ruta pública', 'Hizkuntza eta bide publikoa')
            )
            . $this->creationFields()
            . $this->editorFormActions($basePath, WebAdminUi::text('Crear borrador y abrir editor', 'Zirriborroa sortu eta editorea ireki'))
            . '</form></article>',
            $basePath,
            '/blog/posts/new',
            $shell
        );
    }

    public function editForm(
        string $basePath,
        string $csrf,
        BlogPostVariant $variant,
        bool $canPublish,
        bool $failed = false,
        bool $canAddLocalization = true,
        ?WebAdminShellContext $shell = null,
        bool $privateDraftPublicationReady = false
    ): string {
        $identity = $this->identityFields($variant);
        $publish = '';
        if ($canPublish) {
            if (
                $privateDraftPublicationReady
                && $variant->status() === BlogPostVariant::DRAFT
            ) {
                $publish = '<p><a class="webadminAction '
                    . 'webadminAction--primary" href="' . $this->pathWithQuery(
                    $basePath,
                    '/editor',
                    [
                        'post' => $variant->postPublicId(),
                        'locale' => $variant->locale(),
                    ]
                ) . '">' . WebAdminUi::text('Editar y publicar desde el editor visual', 'Editore bisualean editatu eta argitaratu') . '</a></p>';
            } else {
                $transition = $variant->status() === BlogPostVariant::PUBLISHED
                    ? [
                        'suffix' => '/posts/unpublish',
                        'label' => WebAdminUi::text('Retirar', 'Kendu'),
                        'class' => 'webadminAction--danger',
                        'confirmation' => ' data-blog-confirm-form '
                            . 'data-blog-confirm-action="unpublish" '
                            . 'data-blog-title="'
                            . $this->escape($variant->draft()->h1()) . '"',
                    ]
                    : [
                        'suffix' => '/posts/publish',
                        'label' => WebAdminUi::text('Publicar', 'Argitaratu'),
                        'class' => 'webadminAction--primary',
                        'confirmation' => '',
                    ];
                $publish = '<form method="post" action="'
                    . $this->path($basePath, $transition['suffix']) . '"'
                    . $transition['confirmation'] . '>'
                    . $this->csrfInput($csrf) . $identity
                    . '<button class="webadminAction '
                    . $transition['class'] . '" type="submit">'
                    . $transition['label']
                    . '</button></form>';
            }
        }

        $editor = $variant->status() === BlogPostVariant::DRAFT
            ? '<form method="post" action="'
                . $this->path($basePath, '/posts/save') . '">'
                . $this->csrfInput($csrf) . $identity
                . $this->editorialFields($variant)
                . $this->editorFormActions($basePath, WebAdminUi::text('Guardar cambios', 'Aldaketak gorde')) . '</form>'
            : '<p role="status">' . WebAdminUi::text('Retira la variante antes de editar su contenido.',
                'Kendu bertsioa argitalpenetik edukia aldatu aurretik.') . '</p><div class="blogAdminPage__publishedFields" aria-label="'
                . WebAdminUi::text('Contenido publicado', 'Argitaratutako edukia') . '">'
                . $this->editorialFields($variant, true) . '</div>';
        $preview = '<p><a class="webadminAction webadminAction--secondary" '
            . 'href="' . $this->pathWithQuery(
            $basePath,
            '/posts/preview',
            [
                'post' => $variant->postPublicId(),
                'locale' => $variant->locale(),
            ]
        ) . '">' . WebAdminUi::text('Abrir lectura privada del contenido guardado', 'Gordetako edukia modu pribatuan irakurri')
            . '</a>. ' . WebAdminUi::text(
                'Esta representaci&oacute;n es textual, sin medios ni estilos p&uacute;blicos. Guarda primero cualquier cambio pendiente.',
                'Testua soilik ikusiko duzu, irudirik eta webguneko estilorik gabe. Gorde lehenik egin dituzun aldaketak.'
            ) . '</p>';

        $title = WebAdminUi::text('Editar art&iacute;culo', 'Artikulua editatu');
        return $this->page(
            $title,
            '<article class="blogAdminPage" aria-labelledby="blog-edit-title">'
            . '<div class="webadminHelpHeading"><h1 id="blog-edit-title">' . $title . '</h1>'
            . WebAdminContextHelp::steps(WebAdminUi::text('Cómo editar este artículo', 'Artikulu hau nola editatu'), [
                WebAdminUi::text('El slug identifica la página en su dirección. Usa letras minúsculas sin tildes, números y guiones.',
                    'Slugak orria identifikatzen du helbidean. Erabili azenturik gabeko letra xeheak, zenbakiak eta marratxoak.'),
                WebAdminUi::text('El ID público identifica el artículo en todos sus idiomas. Es el valor de «post» en la dirección del editor.',
                    'ID publikoak artikulua hizkuntza guztietan identifikatzen du. Editorearen helbideko «post» balioa da.'),
                WebAdminUi::text('Guarda los cambios antes de abrir la lectura privada. En Categorías puedes asignar temas a la versión que has elegido.',
                    'Gorde aldaketak irakurketa pribatua ireki aurretik. Kategoriak atalean gaiak eslei diezazkiokezu aukeratutako bertsioari.'),
            ]) . '</div>'
            . '<p>' . WebAdminUi::text('Idioma', 'Hizkuntza') . ': <strong>' . BlogLocaleHtmlRenderer::badge($variant->locale())
            . '</strong>. ' . WebAdminUi::text('Estado', 'Egoera') . ': ' . $this->statusLabel($variant->status())
            . '.</p>' . $this->formError($failed)
            . $preview
            . $editor
            . $publish
            . ($variant->status() === BlogPostVariant::DRAFT ? '' : $this->backToBlog($basePath))
            . '</article>',
            $basePath,
            '/blog/posts/edit',
            $shell
        );
    }

    /**
     * @param list<BlogPostSummary> $replacementCandidates
     */
    public function urlManager(
        string $basePath,
        string $csrf,
        BlogPostVariant $variant,
        ?BlogUrlResolution $resolution,
        array $replacementCandidates,
        ?WebAdminShellContext $shell = null
    ): string {
        if (count($replacementCandidates) > BlogAdminCatalogQuery::OVERFLOW_LIMIT) {
            throw new InvalidArgumentException(
                'Invalid Blog URL replacement presentation.'
            );
        }
        $slug = $variant->draft()->slug();
        $state = $resolution?->state();
        $stateCopy = match ($state) {
            BlogUrlResolution::ACTIVE =>
                'La URL est&aacute; publicada y responde con normalidad.',
            BlogUrlResolution::TEMPORARY_NOT_FOUND =>
                'La URL est&aacute; retirada temporalmente y responde 404. '
                    . 'Es la opci&oacute;n segura mientras se decide si se '
                    . 'republica o existe un sustituto equivalente.',
            BlogUrlResolution::GONE =>
                'La URL est&aacute; marcada como retirada definitivamente y '
                    . 'responde 410.',
            BlogUrlResolution::REDIRECT =>
                'La URL redirige con 301 a la publicaci&oacute;n equivalente '
                    . 'seleccionada.',
            default => 'Este borrador todav&iacute;a no tiene una URL '
                . 'hist&oacute;rica publicada.',
        };
        $actions = '';
        if (
            $slug !== null
            && $resolution !== null
            && $state !== BlogUrlResolution::ACTIVE
        ) {
            $identity = $this->csrfInput($csrf)
                . '<input type="hidden" name="post" value="'
                . $this->escape($variant->postPublicId()) . '">'
                . '<input type="hidden" name="locale" value="'
                . $this->escape($variant->locale()) . '">'
                . '<input type="hidden" name="lock_version" value="'
                . $variant->lockVersion() . '">'
                . '<input type="hidden" name="historical_slug" value="'
                . $this->escape($slug) . '">';
            $gone = '<form method="post" class="blogAdminPage__inlineAction" '
                . 'action="' . $this->path(
                    $basePath,
                    '/posts/url-resolution'
                ) . '" data-blog-confirm-form '
                . 'data-blog-confirm-action="gone" data-blog-title="'
                . $this->escape($variant->draft()->h1()) . '">'
                . $identity
                . '<input type="hidden" name="resolution" value="gone">'
                . '<input type="hidden" name="replacement_post" value="">'
                . '<button class="webadminAction webadminAction--danger" '
                . 'type="submit">'
                . 'Marcar como 410</button></form>';
            $options = '';
            foreach ($replacementCandidates as $candidate) {
                if (!$candidate instanceof BlogPostSummary) {
                    throw new InvalidArgumentException(
                        'Invalid Blog URL replacement presentation.'
                    );
                }
                if (
                    $candidate->status() !== BlogPostVariant::PUBLISHED
                    || $candidate->locale() !== $variant->locale()
                    || $candidate->postPublicId() === $variant->postPublicId()
                ) {
                    continue;
                }
                $options .= '<option value="'
                    . $this->escape($candidate->postPublicId()) . '">'
                    . $this->escape($candidate->h1()) . '</option>';
            }
            $redirect = $options === ''
                ? '<p>No hay otra publicaci&oacute;n activa en este idioma '
                    . 'que pueda proponerse como sustituta.</p>'
                : '<form method="post" action="' . $this->path(
                    $basePath,
                    '/posts/url-resolution'
                ) . '" data-blog-confirm-form '
                    . 'data-blog-confirm-action="redirect" data-blog-title="'
                    . $this->escape($variant->draft()->h1()) . '">'
                    . $identity
                    . '<input type="hidden" name="resolution" '
                    . 'value="redirect">'
                    . '<label for="blog-url-replacement">Publicaci&oacute;n '
                    . 'equivalente</label><select id="blog-url-replacement" '
                    . 'name="replacement_post" required><option value="">'
                    . 'Selecciona una publicaci&oacute;n</option>' . $options
                    . '</select><button class="webadminAction '
                    . 'webadminAction--primary" type="submit">'
                    . 'Crear redirecci&oacute;n '
                    . '301</button></form>';
            $actions = '<section aria-labelledby="blog-url-decision-title">'
                . '<h2 id="blog-url-decision-title">Decisi&oacute;n SEO '
                . 'expl&iacute;cita</h2><p>Mant&eacute;n el 404 temporal si se '
                . 'puede republicar. Usa 410 solo si el contenido desaparece '
                . 'definitivamente y 301 &uacute;nicamente hacia una '
                . 'publicaci&oacute;n realmente equivalente.</p><div '
                . 'class="blogAdminPage__rowActions">' . $gone . '</div>'
                . $redirect . '</section>';
        }
        $path = $slug === null
            ? ''
            : '<p>Ruta: <code>/' . $this->escape($variant->locale())
                . '/&hellip;/' . $this->escape($slug) . '</code></p>';

        return $this->page(
            'Estado de la URL',
            '<article class="blogAdminPage" '
            . 'aria-labelledby="blog-url-title"><h1 id="blog-url-title">'
            . 'Estado de la URL</h1><p>Art&iacute;culo: <strong>'
            . $this->escape($variant->draft()->h1()) . '</strong></p>'
            . $path . '<p role="status">' . $stateCopy . '</p>' . $actions
            . $this->backToBlog($basePath) . '</article>',
            $basePath,
            '/blog/posts/url',
            $shell
        );
    }

    public function localizationsComplete(
        string $basePath,
        ?WebAdminShellContext $shell = null
    ): string
    {
        return $this->page(
            'Idiomas del art&iacute;culo',
            '<article class="blogAdminPage" aria-labelledby="blog-locales-title">'
            . '<h1 id="blog-locales-title">Idiomas del art&iacute;culo</h1>'
            . '<p role="status">Este art&iacute;culo ya tiene una variante para '
            . 'todos los idiomas activos.</p>'
            . $this->backToBlog($basePath)
            . '</article>',
            $basePath,
            '/blog/posts/new',
            $shell
        );
    }

    public function preview(
        string $basePath,
        BlogPostVariant $variant,
        bool $canEdit,
        ?WebAdminShellContext $shell = null
    ): string {
        $draft = $variant->draft();
        $excerpt = $draft->excerpt() === null
            ? ''
            : '<p>' . $this->escape($draft->excerpt()) . '</p>';
        $body = $this->previewBody($draft->bodyText());
        if ($body === '') {
            $body = '<p role="status">Este borrador todav&iacute;a no tiene '
                . 'contenido guardado.</p>';
        }
        $edit = $canEdit
            ? '<li><a class="webadminAction webadminAction--secondary" href="' . $this->pathWithQuery(
                $basePath,
                '/editor',
                [
                    'post' => $variant->postPublicId(),
                    'locale' => $variant->locale(),
                ]
            ) . '">Volver a editar</a></li>'
            : '';

        return $this->page(
            'Lectura privada del contenido guardado',
            '<p role="status"><strong>Lectura privada del contenido '
            . 'guardado.</strong> Es una representaci&oacute;n textual sin '
            . 'medios ni estilos p&uacute;blicos. No crea una URL p&uacute;blica '
            . 'ni modifica el art&iacute;culo. Idioma: '
            . BlogLocaleHtmlRenderer::badge($variant->locale()) . '. Estado: '
            . $this->statusLabel($variant->status()) . '.</p>'
            . '<article lang="' . $this->escape($variant->locale())
            . '" aria-labelledby="blog-preview-title">'
            . '<h1 id="blog-preview-title">'
            . $this->escape($draft->h1()) . '</h1>'
            . $excerpt
            . '<div aria-label="Contenido del art&iacute;culo">'
            . $body . '</div></article>'
            . '<nav aria-label="Acciones de la lectura privada"><ul class="webadminActionGroup blogAdminPage__nav">'
            . $edit . '<li><a class="webadminAction webadminAction--secondary" href="' . $this->path($basePath, '')
            . '">Volver al Blog</a></li></ul></nav>',
            $basePath,
            '/blog/posts/preview',
            $shell
        );
    }

    public function operationCompleted(
        string $basePath,
        ?WebAdminShellContext $shell = null
    ): string
    {
        return $this->page(
            'Operaci&oacute;n completada',
            '<article class="blogAdminPage" aria-labelledby="blog-updated-title">'
            . '<h1 id="blog-updated-title">Operaci&oacute;n completada</h1>'
            . '<p role="status" aria-live="polite">Los cambios se han '
            . 'guardado correctamente.</p>'
            . $this->backToBlog($basePath)
            . '</article>',
            $basePath,
            '/blog',
            $shell
        );
    }

    public function copyOperationFailed(
        string $basePath,
        string $postPublicId,
        string $locale,
        string $issueCode,
        ?WebAdminShellContext $shell = null
    ): string {
        $message = match ($issueCode) {
            \App\Core\Blog\BlogException::IDEMPOTENCY_CONFLICT =>
                'Esta solicitud ya se utiliz&oacute; con otros datos. No se ha '
                    . 'creado un segundo borrador.',
            \App\Core\Blog\BlogException::COPY_RESULT_TRASHED =>
                'El borrador creado por esta solicitud est&aacute; en la '
                    . 'Papelera. No se ha creado otro; rest&aacute;uralo para '
                    . 'continuar.',
            \App\Core\Blog\BlogException::LOCALE_CONFLICT =>
                'Ese idioma ya existe en el art&iacute;culo. Revisa el listado '
                    . 'o la Papelera antes de volver a intentarlo.',
            \App\Core\Blog\BlogException::LOCK_CONFLICT =>
                'El art&iacute;culo cambi&oacute; mientras ten&iacute;as abierto el '
                    . 'di&aacute;logo. No se ha repetido la operaci&oacute;n.',
            \App\Core\Blog\BlogException::POST_NOT_FOUND,
            \App\Core\Blog\BlogException::VARIANT_NOT_FOUND =>
                'El art&iacute;culo de origen ya no est&aacute; disponible. No se '
                    . 'ha creado ning&uacute;n borrador.',
            default => 'No hemos podido completar la copia ahora. No se ha '
                . 'creado un borrador parcial; puedes volver al listado e '
                . 'intentarlo de nuevo.',
        };
        $editor = $this->pathWithQuery($basePath, '/editor', [
            'post' => $postPublicId,
            'locale' => $locale,
        ]);

        return $this->page(
            'No se pudo crear el borrador',
            '<article class="blogAdminPage" '
            . 'aria-labelledby="blog-copy-failed-title">'
            . '<h1 id="blog-copy-failed-title">No se pudo crear el borrador</h1>'
            . '<p role="alert">' . $message . '</p>'
            . '<div class="webadminActionGroup"><a class="webadminAction '
            . 'webadminAction--primary" href="' . $this->path($basePath, '')
            . '">Volver al listado</a><a class="webadminAction '
            . 'webadminAction--secondary" href="' . $editor
            . '">Volver al art&iacute;culo de origen</a></div></article>',
            $basePath,
            '/blog',
            $shell
        );
    }

    private function editorialFields(
        ?BlogPostVariant $variant,
        bool $readOnly = false
    ): string
    {
        $draft = $variant?->draft();
        $readonly = $readOnly ? ' readonly' : '';

        return '<div><label for="blog-h1">H1</label><input id="blog-h1" '
            . 'name="h1" type="text" maxlength="'
            . BlogDraft::MAX_H1_BYTES . '" value="'
            . $this->escape($draft?->h1() ?? '') . '" required'
            . $readonly . '></div>'
            . '<div><label for="blog-slug">Slug</label><input id="blog-slug" '
            . 'name="slug" type="text" maxlength="'
            . BlogDraft::MAX_SLUG_BYTES . '" pattern="[a-z0-9]+(?:-[a-z0-9]+)*" '
            . 'value="' . $this->escape($draft?->slug() ?? '') . '"'
            . $readonly . '></div>'
            . '<div><label for="blog-seo-title">' . WebAdminUi::text('Title SEO', 'SEO izenburua') . '</label><input '
            . 'id="blog-seo-title" name="seo_title" type="text" maxlength="'
            . BlogDraft::MAX_SEO_TITLE_BYTES . '" value="'
            . $this->escape($draft?->seoTitle() ?? '') . '"'
            . $readonly . '></div>'
            . '<div><label for="blog-description">' . WebAdminUi::text('Meta description', 'Meta deskribapena') . '</label>'
            . '<textarea id="blog-description" name="meta_description" '
            . 'maxlength="' . BlogDraft::MAX_META_DESCRIPTION_BYTES . '"'
            . $readonly . '>'
            . $this->escape($draft?->metaDescription() ?? '')
            . '</textarea></div>'
            . '<div><label for="blog-excerpt">' . WebAdminUi::text('Extracto', 'Laburpena') . '</label><textarea '
            . 'id="blog-excerpt" name="excerpt" maxlength="'
            . BlogDraft::MAX_EXCERPT_BYTES . '"' . $readonly . '>'
            . $this->escape($draft?->excerpt() ?? '') . '</textarea></div>'
            . '<div><label for="blog-body">' . WebAdminUi::text('Contenido en texto plano', 'Edukia testu soilean') . '</label>'
            . '<textarea id="blog-body" name="body_text" maxlength="'
            . BlogDraft::MAX_BODY_BYTES . '"' . $readonly . '>'
            . $this->escape($draft?->bodyText() ?? '') . '</textarea></div>';
    }

    private function editorFormActions(string $basePath, string $label): string
    {
        return '<div class="webadminActionGroup">'
            . '<button class="webadminAction webadminAction--primary" type="submit">' . $label . '</button>'
            . '<a class="webadminAction webadminAction--secondary" href="' . $this->path($basePath, '')
            . '">' . WebAdminUi::text('Volver al Blog', 'Blogera itzuli') . '</a></div>';
    }

    private function creationFields(): string
    {
        return '<div><label for="blog-h1">' . WebAdminUi::text('T&iacute;tulo del art&iacute;culo', 'Artikuluaren izenburua') . '</label><input '
            . 'id="blog-h1" name="h1" type="text" maxlength="'
            . BlogDraft::MAX_H1_BYTES . '" required></div>'
            . '<p>' . WebAdminUi::text('El slug, los metadatos, la portada y el contenido se completan en el editor visual.',
                'Sluga, metadatuak, azala eta edukia editore bisualean osatuko dituzu.') . '</p>'
            . '<input type="hidden" name="slug" value="">'
            . '<input type="hidden" name="seo_title" value="">'
            . '<input type="hidden" name="meta_description" value="">'
            . '<input type="hidden" name="excerpt" value="">'
            . '<input type="hidden" name="body_text" value="">';
    }

    private function identityFields(BlogPostVariant $variant): string
    {
        return '<input type="hidden" name="post" value="'
            . $this->escape($variant->postPublicId()) . '">'
            . '<input type="hidden" name="locale" value="'
            . $this->escape($variant->locale()) . '">'
            . '<input type="hidden" name="lock_version" value="'
            . $variant->lockVersion() . '">';
    }

    private function previewBody(string $bodyText): string
    {
        $paragraphs = preg_split(
            '/\n[\t ]*\n+/u',
            trim($bodyText)
        );
        if (!is_array($paragraphs)) {
            throw new InvalidArgumentException(
                'Invalid Blog preview body presentation.'
            );
        }

        $body = '';
        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            $body .= '<p>' . $this->escape($paragraph) . '</p>';
        }

        return $body;
    }

    private function page(
        string $title,
        string $body,
        string $blogBasePath,
        string $activePath,
        ?WebAdminShellContext $shell
    ): string
    {
        $shell ??= new WebAdminShellContext(
            basePath: $this->webAdminBasePath($blogBasePath),
            logoutCsrf: null,
            activePath: $activePath,
            assets: new WebAdminPageAssets([
                '/assets/modules/blog/blog-admin.css',
            ], [
                '/assets/modules/blog/blog-admin-list.js',
            ])
        );

        return $this->shellRenderer->render($title, $body, $shell);
    }

    private function webAdminBasePath(string $blogBasePath): string
    {
        $normalized = rtrim($blogBasePath, '/');
        if (!str_ends_with($normalized, '/blog')) {
            throw new InvalidArgumentException(
                'Invalid Blog administration base path.'
            );
        }

        $basePath = substr($normalized, 0, -strlen('/blog'));

        return $basePath === '' ? '/' : $basePath;
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            BlogPostVariant::DRAFT => WebAdminUi::text('Borrador', 'Zirriborroa'),
            BlogPostVariant::PUBLISHED => WebAdminUi::text('Publicado', 'Argitaratuta'),
            default => throw new InvalidArgumentException(
                'Invalid Blog status presentation.'
            ),
        };
    }

    private function postStatus(string $status): string
    {
        [$modifier, $label] = match ($status) {
            BlogPostVariant::DRAFT => ['draft', WebAdminUi::text('Borrador', 'Zirriborroa')],
            BlogPostVariant::PUBLISHED => ['published', WebAdminUi::text('Publicado', 'Argitaratuta')],
            self::STATUS_DELETED => ['deleted', WebAdminUi::text('Eliminado', 'Ezabatuta')],
            default => throw new InvalidArgumentException(
                'Invalid Blog table status presentation.'
            ),
        };

        return '<span class="blogAdminPage__postStatus '
            . 'blogAdminPage__postStatus--' . $modifier . '">'
            . '<span class="blogAdminPage__postStatusLed" '
            . 'aria-hidden="true"></span><span>' . $label . '</span></span>';
    }

    private function formError(bool $failed): string
    {
        return $failed
            ? '<p role="alert" aria-live="assertive">' . WebAdminUi::text(
                'No se pudo completar la operaci&oacute;n. Revisa los datos y la versi&oacute;n.',
                'Ezin izan da eragiketa amaitu. Egiaztatu datuak eta bertsioa.'
            ) . '</p>'
            : '';
    }

    private function csrfInput(string $csrf): string
    {
        return '<input type="hidden" name="csrf" value="'
            . $this->escape($csrf) . '">';
    }

    private function backToBlog(string $basePath): string
    {
        return '<p><a class="webadminAction webadminAction--secondary" href="' . $this->path($basePath, '')
            . '">' . WebAdminUi::text('Volver al Blog', 'Blogera itzuli') . '</a></p>';
    }

    private function pagination(
        string $basePath,
        int $offset,
        bool $hasNext,
        array $preservedQuery = [],
        int $pageSize = BlogAdminCatalogQuery::DEFAULT_PAGE_SIZE
    ): string {
        return $this->paginationForPath(
            $basePath,
            $offset,
            $hasNext,
            $preservedQuery,
            true,
            $pageSize
        );
    }

    /** @param array<string, string> $preservedQuery */
    private function paginationForPath(
        string $path,
        int $offset,
        bool $hasNext,
        array $preservedQuery = [],
        bool $reactive = false,
        int $pageSize = BlogService::DEFAULT_LIST_LIMIT
    ): string {
        if (
            !BlogAdminCatalogQuery::supportsPageSize($pageSize)
            || $offset % $pageSize !== 0
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog pagination presentation.'
            );
        }
        $items = '';
        if ($offset > 0) {
            $previous = max(
                0,
                $offset - $pageSize
            );
            $query = $preservedQuery;
            if ($previous > 0) {
                $query['offset'] = (string) $previous;
            }
            $href = $query === []
                ? $this->path($path, '')
                : $this->pathWithQuery($path, '', $query);
            $items .= '<li><a class="webadminAction webadminAction--secondary webadminAction--compact" rel="prev" href="' . $href
                . '">' . WebAdminUi::text('P&aacute;gina anterior', 'Aurreko orrialdea') . '</a></li>';
        }
        if (
            $hasNext
            && $offset <= BlogService::MAX_LIST_OFFSET
                - $pageSize
        ) {
            $items .= '<li><a class="webadminAction webadminAction--secondary webadminAction--compact" rel="next" href="'
                . $this->pathWithQuery(
                    $path,
                    '',
                    $preservedQuery + [
                        'offset' => (string) (
                            $offset + $pageSize
                        ),
                    ]
                )
                . '">' . WebAdminUi::text('P&aacute;gina siguiente', 'Hurrengo orrialdea') . '</a></li>';
        }

        if ($items === '') {
            return '';
        }

        return '<nav class="blogAdminPage__pagination" '
            . 'aria-label="' . WebAdminUi::text('Paginaci&oacute;n de art&iacute;culos', 'Artikuluen orrialdeak') . '"'
            . ($reactive ? ' data-blog-admin-pagination' : '')
            . '><p>' . WebAdminUi::text('P&aacute;gina ', 'Orrialdea ') . (intdiv($offset, $pageSize) + 1)
            . '</p><ul>' . $items . '</ul>'
            . '</nav>';
    }

    /** @param array<string, string> $query */
    private function pathWithQuery(
        string $basePath,
        string $suffix,
        array $query
    ): string {
        return $this->escape(
            rtrim($basePath, '/') . $suffix . '?'
            . http_build_query($query, '', '&', PHP_QUERY_RFC3986)
        );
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
}
