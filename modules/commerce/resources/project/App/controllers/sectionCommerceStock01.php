<?php

declare(strict_types=1);

use App\CommercePresentation\CommerceProductViewModel;
use App\CommercePresentation\CommerceStockCard;

/**
 * sectionCommerceStock01.
 * Título de 2 a 7 palabras, acciones de 1 a 5 y aviso vacío de 4 a 20.
 * De 1 a 3 fichas de Commerce con título de 1 a 8 palabras y precio opcional.
 * @param array{
 *   items?: int, header_level?: int, items_data?: list<CommerceStockCard|CommerceProductViewModel>,
 *   selected_items?: list<string>, locale?: string, catalog_path: string, empty_path?: string,
 *   basket_add_path?: string, basket_remove_path?: string, return_to?: string,
 *   showroom?: bool, item_path?: string, '{classVar}'?: string
 * } $params
 */
function controller_sectionCommerceStock01(int $index = 0, array $params = []): string
{
    require_once __DIR__ . '/_moduleCommerceResources.php';
    require_once dirname(__DIR__) . '/app/commerce/CommerceStockCard.php';

    $limit = max(0, min(3, (int) ($params['items'] ?? 3)));
    if ($limit === 0) {
        return '';
    }
    $levels = resolve_header_levels($params, '{header-primary}', 2);
    $pad = sprintf('%02d', max(0, $index));
    $prefix = "sectionCommerceStock01_{$pad}_";
    $root = "sectionCommerceStock01-{$pad}";
    $class = $params['{classVar}'] ?? '';
    $class = is_string($class) && preg_match('/\A[a-zA-Z_][a-zA-Z0-9_-]{0,79}\z/', $class)
        && !str_starts_with($class, 'sectionCommerceStock01--items-') ? ' ' . $class : '';
    $lab = ($params['showroom'] ?? false) === true;
    $locale = liquidstack_commerce_token($params['locale'] ?? null);
    $catalog = liquidstack_commerce_path($params['catalog_path'] ?? null);
    $emptyPath = liquidstack_commerce_path($params['empty_path'] ?? null);
    $addPath = liquidstack_commerce_path($params['basket_add_path'] ?? '/_liquidstack/commerce/basket/add');
    $removePath = liquidstack_commerce_path($params['basket_remove_path'] ?? '/_liquidstack/commerce/basket/remove');
    $returnTo = liquidstack_commerce_path($params['return_to'] ?? $catalog);
    $selected = is_array($params['selected_items'] ?? null) ? $params['selected_items'] : [];
    $products = is_array($params['items_data'] ?? null) ? array_values($params['items_data']) : [];
    $escape = 'liquidstack_commerce_escape';
    $field = static fn (string $key, string $property = 'text'): string =>
        liquidstack_commerce_text(liquidstack_commerce_value($GLOBALS[$prefix . $key] ?? null, $property), 800);
    $labels = [];
    foreach (['stock', 'all', 'empty', 'add', 'remove', 'demo'] as $key) {
        $labels[$key] = $field($key);
    }
    if ($catalog === '' || $labels['stock'] === '' || $labels['all'] === ''
        || (!$lab && ($locale === '' || $returnTo === '' || $addPath === '' || $removePath === ''))) {
        return '';
    }

    $cards = '';
    $count = 0;
    for ($i = 0; $i < $limit; ++$i) {
        $letter = chr(97 + $i);
        // El showroom usa únicamente sus textos e imágenes. Nunca genera un POST.
        if ($lab) {
            $id = $root . '-' . $letter;
            $title = $field($letter . '_title');
            $price = $field($letter . '_price');
            $path = liquidstack_commerce_path($params['item_path'] ?? null);
            $image = liquidstack_commerce_path($field($letter . '_image', 'src'));
            $alt = $field($letter . '_image', 'alt');
            $caption = $field($letter . '_image', 'title');
            $demo = true;
            $reference = $labels['demo'];
            $enabled = true;
        } else {
            $card = $products[$i] ?? null;
            $product = $card instanceof CommerceStockCard ? $card->product : $card;
            if (!$product instanceof CommerceProductViewModel) {
                continue;
            }
            $id = $product->id();
            $title = liquidstack_commerce_text($product->title(), 320);
            $price = $product->commercialLabel();
            $path = liquidstack_commerce_path($product->path());
            $image = liquidstack_commerce_path($product->imageSrc());
            $alt = $product->imageAlt();
            $caption = $product->imageTitle();
            if ($image === '' && $card instanceof CommerceStockCard) {
                $image = liquidstack_commerce_path($card->placeholder);
                $alt = $caption = '';
            }
            $demo = $card instanceof CommerceStockCard && $card->example;
            $reference = $demo ? $labels['demo'] : $product->availability();
            $enabled = $product->acceptsInquiries();
        }
        if ($title === '' || $path === '' || $labels['add'] === '' || $labels['remove'] === '') {
            continue;
        }
        $chosen = in_array($id, $selected, true);
        $cardId = $root . '-' . $letter;
        $button = render('App/templates/_sectionCommerceStock01Button.html', [
            '{type}' => $lab ? 'button' : 'submit',
            '{uuid}' => $escape($id),
            '{pressed}' => $chosen ? 'true' : 'false',
            '{prefix}' => $prefix,
            '{card-id}' => $cardId,
            '{add}' => $escape($labels['add']),
            '{remove}' => $escape($labels['remove']),
            '{disabled}' => $enabled ? '' : ' disabled',
        ]);
        if (!$lab && $enabled) {
            $button = render('App/templates/_sectionCommerceStock01Form.html', [
                '{action}' => $escape($chosen ? $removePath : $addPath),
                '{uuid}' => $escape($id),
                '{locale}' => $escape($locale),
                '{return}' => $escape($returnTo),
                '{button}' => $button,
            ]);
        }
        // Las fichas públicas pertenecen al catálogo de WebAdmin. Solo las
        // fichas del showroom exponen enlaces de edición a su JSON local.
        $binding = $lab ? ' data-lang="' . $prefix . $letter . '_' : '';
        $media = $image === '' ? '' : render('App/templates/_sectionCommerceStock01Image.html', [
            '{image}' => $escape($image),
            '{image-key}' => $lab ? $binding . 'image"' : '',
            '{image-alt}' => $escape($alt),
            '{image-title}' => $caption !== '' ? ' title="' . $escape($caption) . '"' : '',
        ]);
        $cards .= render('App/templates/_sectionCommerceStock01Card.html', [
            '{card-id}' => $cardId,
            '{path}' => $escape($path),
            '{heading-tag}' => 'h' . $levels['child'],
            '{title}' => $escape($title),
            '{title-key}' => $lab ? $binding . 'title" data-lang-format="text"' : '',
            '{media}' => $media,
            '{reference}' => $escape($reference),
            '{reference-key}' => $demo ? ' data-lang="' . $prefix . 'demo" data-lang-format="text"' : '',
            '{separator}' => $price !== '' && $reference !== '' ? ' · ' : '',
            '{price}' => $escape($price),
            '{price-key}' => $lab ? $binding . 'price" data-lang-format="text"' : '',
            '{control}' => $button,
        ]);
        ++$count;
    }

    if ($count === 0 && ($lab || $products !== [] || $emptyPath === '' || $labels['empty'] === '')) {
        return '';
    }
    return render('App/templates/_sectionCommerceStock01.html', [
        '{root-id}' => $root,
        '{prefix}' => $prefix,
        '{heading-tag}' => 'h' . $levels['base'],
        '{heading}' => $escape($labels['stock']),
        '{all}' => $escape($labels['all']),
        '{catalog}' => $escape($catalog),
        '{showroom}' => $lab ? ' data-stock-showroom' : '',
        '{count}' => (string) $count,
        '{classVar}' => $class,
        '{content}' => $count > 0 ? $cards : render('App/templates/_sectionCommerceStock01Empty.html', [
            '{path}' => $escape($emptyPath),
            '{key}' => $prefix . 'empty',
            '{empty}' => $escape($labels['empty']),
        ]),
    ]);
}
