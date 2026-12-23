<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use InvalidArgumentException;

/** Trusted project presentation, not a visitor-selected category permission. */
final class CalendarPublicCollectionDefinition
{
    public function __construct(
        public readonly string $key,
        public readonly array $paths,
        public readonly array $content,
        public readonly array $categorySlugs,
        public readonly array $copyKeys,
        public readonly string $defaultView = 'month',
        public readonly int $upcomingLimit = 6,
        public readonly int $instance = 80,
        public readonly ?string $contentFallbackLocale = null,
    ) {
        if (!CalendarPublicConfig::validSlug($key) || $paths === [] || array_is_list($paths) || array_keys($paths) !== array_keys($content)
            || !array_is_list($categorySlugs) || $categorySlugs === [] || count($categorySlugs) > 32
            || count(array_unique($categorySlugs, SORT_REGULAR)) !== count($categorySlugs)
            || !in_array($defaultView, ['year','month','week'], true) || $upcomingLimit < 0 || $upcomingLimit > 26 || $instance < 0 || $instance > 99) self::invalid();
        foreach ($categorySlugs as $slug) if (!is_string($slug) || !CalendarPublicConfig::validSlug($slug)) self::invalid();
        foreach ($paths as $locale => $path) {
            if (!is_string($locale) || preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/', $locale) !== 1
                || !is_string($path) || ($path !== '/' && preg_match('~\A/(?:[a-z0-9][a-z0-9_-]*/)+\z~', $path) !== 1)
                || preg_match('~\A/(?:admin|api)(?:/|$)~', $path)) self::invalid();
            if (!is_string($content[$locale]) || preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,149}\z/', $content[$locale]) !== 1) self::invalid();
        }
        if ($contentFallbackLocale !== null && !array_key_exists($contentFallbackLocale, $paths)) self::invalid();
        if (array_diff(array_keys($copyKeys), ['heading','intro','upcoming','empty','all']) !== []) self::invalid();
        foreach (['heading','intro','upcoming','empty'] as $kind) {
            if (!is_string($copyKeys[$kind] ?? null) || preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{0,179}\z/', $copyKeys[$kind]) !== 1) self::invalid();
        }
        if(isset($copyKeys['all'])&&(!is_string($copyKeys['all'])||preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{0,179}\z/',$copyKeys['all'])!==1))self::invalid();
    }
    public static function fromArray(string $key, array $data): self
    {
        if (array_diff(array_keys($data), ['paths','content','category_slugs','copy_keys','default_view','upcoming_limit','instance','content_fallback_locale']) !== []) self::invalid();
        foreach (['paths','content','category_slugs','copy_keys'] as $name) if (!is_array($data[$name] ?? null)) self::invalid();
        if (isset($data['default_view']) && !is_string($data['default_view']) || isset($data['upcoming_limit']) && !is_int($data['upcoming_limit']) || isset($data['instance']) && !is_int($data['instance'])) self::invalid();
        if (array_key_exists('content_fallback_locale',$data) && $data['content_fallback_locale'] !== null && !is_string($data['content_fallback_locale'])) self::invalid();
        return new self($key, $data['paths'], $data['content'], $data['category_slugs'], $data['copy_keys'], $data['default_view'] ?? 'month', $data['upcoming_limit'] ?? 6, $data['instance'] ?? 80, $data['content_fallback_locale'] ?? null);
    }
    public function path(string $locale): ?string { return $this->paths[$locale] ?? null; }
    private static function invalid(): never { throw new InvalidArgumentException('calendar.public.collection_invalid'); }
}
