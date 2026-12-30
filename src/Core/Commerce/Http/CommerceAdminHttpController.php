<?php

declare(strict_types=1);

namespace App\Core\Commerce\Http;

use App\Core\Commerce\Admin\CommerceAdminReadRepository;
use App\Core\Commerce\AttributeDefinitionDraft;
use App\Core\Commerce\AttributeValueDraft;
use App\Core\Commerce\CategoryLocalizationDraft;
use App\Core\Commerce\CommerceAttributeType;
use App\Core\Commerce\CommerceCapabilities;
use App\Core\Commerce\CommerceConflictException;
use App\Core\Commerce\CommerceException;
use App\Core\Commerce\CommerceMediaLimits;
use App\Core\Commerce\CommerceValidationException;
use App\Core\Commerce\Money;
use App\Core\Commerce\ProductAvailabilityStatus;
use App\Core\Commerce\ProductEditorialStatus;
use App\Core\Commerce\ProductLocalizationDraft;
use App\Core\Commerce\TagLocalizationDraft;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellContextFactory;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Media\MediaService;
use App\Core\WebAdmin\Profile\WebAdminPublicProfile;
use Throwable;

final class CommerceAdminHttpController
{
    private readonly CommerceAdminRequestPolicy $policy;
    private readonly CommerceAdminHtmlRenderer $renderer;
    private readonly WebAdminShellContextFactory $shells;

    public function __construct(
        private readonly CommerceAdminHttpRuntimeInterface $runtime,
        ?CommerceAdminRequestPolicy $policy = null,
        ?CommerceAdminHtmlRenderer $renderer = null
    ) {
        $this->policy = $policy ?? new CommerceAdminRequestPolicy();
        $this->renderer = $renderer ?? new CommerceAdminHtmlRenderer();
        $this->shells = new WebAdminShellContextFactory(
            $runtime->webAdminConfig()->basePath(),
            $runtime->authorization(),
            $runtime->navigation()
        );
    }

    public function index(Request $request): Response
    {
        if (!$this->policy->acceptsListing($request, true)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::PRODUCTS_VIEW);
        if ($context instanceof Response) {
            return $context;
        }
        try {
            $locale = $this->runtime->commerceConfig()->defaultLocale();
            $search = trim((string) $request->query('q', ''));
            $page = (int) $request->query('page', '1');
            $canViewMedia = $this->runtime->mediaReady()
                && $this->runtime->authorization()->hasCapability(
                    $context['session'],
                    MediaService::VIEW_CAPABILITY
                );
            $products = $this->runtime->reads()->products($locale, $locale, $search, $page, $canViewMedia);
            $canEdit = $this->runtime->authorization()->hasCapability(
                $context['session'],
                CommerceCapabilities::PRODUCTS_EDIT
            );
            $canSettings = $this->runtime->authorization()->hasCapability(
                $context['session'],
                CommerceCapabilities::SETTINGS_MANAGE
            );

            return $this->htmlForRequest($request, $this->renderer->products(
                $this->basePath(),
                array_slice($products, 0, CommerceAdminReadRepository::PAGE_SIZE),
                $canEdit,
                $this->shell($context, '/commerce'),
                $canSettings,
                $search,
                $page,
                count($products) > CommerceAdminReadRepository::PAGE_SIZE
            ));
        } catch (Throwable) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function newProduct(Request $request): Response
    {
        if (!$this->policy->acceptsIndex($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::PRODUCTS_EDIT);
        if ($context instanceof Response) {
            return $context;
        }
        $primary = $this->runtime->commerceConfig()->defaultLocale();

        $canChoose = $this->runtime->authorization()->hasCapability(
            $context['session'], CommerceCapabilities::TAXONOMIES_VIEW
        ) && $this->runtime->catalog()->supportsProductCreationWithCategory();

        return $this->htmlForRequest($request, $this->renderer->productForm(
            $this->basePath(),
            $this->runtime->languages(),
            $primary,
            $context['csrf'],
            $this->shell($context, '/commerce'),
            editor: [
                'categories' => $canChoose ? $this->runtime->reads()->categories($primary, $primary) : [],
                'can_manage_categories' => $canChoose && $this->runtime->authorization()->hasCapability(
                    $context['session'], CommerceCapabilities::TAXONOMIES_EDIT
                ),
            ],
            canUseTaxonomies: $canChoose
        ));
    }

    public function create(Request $request): Response
    {
        if (!$this->policy->acceptsCreate($request)) {
            return $this->productError(400, 'invalid');
        }
        $context = $this->authorized($request, CommerceCapabilities::PRODUCTS_EDIT);
        if ($context instanceof Response) {
            return $context->status() === 403 ? $this->productError(403, 'forbidden') : $context;
        }
        if (!$this->authorizeWrite($context, $request, CommerceCapabilities::PRODUCTS_EDIT)) {
            return $this->productError(403, 'forbidden');
        }
        $canonical = $this->nullable($request->form('canonical'));
        if ($canonical !== null && !$this->runtime->authorization()->hasCapability(
            $context['session'], CommerceCapabilities::TAXONOMIES_VIEW
        )) {
            return $this->productError(403, 'forbidden');
        }
        try {
            $product = $this->runtime->catalog()->createProduct(
                ProductLocalizationDraft::source(
                    (string) $request->form('locale'),
                    (string) $request->form('title'),
                    (string) $request->form('slug'),
                    $this->nullable($request->form('summary')),
                    $this->nullable($request->form('description'))
                ),
                $this->nullable($request->form('sku')),
                $this->money($request),
                $this->runtime->now(),
                canonicalCategoryPublicId: $canonical
            );

            return $this->redirect($this->basePath() . '/products/edit?'
                . http_build_query([
                    'product' => $product->publicId(),
                    'locale' => $product->requestedLocale(),
                ], '', '&', PHP_QUERY_RFC3986));
        } catch (CommerceValidationException) {
            return $this->productError(422, 'invalid');
        } catch (CommerceConflictException $exception) {
            return $exception->kind() === CommerceConflictException::DUPLICATE
                ? $this->productError(409, 'sku')
                : $this->productConflict($exception);
        } catch (CommerceException) {
            return $this->productError(503, 'unavailable');
        }
    }

    public function edit(Request $request): Response
    {
        if (!$this->policy->acceptsEdit($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::PRODUCTS_EDIT);
        if ($context instanceof Response) {
            return $context;
        }
        try {
            $product = $this->runtime->catalog()->product(
                (string) $request->query('product'),
                (string) $request->query('locale')
            );
            if ($product === null) {
                return $this->plain(404, 'Not found');
            }
            $primary = $this->runtime->commerceConfig()->defaultLocale();
            $canUseTaxonomies = $this->runtime->authorization()->hasCapability(
                $context['session'],
                CommerceCapabilities::TAXONOMIES_VIEW
            );
            $canUseMedia = $this->runtime->mediaReady()
                && $this->runtime->authorization()->hasCapability(
                    $context['session'],
                    MediaService::VIEW_CAPABILITY
                );
            $editor = [
                'primary_locale' => $primary,
                'versioned_media' => $this->runtime instanceof CommerceAdminVersionedMediaRuntimeInterface,
                'public_enabled' => $this->runtime->commerceConfig()->publicEnabled(),
                'can_publish' => $this->runtime->authorization()->hasCapability(
                    $context['session'], CommerceCapabilities::PRODUCTS_PUBLISH
                ),
                'can_archive' => $this->runtime->authorization()->hasCapability(
                    $context['session'], CommerceCapabilities::PRODUCTS_ARCHIVE
                ),
                'can_manage_categories' => $canUseTaxonomies && $this->runtime->authorization()->hasCapability(
                    $context['session'], CommerceCapabilities::TAXONOMIES_EDIT
                ),
                'categories' => $canUseTaxonomies
                    ? $this->runtime->reads()->categories($product->requestedLocale(), $primary)
                    : [],
                'selected_categories' => $canUseTaxonomies
                    ? $this->runtime->reads()->productCategoryPublicIds($product->publicId())
                    : [],
                'canonical_category' => $canUseTaxonomies
                    ? $this->runtime->reads()->productCanonicalCategoryPublicId($product->publicId())
                    : null,
                'tags' => $canUseTaxonomies
                    ? $this->runtime->reads()->tags($product->requestedLocale(), $primary)
                    : [],
                'selected_tags' => $canUseTaxonomies
                    ? $this->runtime->reads()->productTagPublicIds($product->publicId())
                    : [],
                'attributes' => $canUseTaxonomies
                    ? $this->runtime->reads()->attributes($product->requestedLocale(), $primary)
                    : [],
                'attribute_values' => $canUseTaxonomies
                    ? $this->runtime->reads()->productAttributeValues($product->publicId())
                    : [],
                'media_assets' => $canUseMedia
                    ? $this->runtime->reads()->mediaAssets($product->publicId())
                    : [],
                'product_media' => $canUseMedia
                    ? $this->runtime->reads()->productMedia(
                        $product->publicId(),
                        $product->requestedLocale(),
                        $primary
                    )
                    : [],
            ];

            return $this->htmlForRequest($request, $this->renderer->productForm(
                $this->basePath(),
                $this->runtime->languages(),
                $primary,
                $context['csrf'],
                $this->shell($context, '/commerce'),
                $product,
                false,
                $editor,
                $canUseTaxonomies,
                $canUseMedia,
                trim((string) $request->query('q', '')),
                (int) $request->query('page', '1')
            ));
        } catch (CommerceValidationException) {
            return $this->plain(422, 'Unprocessable content');
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function save(Request $request): Response
    {
        if (!$this->policy->acceptsSave($request)) {
            return $this->productError(400, 'invalid');
        }
        $context = $this->authorized($request, CommerceCapabilities::PRODUCTS_EDIT);
        if ($context instanceof Response) {
            return $context->status() === 403 ? $this->productError(403, 'forbidden') : $context;
        }
        $status = ProductEditorialStatus::from((string) $request->form('status'));
        $capability = match ($status) {
            ProductEditorialStatus::ACTIVE => CommerceCapabilities::PRODUCTS_PUBLISH,
            ProductEditorialStatus::ARCHIVED => CommerceCapabilities::PRODUCTS_ARCHIVE,
            default => CommerceCapabilities::PRODUCTS_EDIT,
        };
        if ($capability !== CommerceCapabilities::PRODUCTS_EDIT
            && !$this->runtime->authorization()->hasCapability($context['session'], $capability)
        ) {
            return $this->productError(403, 'forbidden');
        }
        if (!$this->authorizeWrite($context, $request, $capability)) {
            return $this->productError(403, 'forbidden');
        }
        try {
            $id = (string) $request->form('product');
            $locale = (string) $request->form('locale');
            $existing = $this->runtime->catalog()->product($id, $locale);
            if ($existing === null) {
                return $this->productError(404, 'missing');
            }
            if (($existing->sku() ?? '') !== (string) $request->form('sku')) {
                return $this->productError(422, 'sku');
            }
            if ($status === ProductEditorialStatus::ACTIVE
                && !$this->runtime->reads()->productMediaHasAltForLocales(
                    $id,
                    $this->runtime->languages(),
                    $this->runtime->commerceConfig()->defaultLocale()
                )
            ) {
                return $this->productError(422, 'media');
            }
            // Metadata is not part of this form. Never copy fallback SEO into a new translation.
            $content = [
                $locale,
                (string) $request->form('title'),
                (string) $request->form('slug'),
                $this->nullable($request->form('summary')),
                $this->nullable($request->form('description')),
                $existing->isFallback() ? null : $existing->seoTitle(),
                $existing->isFallback() ? null : $existing->seoDescription(),
            ];
            $draft = $locale === $this->runtime->commerceConfig()->defaultLocale()
                ? ProductLocalizationDraft::source(...$content)
                : ProductLocalizationDraft::translated(...$content);
            if ($existing->isFallback() && $draft->title() === $existing->title()
                && $draft->slug() === $existing->slug()
                && $this->sameFormText($draft->summary(), $existing->summary())
                && $this->sameFormText($draft->description(), $existing->description())
            ) {
                $draft = ProductLocalizationDraft::fallback($locale);
            }
            $availability = ProductAvailabilityStatus::from(
                (string) $request->form('availability')
            );
            $version = (int) $request->form('lock_version');
            if ($status === ProductEditorialStatus::ACTIVE) {
                $this->runtime->catalog()->saveAndActivateProduct(
                    $id,
                    $draft,
                    $version,
                    $availability,
                    $this->money($request),
                    $this->runtime->commerceConfig()->publicPaths(),
                    $this->runtime->now()
                );
            } else {
                $this->runtime->catalog()->saveProductDetails(
                    $id, $draft, $version, $status, $availability, $this->money($request), $this->runtime->now()
                );
            }

            return $this->redirect($this->basePath());
        } catch (CommerceValidationException) {
            return $this->productError(422, 'invalid');
        } catch (CommerceConflictException $exception) {
            return $this->productConflict($exception);
        } catch (CommerceException) {
            return $this->productError(503, 'unavailable');
        }
    }

    public function taxonomies(Request $request): Response
    {
        if (!$this->policy->acceptsTaxonomyTab($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::TAXONOMIES_VIEW);
        if ($context instanceof Response) {
            return $context;
        }
        try {
            $locale = $this->runtime->commerceConfig()->defaultLocale();
            $canEdit = $this->runtime->authorization()->hasCapability(
                $context['session'],
                CommerceCapabilities::TAXONOMIES_EDIT
            );

            $tab = (string) $request->query('tab', 'categories');
            $categories = [];
            $tags = [];
            foreach ($this->runtime->languages() as $language) {
                if ($tab === 'tags') {
                    array_push($tags, ...$this->runtime->reads()->tags($language, $locale));
                } elseif ($tab === 'categories' || ($canEdit && $language === $locale)) {
                    // The attribute editor also needs primary-language category options.
                    array_push($categories, ...$this->runtime->reads()->categories($language, $locale));
                }
            }

            return $this->htmlForRequest($request, $this->renderer->taxonomies(
                $this->basePath(),
                $categories,
                $tags,
                $context['csrf'],
                $canEdit,
                $this->shell($context, '/commerce/taxonomies'),
                false,
                $this->runtime->languages(),
                $locale,
                $tab === 'attributes' ? $this->runtime->reads()->attributes($locale, $locale) : [],
                $tab
            ));
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function createCategory(Request $request): Response
    {
        if (!$this->policy->acceptsCategoryCreate($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::TAXONOMIES_EDIT);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->authorizeWrite($context, $request, CommerceCapabilities::TAXONOMIES_EDIT)) {
            return $this->plain(403, 'Forbidden');
        }
        try {
            $category = $this->runtime->catalog()->createCategory(
                CategoryLocalizationDraft::source(
                    $this->runtime->commerceConfig()->defaultLocale(),
                    (string) $request->form('name'),
                    (string) $request->form('slug')
                ),
                $this->nullable($request->form('parent')),
                $this->runtime->now()
            );
            if ($request->header('accept') === 'application/json') {
                return new Response(201, json_encode(['id' => $category], JSON_THROW_ON_ERROR),
                    $this->headers("default-src 'none'; frame-ancestors 'none'") + [
                        'Content-Type' => 'application/json; charset=utf-8', 'Vary' => 'Accept',
                    ]);
            }
            return $this->redirect($this->basePath() . '/taxonomies');
        } catch (CommerceValidationException) {
            return $this->plain(422, 'Unprocessable content');
        } catch (CommerceConflictException $exception) {
            return $this->conflict($exception, 409);
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function createTag(Request $request): Response
    {
        if (!$this->policy->acceptsTagCreate($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::TAXONOMIES_EDIT);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->authorizeWrite($context, $request, CommerceCapabilities::TAXONOMIES_EDIT)) {
            return $this->plain(403, 'Forbidden');
        }
        try {
            $this->runtime->catalog()->createTag(
                TagLocalizationDraft::source(
                    $this->runtime->commerceConfig()->defaultLocale(),
                    (string) $request->form('name'),
                    (string) $request->form('slug')
                ),
                $this->runtime->now()
            );
            return $this->redirect($this->basePath() . '/taxonomies?tab=tags');
        } catch (CommerceValidationException) {
            return $this->plain(422, 'Unprocessable content');
        } catch (CommerceConflictException $exception) {
            return $this->conflict($exception, 409);
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function saveCategoryLocalization(Request $request): Response
    {
        if (!$this->policy->acceptsCategoryLocalizationSave($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::TAXONOMIES_EDIT);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->authorizeWrite($context, $request, CommerceCapabilities::TAXONOMIES_EDIT)) {
            return $this->plain(403, 'Forbidden');
        }
        try {
            $locale = (string) $request->form('locale');
            $draft = $locale === $this->runtime->commerceConfig()->defaultLocale()
                ? CategoryLocalizationDraft::source(
                    $locale,
                    (string) $request->form('name'),
                    (string) $request->form('slug')
                )
                : CategoryLocalizationDraft::translated(
                    $locale,
                    (string) $request->form('name'),
                    (string) $request->form('slug')
                );
            $this->runtime->catalog()->saveCategoryLocalization(
                (string) $request->form('category'),
                $draft,
                (int) $request->form('lock_version'),
                $this->runtime->now()
            );

            return $this->redirect($this->basePath() . '/taxonomies');
        } catch (CommerceValidationException) {
            return $this->plain(422, 'Unprocessable content');
        } catch (CommerceConflictException $exception) {
            return $this->conflict($exception);
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function saveCategoryParent(Request $request): Response
    {
        if (!$this->policy->acceptsCategoryParentSave($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::TAXONOMIES_EDIT);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->authorizeWrite($context, $request, CommerceCapabilities::TAXONOMIES_EDIT)) {
            return $this->plain(403, 'Forbidden');
        }
        try {
            $this->runtime->catalog()->setCategoryParent(
                (string) $request->form('category'),
                $this->nullable($request->form('parent')),
                (int) $request->form('lock_version'),
                $this->runtime->now()
            );

            return $this->redirect($this->basePath() . '/taxonomies');
        } catch (CommerceValidationException) {
            return $this->plain(422, 'Unprocessable content');
        } catch (CommerceConflictException $exception) {
            return $this->conflict($exception);
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function saveCategoryOrder(Request $request): Response
    {
        if (!$this->policy->acceptsCategoryOrderSave($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::TAXONOMIES_EDIT);
        if ($context instanceof Response) {
            return $context;
        }
        try {
            if (!$this->runtime->setCategorySortOrder(
                (string) $request->form('category'),
                (int) $request->form('sort_order'),
                (int) $request->form('lock_version'),
                $context['session'],
                (string) $request->form('csrf')
            )) {
                return $this->plain(403, 'Forbidden');
            }

            return $this->redirect($this->basePath() . '/taxonomies');
        } catch (CommerceValidationException) {
            return $this->plain(422, 'Unprocessable content');
        } catch (CommerceConflictException $exception) {
            return $this->conflict($exception);
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function saveTagLocalization(Request $request): Response
    {
        if (!$this->policy->acceptsTagLocalizationSave($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::TAXONOMIES_EDIT);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->authorizeWrite($context, $request, CommerceCapabilities::TAXONOMIES_EDIT)) {
            return $this->plain(403, 'Forbidden');
        }
        try {
            $locale = (string) $request->form('locale');
            $draft = $locale === $this->runtime->commerceConfig()->defaultLocale()
                ? TagLocalizationDraft::source(
                    $locale,
                    (string) $request->form('name'),
                    (string) $request->form('slug')
                )
                : TagLocalizationDraft::translated(
                    $locale,
                    (string) $request->form('name'),
                    (string) $request->form('slug')
                );
            $this->runtime->catalog()->saveTagLocalization(
                (string) $request->form('tag'),
                $draft,
                $this->runtime->now()
            );

            return $this->redirect($this->basePath() . '/taxonomies?tab=tags');
        } catch (CommerceValidationException) {
            return $this->plain(422, 'Unprocessable content');
        } catch (CommerceConflictException $exception) {
            return $this->conflict($exception);
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function saveProductTaxonomies(Request $request): Response
    {
        if (!$this->policy->acceptsProductTaxonomiesSave($request)) {
            return $this->productError(400, 'category');
        }
        $context = $this->authorized($request, CommerceCapabilities::PRODUCTS_EDIT);
        if ($context instanceof Response) {
            return $context->status() === 403 ? $this->productError(403, 'forbidden') : $context;
        }
        if (!$this->runtime->authorization()->hasCapability(
            $context['session'],
            CommerceCapabilities::TAXONOMIES_VIEW
        ) || !$this->authorizeWrite(
            $context,
            $request,
            CommerceCapabilities::PRODUCTS_EDIT
        )) {
            return $this->productError(403, 'forbidden');
        }
        try {
            $product = (string) $request->form('product');
            $config = $this->runtime->commerceConfig();
            $locale = (string) $request->form('locale', $config->defaultLocale());
            if (!in_array($locale, $this->runtime->languages(), true)) {
                return $this->productError(422, 'invalid');
            }
            $version = $request->form('lock_version');
            $canonical = (string) $request->form('canonical');
            /** @var list<string> $categories */
            $categories = $request->form('categories', []);
            if (!in_array($canonical, $categories, true)) {
                $categories[] = $canonical;
            }
            /** @var list<string> $tags */
            $tags = $request->form('tags', []);
            $this->runtime->catalog()->assignProductTaxonomies(
                $product,
                $categories,
                $canonical,
                $tags,
                $version === null ? null : (int) $version,
                $config->publicPaths(),
                $this->runtime->now()
            );

            return $this->redirectToProduct($product, $locale);
        } catch (CommerceValidationException) {
            return $this->productError(422, 'category');
        } catch (CommerceConflictException $exception) {
            return $this->productConflict($exception);
        } catch (CommerceException) {
            return $this->productError(503, 'unavailable');
        }
    }

    public function createAttribute(Request $request): Response
    {
        if (!$this->policy->acceptsAttributeCreate($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::TAXONOMIES_EDIT);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->authorizeWrite($context, $request, CommerceCapabilities::TAXONOMIES_EDIT)) {
            return $this->plain(403, 'Forbidden');
        }
        try {
            $this->runtime->catalog()->defineAttribute(
                new AttributeDefinitionDraft(
                    (string) $request->form('code'),
                    CommerceAttributeType::from((string) $request->form('type')),
                    $this->runtime->commerceConfig()->defaultLocale(),
                    (string) $request->form('name'),
                    $this->nullable($request->form('category')),
                    $this->nullable($request->form('unit')),
                    $request->form('filterable') === '1',
                    (int) $request->form('sort_order')
                ),
                $this->runtime->now()
            );

            return $this->redirect($this->basePath() . '/taxonomies?tab=attributes');
        } catch (CommerceValidationException) {
            return $this->plain(422, 'Unprocessable content');
        } catch (CommerceConflictException $exception) {
            return $this->conflict($exception);
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function createAttributeOption(Request $request): Response
    {
        if (!$this->policy->acceptsAttributeOptionCreate($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::TAXONOMIES_EDIT);
        if ($context instanceof Response) {
            return $context;
        }
        if (!$this->authorizeWrite($context, $request, CommerceCapabilities::TAXONOMIES_EDIT)) {
            return $this->plain(403, 'Forbidden');
        }
        try {
            $labels = [];
            foreach ((array) $request->form('labels') as $locale => $label) {
                if (is_string($locale) && is_string($label) && trim($label) !== '') {
                    $labels[$locale] = $label;
                }
            }
            $this->runtime->catalog()->addAttributeOption(
                (string) $request->form('attribute'),
                (string) $request->form('code'),
                (int) $request->form('sort_order'),
                $labels,
                $this->runtime->now()
            );

            return $this->redirect($this->basePath() . '/taxonomies?tab=attributes');
        } catch (CommerceValidationException) {
            return $this->plain(422, 'Unprocessable content');
        } catch (CommerceConflictException $exception) {
            return $this->conflict($exception);
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function saveAttributeValue(Request $request): Response
    {
        if (!$this->policy->acceptsAttributeValueSave($request)) {
            return $this->productError(400, 'invalid');
        }
        $context = $this->authorized($request, CommerceCapabilities::PRODUCTS_EDIT);
        if ($context instanceof Response) {
            return $context->status() === 403 ? $this->productError(403, 'forbidden') : $context;
        }
        if (!$this->runtime->authorization()->hasCapability(
            $context['session'],
            CommerceCapabilities::TAXONOMIES_VIEW
        ) || !$this->authorizeWrite(
            $context,
            $request,
            CommerceCapabilities::PRODUCTS_EDIT
        )) {
            return $this->productError(403, 'forbidden');
        }
        try {
            if (!in_array($request->form('locale'), $this->runtime->languages(), true)) {
                return $this->productError(422, 'invalid');
            }
            $primary = $this->runtime->commerceConfig()->defaultLocale();
            $attributeId = (string) $request->form('attribute');
            $attributes = $this->runtime->reads()->attributes(
                (string) $request->form('locale'),
                $primary
            );
            $definition = null;
            foreach ($attributes as $attribute) {
                if (($attribute['public_id'] ?? null) === $attributeId) {
                    $definition = $attribute;
                    break;
                }
            }
            if ($definition === null) {
                return $this->productError(404, 'missing');
            }
            $type = CommerceAttributeType::from((string) ($definition['type'] ?? ''));
            $value = $request->form('value');
            if (($type === CommerceAttributeType::MULTISELECT) !== is_array($value)
                || ($type === CommerceAttributeType::BOOLEAN && !in_array($value, ['0', '1'], true))
            ) {
                return $this->productError(422, 'invalid');
            }
            $draft = match ($type) {
                CommerceAttributeType::TEXT => AttributeValueDraft::text(
                    (string) $request->form('locale'),
                    (string) $value
                ),
                CommerceAttributeType::NUMBER => AttributeValueDraft::number((string) $value),
                CommerceAttributeType::BOOLEAN => AttributeValueDraft::boolean($value === '1'),
                CommerceAttributeType::DATE => AttributeValueDraft::date((string) $value),
                CommerceAttributeType::SELECT => AttributeValueDraft::select((string) $value),
                CommerceAttributeType::MULTISELECT => AttributeValueDraft::multiselect(
                    is_array($value) ? array_values($value) : []
                ),
            };
            $product = (string) $request->form('product');
            $this->runtime->catalog()->setAttributeValue(
                $product,
                $attributeId,
                $draft,
                $this->runtime->now()
            );

            return $this->redirectToProduct($product, (string) $request->form('locale'));
        } catch (CommerceValidationException) {
            return $this->productError(422, 'invalid');
        } catch (CommerceConflictException $exception) {
            return $this->productConflict($exception);
        } catch (CommerceException) {
            return $this->productError(503, 'unavailable');
        }
    }

    public function saveProductMedia(Request $request): Response
    {
        if (!$this->policy->acceptsProductMediaSave($request)) {
            return $this->productError(400, 'media');
        }
        $context = $this->authorized($request, CommerceCapabilities::PRODUCTS_EDIT);
        if ($context instanceof Response) {
            return $context->status() === 403 ? $this->productError(403, 'forbidden') : $context;
        }
        if (!$this->runtime->mediaReady()) {
            return $this->productError(503, 'unavailable');
        }
        if (!$this->runtime->authorization()->hasCapability(
            $context['session'],
            MediaService::VIEW_CAPABILITY
        )) {
            return $this->productError(403, 'forbidden');
        }
        try {
            $cover = null;
            $gallery = [];
            foreach ((array) $request->form('roles') as $media => $role) {
                if ($role === 'cover') {
                    $cover = (string) $media;
                } elseif ($role === 'gallery') {
                    $gallery[] = (string) $media;
                }
            }
            $product = (string) $request->form('product');
            $locale = (string) $request->form('locale');
            if ($locale !== $this->runtime->commerceConfig()->defaultLocale()) {
                return $this->productError(422, 'media');
            }
            /** @var array<string, string> $alts */
            $alts = $request->form('alts');
            /** @var array<string, string> $captions */
            $captions = $request->form('captions');
            if (!$this->runtime->replaceProductMedia(
                $product,
                $cover,
                $gallery,
                (int) $request->form('lock_version'),
                $locale,
                $alts,
                $captions,
                $context['session'],
                (string) $request->form('csrf')
            )) {
                return $this->productError(403, 'forbidden');
            }

            return $this->redirectToProduct(
                $product,
                $locale
            );
        } catch (CommerceValidationException) {
            return $this->productError(422, 'media');
        } catch (CommerceConflictException $exception) {
            return $this->productConflict($exception);
        } catch (CommerceException) {
            return $this->productError(503, 'unavailable');
        }
    }

    public function saveProductMediaLocalization(Request $request): Response
    {
        if (!$this->policy->acceptsProductMediaLocalizationSave($request)) {
            return $this->productError(400, 'media');
        }
        $context = $this->authorized($request, CommerceCapabilities::PRODUCTS_EDIT);
        if ($context instanceof Response) {
            return $context->status() === 403 ? $this->productError(403, 'forbidden') : $context;
        }
        if (!$this->runtime->mediaReady()
            || !$this->runtime->authorization()->hasCapability(
                $context['session'],
                MediaService::VIEW_CAPABILITY
            )
        ) {
            return $this->productError(403, 'forbidden');
        }
        try {
            $product = (string) $request->form('product');
            $locale = (string) $request->form('locale');
            if (!in_array($locale, $this->runtime->languages(), true)) {
                return $this->productError(422, 'media');
            }
            $version = $request->form('lock_version');
            if ($version !== null && !$this->runtime instanceof CommerceAdminVersionedMediaRuntimeInterface) {
                return $this->productError(503, 'unavailable');
            }
            if (!$this->runtime->saveProductMediaLocalization(
                $product,
                (string) $request->form('media'),
                $locale,
                (string) $request->form('alt_text'),
                $this->nullable($request->form('caption')),
                $context['session'],
                (string) $request->form('csrf'),
                ...($version === null ? [] : [(int) $version])
            )) {
                return $this->productError(403, 'forbidden');
            }

            return $this->redirectToProduct($product, $locale);
        } catch (CommerceValidationException) {
            return $this->productError(422, 'media');
        } catch (CommerceConflictException $exception) {
            return $this->productConflict($exception);
        } catch (CommerceException) {
            return $this->productError(503, 'unavailable');
        }
    }

    public function inquiries(Request $request): Response
    {
        if (!$this->policy->acceptsInquiryListing($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::INQUIRIES_VIEW);
        if ($context instanceof Response) {
            return $context;
        }
        try {
            $page = (int) $request->query('page', '1');
            $search = trim((string) $request->query('q', ''));
            $status = (string) $request->query('status', '');
            $canSeeReplies = $this->canManageInquiryReplies($context['session']);
            if (!$canSeeReplies && $status !== '') {
                return $this->plain(403, 'Forbidden');
            }
            $items = $this->runtime->reads()->inquiries($page, $search, $status, $canSeeReplies);
            return $this->htmlForRequest($request, $this->renderer->inquiries(
                array_slice($items, 0, CommerceAdminReadRepository::PAGE_SIZE),
                $this->shell($context, '/commerce/inquiries'),
                $this->basePath(),
                $page,
                count($items) > CommerceAdminReadRepository::PAGE_SIZE,
                $search,
                $status,
                $canSeeReplies,
                $this->viewerProfile($context['session'])
            ));
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    private function viewerProfile(#[\SensitiveParameter] string $session): ?WebAdminPublicProfile
    {
        if (!$this->runtime instanceof CommerceAdminProfileHttpRuntimeInterface) {
            return null;
        }
        try {
            return $this->runtime->profileForSession($session);
        } catch (Throwable) {
            // A missing or unreadable preference should only affect how dates are displayed.
            return null;
        }
    }

    private function canManageInquiryReplies(#[\SensitiveParameter] string $session): bool
    {
        return $this->runtime instanceof CommerceAdminInquiryReplyRuntimeInterface
            && $this->runtime->inquiryRepliesReady()
            && $this->runtime->authorization()->hasCapability($session, CommerceCapabilities::INQUIRIES_MANAGE);
    }

    public function inquiryDetail(Request $request): Response
    {
        if (!$this->policy->acceptsInquiryDetail($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::INQUIRIES_VIEW);
        if ($context instanceof Response) {
            return $context;
        }
        try {
            $canReply = $this->canManageInquiryReplies($context['session']);
            $inquiry = $this->runtime->reads()->inquiry(
                (string) $request->query('inquiry'), $canReply
            );
            if ($inquiry === null) {
                return $this->plain(404, 'Not found');
            }
            $canViewMedia = $this->runtime->mediaReady()
                && $this->runtime->authorization()->hasCapability(
                    $context['session'],
                    MediaService::VIEW_CAPABILITY
                );

            return $this->htmlForRequest($request, $this->renderer->inquiryDetail(
                $this->basePath(),
                $inquiry,
                $canViewMedia,
                $this->shell($context, '/commerce/inquiries'),
                $canReply ? $context['csrf'] : null,
                $this->runtime->commerceConfig()->phoneRegion(),
                $this->viewerProfile($context['session'])
            ));
        } catch (CommerceException) {
            return $this->plain(503, 'Service unavailable');
        }
    }

    public function replyToInquiry(Request $request): Response
    {
        $action = new CommerceAdminInquiryReplyAction($request, $this->headers(
            "default-src 'none'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'"
        ));
        if (!CommerceAdminInquiryReplyAction::accepts($request)) {
            return $action->error(400);
        }
        $context = $this->authorized($request, CommerceCapabilities::INQUIRIES_VIEW);
        if ($context instanceof Response) {
            return $context->status() === 403 ? $action->error(403) : $context;
        }

        return $action->queue($this->runtime, $this->basePath(), $context);
    }

    public function settings(Request $request): Response
    {
        if (!$this->policy->acceptsIndex($request)) {
            return $this->plain(400, 'Bad request');
        }
        $context = $this->authorized($request, CommerceCapabilities::SETTINGS_MANAGE);
        if ($context instanceof Response) {
            return $context;
        }

        return $this->htmlForRequest($request, $this->renderer->settings(
            $this->runtime->commerceConfig()->toSafeArray(),
            $this->shell($context, '/commerce/settings')
        ));
    }

    /** @return array{session: string, csrf: string}|Response */
    private function authorized(Request $request, string $capability): array|Response
    {
        $config = $this->runtime->webAdminConfig();
        $sessionToken = $request->cookie($config->cookieName());
        if ($sessionToken === null) {
            return $this->redirect($config->basePath() . '/login');
        }
        $session = $this->runtime->authentication()->resolveAuthenticatedSession($sessionToken);
        if ($session === null) {
            return $this->withExpiredCookie($this->redirect($config->basePath() . '/login'));
        }
        if (!$this->runtime->authorization()->mayAccessWebAdmin($sessionToken)) {
            return $this->plain(403, 'Forbidden');
        }
        if (!$this->runtime->authorization()->hasCapability($sessionToken, $capability)) {
            return $this->plain(403, 'Forbidden');
        }
        $csrf = $this->runtime->authentication()->authenticatedCsrfToken($sessionToken);
        if ($csrf === null) {
            return $this->withExpiredCookie($this->redirect($config->basePath() . '/login'));
        }
        return ['session' => $sessionToken, 'csrf' => $csrf->csrfToken()];
    }

    /** @param array{session: string, csrf: string} $context */
    private function authorizeWrite(array $context, Request $request, string $capability): bool
    {
        return $this->runtime->authorizeMutation(
            $context['session'],
            (string) $request->form('csrf'),
            $capability
        );
    }

    /** @param array{session: string, csrf: string} $context */
    private function shell(array $context, string $activePath): WebAdminShellContext
    {
        return $this->shells->create(
            $context['session'],
            $context['csrf'],
            $activePath,
            assets: new WebAdminPageAssets(
                ['/assets/modules/commerce/admin.css'],
                ['/assets/modules/commerce/admin.js']
            )
        );
    }

    private function money(Request $request): ?Money
    {
        $value = (string) $request->form('price');
        if ($value === '') {
            return null;
        }
        [$whole, $decimal] = array_pad(explode('.', $value, 2), 2, '');
        $decimal = str_pad($decimal, 2, '0');
        return new Money(
            ((int) $whole * 100) + (int) substr($decimal, 0, 2),
            (string) $request->form('currency')
        );
    }

    private function nullable(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** A browser can submit CRLF for a textarea whose source contains LF. */
    private function sameFormText(?string $submitted, ?string $stored): bool
    {
        return $submitted === $stored || ($submitted !== null && $stored !== null
            && str_replace(["\r\n", "\r"], "\n", $submitted) === str_replace(["\r\n", "\r"], "\n", $stored));
    }

    private function productConflict(CommerceConflictException $exception): Response
    {
        return match ($exception->kind()) {
            CommerceConflictException::NOT_FOUND => $this->productError(404, 'missing'),
            CommerceConflictException::STALE => $this->productError(409, 'stale'),
            CommerceConflictException::DUPLICATE,
            CommerceConflictException::DUPLICATE_SLUG => $this->productError(409, 'duplicate'),
            CommerceConflictException::CATEGORY_REQUIRED => $this->productError(422, 'category'),
            CommerceConflictException::INACTIVE_PRODUCT => $this->productError(409, 'availability'),
            default => $this->productError(409, 'invalid'),
        };
    }

    /** Keep native POST failures readable and let the enhanced editor identify the affected section. */
    private function productError(int $status, string $reason): Response
    {
        $message = match ($reason) {
            'sku' => $status === 409
                ? 'Esa referencia ya existe. Vuelve atrás y escribe otra o busca el producto en el catálogo.'
                : 'La referencia no se puede cambiar. Vuelve a abrir la ficha desde Productos.',
            'category' => 'Vuelve atrás y elige una categoría principal en Clasificación. Guárdala antes de publicar.',
            'media' => 'Vuelve atrás y revisa las imágenes. Elige como máximo una portada y '
                . CommerceMediaLimits::GALLERY . ' fotos de galería. Cada imagen necesita un texto alternativo.',
            'availability' => 'Vuelve atrás y revisa la disponibilidad. Para publicar, elige disponible o reservado. '
                . 'Para marcar el producto como vendido o no disponible, retíralo del catálogo.',
            'duplicate' => 'La dirección web ya está en uso. Vuelve atrás y elige una dirección distinta.',
            'stale' => 'La ficha ha cambiado desde que la abriste. Vuelve atrás, copia tus cambios y abre la versión actual.',
            'missing' => 'El producto o un elemento seleccionado ya no existe. Vuelve a abrir la ficha desde Productos.',
            'forbidden' => 'Vuelve a iniciar sesión y comprueba que tienes permiso para guardar estos cambios.',
            'unavailable' => 'No se pudo confirmar el guardado. Vuelve atrás y comprueba la ficha antes de reintentar.',
            default => 'Vuelve atrás y revisa el formato y la longitud de los campos antes de guardar.',
        };

        return $this->plain($status, $message)->withAddedHeader('X-Commerce-Error', $reason);
    }

    private function conflict(CommerceConflictException $exception, int $missingStatus = 404): Response
    {
        [$status, $reason, $message] = match ($exception->kind()) {
            CommerceConflictException::CATEGORY_CYCLE => [
                409, 'cycle', 'Vuelve atrás y elige una categoría superior fuera de la rama de esta categoría.',
            ],
            CommerceConflictException::DUPLICATE_SLUG => [
                409, 'duplicate', 'Esa dirección ya existe en este idioma. Vuelve atrás y elige otra.',
            ],
            CommerceConflictException::DUPLICATE => [
                409, 'code', 'Ese código ya existe. Vuelve atrás e introduce otro código.',
            ],
            CommerceConflictException::STALE => [
                409, 'stale', 'La categoría ha cambiado. Vuelve atrás, copia tus cambios y abre la versión actual.',
            ],
            CommerceConflictException::NOT_FOUND => [
                $missingStatus, 'missing', 'El elemento ya no existe. Vuelve a abrir la lista y elige otro.',
            ],
            default => [409, 'invalid', 'Vuelve atrás y revisa los datos antes de guardar.'],
        };

        return $this->plain($status, $message)->withAddedHeader('X-Commerce-Error', $reason);
    }

    private function redirectToProduct(string $product, string $locale): Response
    {
        return $this->redirect($this->basePath() . '/products/edit?'
            . http_build_query([
                'product' => $product,
                'locale' => $locale,
            ], '', '&', PHP_QUERY_RFC3986));
    }

    private function basePath(): string
    {
        return rtrim($this->runtime->webAdminConfig()->basePath(), '/') . '/commerce';
    }

    private function htmlForRequest(Request $request, string $body): Response
    {
        return new Response(200, $request->method() === 'HEAD' ? '' : $body, $this->headers(
            "default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; connect-src 'self'; "
            . "form-action 'self'; frame-ancestors 'none'; base-uri 'none'"
        ) + ['Content-Type' => 'text/html; charset=utf-8', 'Content-Language' => WebAdminUi::language()]);
    }

    private function plain(int $status, string $body): Response
    {
        return new Response($status, $body, $this->headers(
            "default-src 'none'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'"
        ) + ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function redirect(string $path): Response
    {
        return new Response(303, '', ['Location' => $path] + $this->headers(
            "default-src 'none'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'"
        ));
    }

    private function withExpiredCookie(Response $response): Response
    {
        $config = $this->runtime->webAdminConfig();
        return $response->withAddedHeader('Set-Cookie', $config->cookieName()
            . '=; Path=' . $config->cookiePath()
            . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Secure; HttpOnly; SameSite='
            . WebAdminConfig::COOKIE_SAME_SITE);
    }

    /** @return array<string, string> */
    private function headers(string $csp): array
    {
        return [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Security-Policy' => $csp,
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
    }
}
