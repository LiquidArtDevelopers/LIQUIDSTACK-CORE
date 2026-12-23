<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

/** One registered render context. Canonical page and fixed category set travel
 * together; visitor query values can only narrow the latter. */
final class CalendarPublicCollectionContext
{
    public function __construct(
        public readonly CalendarPublicCollectionDefinition $definition,
        public readonly CalendarPublicCategoryScope $scope,
        public readonly string $locale,
        public readonly string $endpoint,
        public readonly array $copy = [],
    ) {}
    public function copyText(string $kind, string $fallback): string { return is_string($this->copy[$kind]['text'] ?? null) ? $this->copy[$kind]['text'] : $fallback; }
    public function copyKey(string $kind): string { return is_string($this->copy[$kind]['key'] ?? null) ? $this->copy[$kind]['key'] : ''; }
    public function pageUrl(string $view, string $date, ?string $category = null): string
    {
        $query = ['view' => $view, 'date' => $date]; if ($category !== null && $category !== '') $query['category'] = $category;
        return $this->definition->path($this->locale) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . '#calendario-' . $this->definition->key . '-' . sprintf('%02d', $this->definition->instance);
    }
    public function event(array $event, string $view, string $date, ?string $category): array
    {
        $query = ['return_collection' => $this->definition->key, 'return_locale' => $this->locale, 'return_view' => $view, 'return_date' => $date];
        if ($category !== null && $category !== '') $query['return_category'] = $category;
        $event['url'] .= (str_contains($event['url'], '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return $event;
    }
    public function publicData(): array
    {
        return ['key' => $this->definition->key, 'instance' => $this->definition->instance, 'endpoint' => $this->endpoint, 'copy' => $this->copy,
            'fixed_scope' => true, 'show_category_filter' => count($this->scope->categories) > 1];
    }
}
