<?php

declare(strict_types=1);

use App\Core\Commerce\Http\CommerceAdminHttpController;
use App\Core\Commerce\Http\CommerceAdminHttpRuntimeInterface;
use App\Core\Http\Response;

/** Reuses the authenticated, isolated SQLite fixture in CommerceAdminControllerTest. */
trait CommerceProductEditorScenarios
{
    public function testPublicationFailuresNeverSavePartOfTheForm(): void
    {
        $form = $this->editorDraft();
        $before = $this->editorSnapshot();
        $edit = ['title' => 'Cambio sin publicar', 'price' => '42.00'] + $form;
        $this->editorFailure($this->saveEditor($edit), 422, 'category');
        self::assertSame($before, $this->editorSnapshot());

        $category = $this->editorCategory('transporte');
        self::assertSame(303, $this->classifyEditor($form, $category)->status());
        $edit['lock_version'] = '2';
        self::assertSame(303, $this->saveEditor($edit)->status());
        $before = $this->editorSnapshot();
        foreach (['sold', 'unavailable'] as $availability) {
            $failed = $this->saveEditor([
                'lock_version' => '3', 'availability' => $availability, 'price' => '1.00',
            ] + $form);
            $this->editorFailure($failed, 409, 'availability');
            self::assertSame($before, $this->editorSnapshot());
        }
        $this->editorFailure($this->saveEditor($edit), 409, 'stale');
        self::assertSame($before, $this->editorSnapshot());

        $archive = ['lock_version' => '3', 'status' => 'archived', 'availability' => 'sold'] + $edit;
        self::assertSame(303, $this->saveEditor($archive)->status());
        self::assertSame('archived', $this->editorSnapshot()['products'][0]['editorial_status']);
        self::assertSame(303, $this->saveEditor(['lock_version' => '4'] + $edit)->status());
        self::assertSame('active', $this->editorSnapshot()['products'][0]['editorial_status']);
        self::assertSame($before['product_localizations'][0]['public_path'],
            $this->editorSnapshot()['product_localizations'][0]['public_path']);
    }

    public function testVersionedClassificationChecksLocaleAndRollsBackMissingTag(): void
    {
        $form = ['locale' => 'eu'] + $this->editorDraft();
        $first = $this->editorCategory('pequenas');
        $other = $this->editorCategory('grandes');
        $classified = $this->classifyEditor($form, $first);
        self::assertSame(303, $classified->status());
        self::assertStringEndsWith('&locale=eu', $classified->headers()['Location']);
        $before = $this->editorSnapshot();
        self::assertCount(1, $before['product_categories']);
        $this->editorFailure($this->classifyEditor($form, $other), 409, 'stale');
        $current = ['lock_version' => '2'] + $form;
        $this->editorFailure($this->classifyEditor(['locale' => 'fr'] + $current, $other), 422, 'invalid');
        $this->editorFailure($this->classifyEditor($current, $other, [
            'tags' => ['30000000-0000-4000-8000-000000000033'],
        ]), 404, 'missing');
        self::assertSame($before, $this->editorSnapshot());
        self::assertSame(303, $this->classifyEditor($current, $other, ['categories' => [$first]])->status());
        self::assertCount(2, $this->editorSnapshot()['product_categories']);
        self::assertSame(303, $this->classifyEditor(['lock_version' => '3'] + $form, $first, [
            'categories' => [$first],
        ])->status());
        self::assertCount(1, $this->editorSnapshot()['product_categories']);
    }

    public function testIncompleteClassificationAndDuplicateSkuHaveSafeErrors(): void
    {
        $form = $this->editorDraft();
        $category = $this->editorCategory('grandes');
        $before = $this->editorSnapshot();
        $this->editorFailure($this->controller->create(
            $this->post('/admin/commerce/products/create', $this->productForm())
        ), 409, 'sku');
        $this->editorFailure($this->controller->create(
            $this->post('/admin/commerce/products/create', ['sku' => 'MATRIX-02'] + $this->productForm())
        ), 409, 'duplicate');
        $this->editorFailure($this->saveEditor(['csrf' => str_repeat('X', 43)] + $form), 403, 'forbidden');
        $this->editorFailure($this->saveEditor(['title' => ' '] + $form), 400, 'invalid');
        $this->editorFailure($this->controller->saveProductMedia(
            $this->post('/admin/commerce/products/media/save', [])
        ), 400, 'media');
        $legacy = ['csrf' => $this->csrf, 'product' => $form['product'], 'canonical' => $category];
        foreach ([[], ['locale' => 'eu'], ['lock_version' => '1'], ['locale' => 'es', 'lock_version' => '0']] as $extra) {
            $this->editorFailure($this->controller->saveProductTaxonomies(
                $this->post('/admin/commerce/products/taxonomies/save', $legacy + $extra)
            ), 400, 'category');
        }
        self::assertSame($before, $this->editorSnapshot());
    }

    public function testChangingActiveCategoryRebuildsAllPathsAndRollsBackConflicts(): void
    {
        $first = $this->editorCategory('carga');
        $other = $this->editorCategory('viajes');
        $form = $this->editorDraft();
        self::assertSame(303, $this->classifyEditor($form, $first)->status());
        self::assertSame(303, $this->saveEditor(['lock_version' => '2'] + $form)->status());
        self::assertSame(303, $this->classifyEditor(['lock_version' => '3'] + $form, $other)->status());
        $state = $this->editorSnapshot();
        self::assertCount(2, $state['url_history']);
        foreach ($state['product_localizations'] as $row) {
            self::assertStringEndsWith('/viajes/furgoneta-matrix', $row['public_path']);
        }
        $second = $this->editorDraft('MATRIX-02', 'otra');
        self::assertSame(303, $this->classifyEditor($second, $other)->status());
        $before = $this->editorSnapshot();
        $this->editorFailure($this->saveEditor(['lock_version' => '2', 'slug' => 'furgoneta-matrix'] + $second), 409, 'duplicate');
        // The second language is still a fallback on the first product. Its URL is reserved.
        $translation = ['locale' => 'eu', 'slug' => 'furgoneta-matrix', 'title' => 'Beste bat'] + $second;
        $this->editorFailure($this->saveEditor(['lock_version' => '2'] + $translation), 409, 'duplicate');
        self::assertSame($before, $this->editorSnapshot());
        $third = $this->editorCategory('familia');
        self::assertSame(303, $this->classifyEditor(['lock_version' => '2'] + $second, $third)->status());
        self::assertSame(303, $this->saveEditor(['lock_version' => '3'] + $translation)->status());
        $before = $this->editorSnapshot();
        // The first locale moves before the second fails, including its URL history entry.
        $this->editorFailure($this->classifyEditor(['lock_version' => '4'] + $second, $other), 409, 'duplicate');
        self::assertSame($before, $this->editorSnapshot());
    }

    public function testEditingPricesPreservesSeoAndKeepsUnchangedFallbackTextLive(): void
    {
        $form = $this->editorDraft();
        $this->pdo->exec("UPDATE ls_commerce_product_localizations SET seo_title = 'Ficha SEO', "
            . "seo_description = 'Resumen SEO' WHERE locale = 'es'");
        $primary = ['status' => 'draft', 'price' => '75', 'description' => "Primera\nSegunda"] + $form;
        self::assertSame(303, $this->saveEditor($primary)->status());
        $eu = [
            'locale' => 'eu', 'price' => '80', 'lock_version' => '2', 'description' => "Primera\r\nSegunda",
        ] + $primary;
        self::assertSame(303, $this->saveEditor($eu)->status());
        $rows = array_column($this->editorSnapshot()['product_localizations'], null, 'locale');
        self::assertSame('Ficha SEO', $rows['es']['seo_title']);
        self::assertSame('Resumen SEO', $rows['es']['seo_description']);
        self::assertSame('fallback', $rows['eu']['translation_status']);
        self::assertNull($rows['eu']['title']);
        self::assertSame(303, $this->saveEditor(['title' => 'Furgoneta berria', 'lock_version' => '3'] + $eu)->status());
        $euRow = array_column($this->editorSnapshot()['product_localizations'], null, 'locale')['eu'];
        self::assertSame('translated', $euRow['translation_status']);
        self::assertNull($euRow['seo_title']);
        self::assertNull($euRow['seo_description']);
    }

    public function testChangingCoverKeepsTranslationsAttachedOnlyToTheirOriginalImage(): void
    {
        $product = $this->editorDraft()['product'];
        $one = $this->seedMedia(1);
        $two = $this->seedMedia(2);
        $fields = ['csrf' => $this->csrf, 'product' => $product];
        $media = [
            'locale' => 'es', 'roles' => [$one => 'cover', $two => 'gallery'],
            'alts' => [$one => 'Exterior', $two => 'Cabina'], 'captions' => [$one => '', $two => ''],
        ] + $fields;
        $url = '/admin/commerce/products/media/save';
        self::assertSame(303, $this->controller->saveProductMedia($this->post(
            $url, ['lock_version' => '1'] + $media
        ))->status());
        $translate = '/admin/commerce/products/media/localization/save';
        $translation = ['media' => $one, 'locale' => 'eu', 'alt_text' => 'Kanpoaldea', 'caption' => 'Atea'] + $fields;
        $this->editorFailure($this->controller->saveProductMediaLocalization($this->post(
            $translate, ['locale' => 'fr'] + $translation
        )), 422, 'media');
        self::assertSame(303, $this->controller->saveProductMediaLocalization(
            $this->post($translate, $translation)
        )->status());
        $select = 'SELECT pm.media_asset_public_id AS asset, pm.role, l.alt_text, l.caption, l.translation_status '
            . 'FROM ls_commerce_product_media pm INNER JOIN ls_commerce_product_media_localizations l '
            . "ON l.media_id = pm.id WHERE l.locale = 'eu' ORDER BY pm.media_asset_public_id";
        $swap = [
            'lock_version' => '3', 'roles' => [$two => 'cover', $one => 'gallery'],
            'alts' => [$one => 'Vista exterior', $two => 'Cabina'],
        ] + $media;
        self::assertSame(303, $this->controller->saveProductMedia($this->post($url, $swap))->status());
        $saved = $this->pdo->query($select)->fetchAll(PDO::FETCH_NUM);
        self::assertSame([
            [$one, 'gallery', 'Kanpoaldea', 'Atea', 'translated'],
            [$two, 'cover', null, null, 'fallback'],
        ], $saved);
        self::assertSame('Vista exterior', $this->pdo->query(
            "SELECT alt_text FROM ls_commerce_product_media_localizations WHERE locale = 'es' AND alt_text LIKE 'Vista%'"
        )->fetchColumn());
        $this->editorFailure($this->controller->saveProductMedia($this->post($url, $swap)), 409, 'stale');
        self::assertSame($saved, $this->pdo->query($select)->fetchAll(PDO::FETCH_NUM));
        self::assertSame(303, $this->controller->saveProductMedia($this->post(
            $url, ['lock_version' => '4', 'roles' => [$one => 'none', $two => 'cover']] + $swap
        ))->status());
        self::assertSame([[$two, 'cover', null, null, 'fallback']], $this->pdo->query($select)->fetchAll(PDO::FETCH_NUM));
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM ls_webadmin_media_assets')->fetchColumn());
    }

    public function testPhotoTranslationRejectsStaleEditsAndAcceptsOlderForms(): void
    {
        $product = $this->editorDraft()['product'];
        $media = $this->seedMedia();
        $fields = ['csrf' => $this->csrf, 'product' => $product];
        self::assertSame(303, $this->controller->saveProductMedia($this->post(
            '/admin/commerce/products/media/save',
            [
                'lock_version' => '1', 'locale' => 'es', 'roles' => [$media => 'cover'],
                'alts' => [$media => 'Interior'], 'captions' => [$media => 'Cabina'],
            ] + $fields
        ))->status());
        $editor = $this->controller->edit($this->get(
            '/admin/commerce/products/edit', 'GET', ['product' => $product, 'locale' => 'eu']
        ));
        $url = '/admin/commerce/products/media/localization/save';
        self::assertSame(200, $editor->status());
        self::assertMatchesRegularExpression(
            '~action="' . $url . '"[^>]*>(?:(?!</form>).)*name="lock_version" value="2"~s',
            $editor->body()
        );
        $legacy = ['media' => $media, 'locale' => 'eu', 'alt_text' => 'Barrualdea', 'caption' => 'Kabina'] + $fields;
        $versioned = ['lock_version' => '2'] + $legacy;
        foreach (['0', '-1', '02', ['2']] as $invalid) {
            $this->editorFailure($this->controller->saveProductMediaLocalization(
                $this->post($url, ['lock_version' => $invalid] + $legacy)
            ), 400, 'media');
        }
        self::assertSame(303, $this->controller->saveProductMediaLocalization($this->post($url, $versioned))->status());
        $this->editorFailure($this->controller->saveProductMediaLocalization(
            $this->post($url, ['alt_text' => 'Obsoleto', 'caption' => 'Anterior'] + $versioned)
        ), 409, 'stale');
        $query = "SELECT alt_text, caption FROM ls_commerce_product_media_localizations WHERE locale = 'eu'";
        self::assertSame(['Barrualdea', 'Kabina'], $this->pdo->query($query)->fetch(PDO::FETCH_NUM));
        self::assertSame(3, (int) $this->editorSnapshot()['products'][0]['lock_version']);
        self::assertSame(303, $this->controller->saveProductMediaLocalization(
            $this->post($url, ['caption' => 'Gidariaren eserlekua'] + $legacy)
        )->status());
        $this->editorFailure($this->controller->saveProductMediaLocalization(
            $this->post($url, ['lock_version' => '3'] + $legacy)
        ), 409, 'stale');
        self::assertSame(['Barrualdea', 'Gidariaren eserlekua'], $this->pdo->query($query)->fetch(PDO::FETCH_NUM));
        self::assertSame(4, (int) $this->editorSnapshot()['products'][0]['lock_version']);
    }

    public function testOriginalMediaRuntimeKeepsItsFormAndRejectsUnsupportedVersionChecks(): void
    {
        $product = $this->editorDraft()['product'];
        $media = $this->seedMedia();
        $fields = ['csrf' => $this->csrf, 'product' => $product];
        self::assertSame(303, $this->controller->saveProductMedia($this->post(
            '/admin/commerce/products/media/save',
            [
                'lock_version' => '1', 'locale' => 'es', 'roles' => [$media => 'cover'],
                'alts' => [$media => 'Vista delantera'], 'captions' => [$media => ''],
            ] + $fields
        ))->status());
        $legacy = $this->createMock(CommerceAdminHttpRuntimeInterface::class);
        foreach ([
            'languages', 'commerceConfig', 'webAdminConfig', 'authentication', 'authorization',
            'catalog', 'navigation', 'reads', 'mediaReady',
        ] as $method) {
            $legacy->method($method)->willReturn($this->runtime->$method());
        }
        $legacy->expects(self::once())->method('saveProductMediaLocalization')
            ->willReturnCallback(function (...$parameters): bool {
                self::assertCount(7, $parameters);

                return $this->runtime->saveProductMediaLocalization(...$parameters);
            });
        $controller = new CommerceAdminHttpController($legacy);
        $editor = $controller->edit($this->get(
            '/admin/commerce/products/edit', 'GET', ['product' => $product, 'locale' => 'eu']
        ));
        $url = '/admin/commerce/products/media/localization/save';
        self::assertSame(200, $editor->status());
        self::assertStringContainsString('action="' . $url . '"', $editor->body());
        self::assertDoesNotMatchRegularExpression(
            '~action="' . $url . '"[^>]*>(?:(?!</form>).)*name="lock_version"~s',
            $editor->body()
        );
        $translation = ['media' => $media, 'locale' => 'eu', 'alt_text' => 'Aurreko ikuspegia', 'caption' => ''] + $fields;
        $this->editorFailure($controller->saveProductMediaLocalization(
            $this->post($url, ['lock_version' => '2'] + $translation)
        ), 503, 'unavailable');
        self::assertSame(303, $controller->saveProductMediaLocalization($this->post($url, $translation))->status());
    }

    public function testInvalidAttributeTypesCannotAccidentallyReplaceAValue(): void
    {
        $product = $this->editorDraft()['product'];
        self::assertSame(303, $this->controller->createAttribute($this->post(
            '/admin/commerce/taxonomies/attributes/create',
            [
                'csrf' => $this->csrf, 'code' => 'automatic', 'type' => 'boolean', 'name' => 'Automático',
                'category' => '', 'unit' => '', 'filterable' => '1', 'sort_order' => '0',
            ]
        ))->status());
        $attribute = (string) $this->pdo->query('SELECT public_id FROM ls_commerce_attributes')->fetchColumn();
        $fields = ['csrf' => $this->csrf, 'product' => $product, 'attribute' => $attribute, 'locale' => 'es'];
        $url = '/admin/commerce/products/attributes/save';
        self::assertSame(303, $this->controller->saveAttributeValue(
            $this->post($url, ['value' => '1'] + $fields)
        )->status());
        foreach (['', 'yes', [$attribute]] as $invalid) {
            $this->editorFailure($this->controller->saveAttributeValue(
                $this->post($url, ['value' => $invalid] + $fields)
            ), 422, 'invalid');
        }
        self::assertSame(1, (int) $this->pdo->query('SELECT boolean_value FROM ls_commerce_product_attribute_values')
            ->fetchColumn());
    }

    public function testCategoriesRejectCircularParentsAndDuplicateLocalizedAddresses(): void
    {
        $root = $this->editorCategory('transporte');
        $child = $this->editorCategory('carga');
        $leaf = $this->editorCategory('ligera');
        $url = '/admin/commerce/taxonomies/categories/parent/save';
        $fields = ['csrf' => $this->csrf, 'lock_version' => '1'];
        foreach ([[$leaf, $child], [$child, $root]] as [$category, $parent]) {
            self::assertSame(303, $this->controller->saveCategoryParent($this->post(
                $url, ['category' => $category, 'parent' => $parent] + $fields
            ))->status());
        }
        $query = 'SELECT public_id, parent_id, lock_version FROM ls_commerce_categories ORDER BY id';
        $before = $this->pdo->query($query)->fetchAll();
        foreach ([$root, $child, $leaf] as $cycle) {
            $this->editorFailure($this->controller->saveCategoryParent($this->post(
                $url, ['category' => $root, 'parent' => $cycle] + $fields
            )), 409, 'cycle');
        }
        $this->editorFailure($this->controller->saveCategoryParent($this->post(
            $url, ['category' => $child, 'parent' => ''] + $fields
        )), 409, 'stale');
        $duplicate = ['csrf' => $this->csrf, 'name' => 'Otro nombre', 'slug' => 'carga'];
        $this->editorFailure($this->controller->createCategory($this->post(
            '/admin/commerce/taxonomies/categories/create', $duplicate + ['parent' => '']
        )), 409, 'duplicate');
        $this->editorFailure($this->controller->saveCategoryLocalization($this->post(
            '/admin/commerce/taxonomies/categories/localization/save',
            $duplicate + ['category' => $root, 'locale' => 'es', 'lock_version' => '1']
        )), 409, 'duplicate');
        self::assertSame($before, $this->pdo->query($query)->fetchAll());

        // Categories and tags have separate namespaces, even in the same locale.
        $url = '/admin/commerce/taxonomies/tags/create';
        self::assertSame(303, $this->controller->createTag($this->post($url, $duplicate))->status());
        $this->editorFailure($this->controller->createTag($this->post($url, $duplicate)), 409, 'duplicate');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ls_commerce_tags')->fetchColumn());
    }

    public function testAttributeCodesAreUniqueAndOptionCodesAreScopedToTheirDefinition(): void
    {
        $attributeUrl = '/admin/commerce/taxonomies/attributes/create';
        $optionUrl = '/admin/commerce/taxonomies/attributes/options/create';
        foreach (['color', 'interior'] as $code) {
            $attribute = [
                'csrf' => $this->csrf, 'code' => $code, 'type' => 'select', 'name' => ucfirst($code),
                'category' => '', 'unit' => '', 'filterable' => '1', 'sort_order' => '0',
            ];
            self::assertSame(303, $this->controller->createAttribute($this->post($attributeUrl, $attribute))->status());
            $this->editorFailure($this->controller->createAttribute($this->post($attributeUrl, $attribute)), 409, 'code');
            $id = (string) $this->pdo->query('SELECT public_id FROM ls_commerce_attributes ORDER BY id DESC LIMIT 1')
                ->fetchColumn();
            $option = [
                'csrf' => $this->csrf, 'attribute' => $id, 'code' => 'azul', 'sort_order' => '0',
                'labels' => ['es' => 'Azul', 'eu' => 'Urdina'],
            ];
            self::assertSame(303, $this->controller->createAttributeOption($this->post($optionUrl, $option))->status());
            $this->editorFailure($this->controller->createAttributeOption($this->post($optionUrl, $option)), 409, 'code');
        }
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM ls_commerce_attribute_options')->fetchColumn());
    }

    /** @return array<string, string> */
    private function editorDraft(string $sku = 'MATRIX-01', string $slug = 'furgoneta-matrix'): array
    {
        $form = ['sku' => $sku, 'slug' => $slug] + $this->productForm();
        $created = $this->controller->create($this->post('/admin/commerce/products/create', $form));
        self::assertSame(303, $created->status());
        parse_str((string) parse_url($created->headers()['Location'], PHP_URL_QUERY), $params);
        return $form + [
            'product' => $params['product'], 'lock_version' => '1', 'status' => 'active', 'availability' => 'available',
        ];
    }

    private function editorCategory(string $slug): string
    {
        self::assertSame(303, $this->controller->createCategory($this->post(
            '/admin/commerce/taxonomies/categories/create',
            ['csrf' => $this->csrf, 'name' => ucfirst($slug), 'slug' => $slug, 'parent' => '']
        ))->status());

        return (string) $this->pdo->query('SELECT public_id FROM ls_commerce_categories ORDER BY id DESC LIMIT 1')
            ->fetchColumn();
    }

    /** @param array<string, string> $form */
    private function saveEditor(array $form): Response
    {
        return $this->controller->save($this->post('/admin/commerce/products/save', $form));
    }

    /** @param array<string, string> $form @param array<string, list<string>> $extra */
    private function classifyEditor(array $form, string $category, array $extra = []): Response
    {
        return $this->controller->saveProductTaxonomies($this->post('/admin/commerce/products/taxonomies/save', [
            'csrf' => $this->csrf,
            'product' => $form['product'],
            'locale' => $form['locale'],
            'lock_version' => $form['lock_version'],
            'canonical' => $category,
        ] + $extra));
    }

    private function editorFailure(Response $response, int $status, string $reason): void
    {
        self::assertSame($status, $response->status(), $response->body());
        self::assertSame($reason, $response->headers()['X-Commerce-Error']);
        self::assertStringStartsWith('text/plain', $response->headers()['Content-Type']);
        self::assertStringContainsString('no-store', $response->headers()['Cache-Control']);
        self::assertStringNotContainsString($this->csrf, $response->body());
        self::assertFalse($this->pdo->inTransaction());
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function editorSnapshot(): array
    {
        $rows = [];
        foreach (['products', 'product_localizations', 'product_categories', 'product_tags', 'url_history'] as $table) {
            $rows[$table] = $this->pdo->query('SELECT * FROM ls_commerce_' . $table . ' ORDER BY 1, 2')
                ->fetchAll(PDO::FETCH_ASSOC);
        }

        return $rows;
    }
}
