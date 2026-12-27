<?php

declare(strict_types=1);

namespace App\CommercePresentation;

use App\Core\Commerce\CommercePublicMediaReference;
use App\Core\Commerce\Configuration\CommerceConfigLoader;
use App\Core\Commerce\Http\CommerceBasketCookie;
use App\Core\Commerce\Http\CommercePublicHttpRuntimeFactory;
use App\Core\Commerce\Http\CommercePublicMediaRoute;
use App\Core\Database\LiquidStackDatabaseEnvironmentValidator;
use App\Core\Environment\ProjectEnvironmentLoader;
use App\Core\Modules\ModuleRuntimeContext;

require_once __DIR__ . '/CommercePresentationAdapter.php';

final class CommerceSelection
{
    /** @return array{list<CommerceProductViewModel>, list<string>} */
    public static function fromCatalog(CommerceCatalogViewModel $catalog, int $limit = 3): array
    {
        return [array_slice($catalog->items(), 0, max(0, $limit)), $catalog->basketProductIds()];
    }

    /**
     * Solo las vistas que piden stock leen el catálogo. En las demás páginas
     * no se abre una sesión de carrito ni se crea una cesta si no existe.
     * @return array{list<CommerceProductViewModel>, list<string>}
     */
    public static function load(string $root, string $lang, bool $stock, array $cookies, int $limit = 3): array
    {
        if (!$stock && empty($cookies)) {
            return [[], []];
        }
        try {
            $environment = (new ProjectEnvironmentLoader())->load($root);
            $context = new ModuleRuntimeContext($root, $environment->values(), $environment->isUsable());
            if (!in_array($lang, $context->languages(), true)) {
                return [[], []];
            }
            // La cookie de sesión o la del idioma no justifican abrir la base de datos.
            if (!$stock) {
                $config = (new CommerceConfigLoader())->load($root, $context->languages(), $context->environment());
                $cookie = CommerceBasketCookie::forProject($root, $environment->values(), $config->basketTtlSeconds());
                if (!is_string($cookies[$cookie->name()] ?? null) || $cookies[$cookie->name()] === '') {
                    return [[], []];
                }
            }
            $runtime = (new CommercePublicHttpRuntimeFactory())->create($context);
            $token = $cookies[$runtime->basketCookieName() ?? ''] ?? null;
            $token = is_string($token) ? $token : null;
            if (!$stock && !$token) {
                return [[], []];
            }
            $labels = json_decode(
                file_get_contents($root . '/App/config/languages/commerce/' . $lang . '.json'),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
            $adapter = new CommerceCorePresentationAdapter(
                $runtime,
                static fn (string $key): string => $labels[$key]['text'] ?? '',
                $token
            );
            if (!$stock) {
                $selected = $adapter->inquiry($lang, [])->items();
                return [[], array_map(static fn (CommerceProductViewModel $item): string => $item->id(), $selected)];
            }
            return self::fromCatalog($adapter->catalog($lang), $limit);
        } catch (\Throwable) {
            error_log('liquidstack.commerce.catalog_unavailable');
            return [[], []];
        }
    }

    /**
     * Solo la ficha solicita alternativas. La primera página pública de Commerce
     * contiene hasta seis productos activos en el idioma de la ficha. La selección
     * de la cesta ya se conoce, por lo que esta lectura no necesita su cookie.
     *
     * @return list<CommerceProductViewModel>
     */
    public static function related(
        string $root,
        CommerceItemViewModel $item,
        string $lang,
        ?CommercePresentationAdapterInterface $adapter = null,
        ?callable $include = null
    ): array {
        $prefix = rtrim($item->catalogPath(), '/') . '/';
        if (!preg_match('/\A[a-z]{2}(?:-[a-zA-Z]{2})?\z/D', $lang) || !str_starts_with($prefix, "/$lang/")
            || $adapter instanceof CommerceDevelopmentFixtureAdapter) {
            return [];
        }

        try {
            // El renderer de fichas de CORE entrega el DTO sin el adaptador de catálogo.
            // Reutilizar el entorno ya resuelto por Application, también al aislar el renderer.
            if ($adapter === null) {
                if (!(new LiquidStackDatabaseEnvironmentValidator())->inspect($_ENV)['ready']) {
                    return [];
                }
                $context = new ModuleRuntimeContext($root, $_ENV);
                $adapter = new CommerceCorePresentationAdapter(
                    (new CommercePublicHttpRuntimeFactory())->create($context),
                    static fn (string $key): string => $GLOBALS[$key]->text ?? ''
                );
            }
            $catalog = $adapter->catalog($lang);
            $seenIds = [$item->product()->id() => true];
            $seenPaths = [rtrim($item->product()->path(), '/') => true, rtrim($item->inquiryPath(), '/') => true];
            $related = [];
            foreach ($catalog->items() as $product) {
                $path = rtrim($product->path(), '/');
                if (!$product->acceptsInquiries() || !str_starts_with($path, $prefix)
                    || isset($seenIds[$product->id()]) || isset($seenPaths[$path])
                    || ($include !== null && !$include($product))) {
                    continue;
                }
                $seenIds[$product->id()] = $seenPaths[$path] = true;
                $related[] = $product;
            }
            return $related;
        } catch (\Throwable) {
            // La ficha y su galería siguen disponibles si falla la lectura complementaria.
            error_log('liquidstack.commerce.related_unavailable');
            return [];
        }
    }

    /**
     * Cada foto es un medio de Commerce, nunca una variante de la portada.
     * La consulta pública ya resuelve idioma, permisos y variantes publicables.
     *
     * @param list<CommercePublicMediaReference> $media
     * @return list<array{src:string,srcset:string,width:int,height:int,alt:string,caption:string}>
     */
    public static function gallery(array $media): array
    {
        $photos = [];
        foreach ($media as $image) {
            if (!$image instanceof CommercePublicMediaReference || $image->role() !== 'gallery') {
                continue;
            }
            $variants = [];
            $largest = null;
            foreach ($image->variants() as $variant) {
                if ($variant['path'] !== CommercePublicMediaRoute::path($image->publicId(), $variant['width'])) {
                    continue;
                }
                $variants[] = $variant['path'] . ' ' . $variant['width'] . 'w';
                $largest = $variant;
            }
            if ($largest === null) {
                continue;
            }
            $photos[$image->publicId()] = [
                'src' => $largest['path'],
                'srcset' => implode(', ', $variants),
                'width' => $largest['width'],
                'height' => $largest['height'],
                'alt' => $image->altText(),
                'caption' => $image->caption() ?? '',
            ];
        }

        return array_values($photos);
    }
}
