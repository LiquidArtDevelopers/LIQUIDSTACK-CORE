<?php

declare(strict_types=1);

use App\Core\Commerce\Http\CommerceAdminHtmlRenderer;
use App\Core\Commerce\LocalizedProduct;
use App\Core\Commerce\ProductAvailabilityStatus;
use App\Core\Commerce\ProductEditorialStatus;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use PHPUnit\Framework\TestCase;

final class CommerceAdminGuidanceTest extends TestCase
{
    public function testReadOnlyHelpOnlyDescribesAvailableActions(): void
    {
        $renderer = new CommerceAdminHtmlRenderer();
        $context = new WebAdminShellContext('/manage', null);
        $read = $renderer->products('/manage/commerce', [], false, $context);
        self::assertStringContainsString('solo lectura', $read);
        self::assertStringNotContainsString('Editar', $read);
        self::assertStringNotContainsString('Archivar', $read);
        self::assertStringContainsString('Editar', $renderer->products('/manage/commerce', [], true, $context));
    }

    public function testParentChoicesExcludeOnlyTheEditedBranch(): void
    {
        $categories = [];
        foreach (['es', 'eu'] as $locale) {
            foreach (['grandchild' => 'child', 'branch' => 'root', 'child' => 'branch', 'root' => '', 'peer' => 'root'] as $id => $parent) {
                $categories[] = ['locale' => $locale, 'name' => $id, 'public_id' => $id, 'parent_public_id' => $parent];
            }
        }
        $html = (new CommerceAdminHtmlRenderer())->taxonomies(
            '/manage/commerce', $categories, [], 'csrf', true, new WebAdminShellContext('/manage', null),
            languages: ['es', 'eu'], primaryLocale: 'eu'
        );
        $dom = new DOMDocument();
        self::assertTrue($dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NONET));
        $xpath = new DOMXPath($dom);
        $form = '//form[@action="/manage/commerce/taxonomies/categories/parent/save"]';
        $choices = $form . '[input[@name="category" and @value="branch"]]/descendant::select[@name="parent"]/option';
        self::assertCount(3, $xpath->query($choices));
        self::assertCount(1, $xpath->query($choices . '[@value=""]'));
        self::assertCount(1, $xpath->query($choices . '[@value="root" and @selected]'));
        self::assertCount(1, $xpath->query($choices . '[@value="peer"]'));
        self::assertCount(6, $xpath->query('//form[@action="/manage/commerce/taxonomies/categories/create"]//select[@name="parent"]/option'));
    }

    public function testTaxonomiesGroupTranslationsByIdAndMarkFallbackRowsOnly(): void
    {
        $rows = [
            ['public_id' => 'b', 'name' => 'Karga', 'locale' => 'es', 'translation_status' => 'fallback'],
            ['public_id' => 'a', 'name' => 'Txikia', 'locale' => 'eu', 'translation_status' => 'source'],
            ['public_id' => 'b', 'name' => 'Karga', 'locale' => 'eu', 'translation_status' => 'source'],
            ['public_id' => 'a', 'name' => 'Compacta', 'locale' => 'es', 'translation_status' => 'translated'],
        ];
        foreach (['categories', 'tags'] as $tab) {
            foreach ([false, true] as $canEdit) {
                $html = (new CommerceAdminHtmlRenderer())->taxonomies(
                    '/manage/commerce', $rows, $rows, 'csrf', $canEdit, new WebAdminShellContext('/manage', null),
                    languages: ['eu', 'es'], primaryLocale: 'eu', tab: $tab
                );
                $dom = new DOMDocument();
                self::assertTrue($dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NONET));
                $xpath = new DOMXPath($dom);
                $names = [];
                foreach ($xpath->query('//table/tbody/tr/th') as $header) {
                    $names[] = trim($header->textContent);
                }
                self::assertSame(['Karga', 'Karga Por traducir', 'Txikia', 'Compacta'], $names);
                self::assertSame($canEdit ? 1 : 0, substr_count($html, '<h2>Traducir Karga · Español</h2>'));
                self::assertSame($canEdit ? 1 : 0, substr_count($html, '<h2>Editar Compacta · Español</h2>'));
                self::assertCount($canEdit ? 1 : 0, $xpath->query('//summary[starts-with(normalize-space(.), "Traducir Karga")]'));
            }
        }
    }

    public function testIncompleteClassificationCannotReplaceHiddenAssignments(): void
    {
        $editor = [
            'categories' => [['public_id' => 'c', 'name' => 'Categoría']],
            'selected_categories' => ['c'],
            'canonical_category' => 'c',
            'tags' => [['public_id' => 't', 'name' => 'Etiqueta']],
            'selected_tags' => ['t'],
        ];
        $action = 'action="/manage/commerce/products/taxonomies/save"';
        self::assertStringContainsString($action, $this->renderProduct($editor));
        foreach ([
            ['canonical_category' => 'hidden'],
            ['selected_categories' => ['c', 'hidden']],
            ['selected_tags' => ['t', 'hidden']],
            ['categories' => []],
        ] as $missing) {
            $html = $this->renderProduct($missing + $editor);
            self::assertStringNotContainsString($action, $html);
            self::assertStringContainsString('la clasificación está bloqueada', $html);
            self::assertStringContainsString('Guardar producto', $html);
        }
    }

    public function testUnavailableMediaBlocksReplacementButLeavesOtherSectionsUsable(): void
    {
        $assets = [['public_id' => 'other'], ['public_id' => 'cover'], ['public_id' => 'older']];
        $editor = [
            'primary_locale' => 'es',
            'product_media' => [
                ['public_id' => 'cover', 'role' => 'cover'],
                ['public_id' => 'older', 'role' => 'gallery'],
            ],
        ];
        $action = 'action="/manage/commerce/products/media/save"';
        $complete = $this->renderProduct(['media_assets' => $assets] + $editor);
        self::assertStringContainsString($action, $complete);
        self::assertLessThan(strpos($complete, 'name="roles[other]"'), strpos($complete, 'name="roles[older]"'));
        foreach ([array_slice($assets, 0, 2), []] as $partial) {
            $html = $this->renderProduct(['media_assets' => $partial] + $editor);
            self::assertStringNotContainsString($action, $html);
            self::assertStringContainsString('la galería está bloqueada', $html);
            self::assertStringContainsString('href="/manage/media"', $html);
            self::assertStringContainsString('Guardar producto', $html);
        }
    }

    /** @param array<string, mixed> $editor */
    private function renderProduct(array $editor): string
    {
        $product = new LocalizedProduct(
            '10000000-0000-4000-8000-000000000001', null, 'es', 'es', false, 'Modelo', 'modelo',
            null, null, null, null, ProductEditorialStatus::DRAFT, ProductAvailabilityStatus::AVAILABLE, null, null, 1
        );
        return (new CommerceAdminHtmlRenderer())->productForm(
            '/manage/commerce', ['es'], 'es', 'csrf', new WebAdminShellContext('/manage', null),
            $product, editor: $editor, canUseTaxonomies: true, canUseMedia: isset($editor['media_assets'])
        );
    }

    public function testMissingAttributeOptionsNeverOfferAnImpossibleSave(): void
    {
        $editor = [
            'categories' => [['public_id' => 'c', 'name' => 'Categoría']],
            'attributes' => [
                ['name' => '<Medida>', 'type' => 'select', 'public_id' => 'size', 'options' => []],
                ['name' => 'Colores', 'type' => 'multiselect', 'public_id' => 'colors'],
                ['name' => 'Material', 'type' => 'select', 'public_id' => 'fabric',
                    'options' => [['public_id' => 'wood', 'label' => 'Madera']]],
            ],
        ];
        foreach ([false, true] as $canManage) {
            $editor['can_manage_categories'] = $canManage;
            $html = $this->renderProduct($editor);
            self::assertStringContainsString('&lt;Medida&gt;', $html);
            self::assertSame(2, substr_count($html, 'aún no tiene opciones'));
            self::assertSame(1, substr_count($html, 'action="/manage/commerce/products/attributes/save"'));
            self::assertStringContainsString('name="attribute" value="fabric"', $html);
            self::assertSame($canManage, str_contains($html, 'href="/manage/commerce/taxonomies?tab=attributes"'));
        }
    }
}
