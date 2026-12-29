<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use InvalidArgumentException;
use RuntimeException;

/** A fixed set of category IDs. A closed scope never goes to the repository. */
final class CalendarPublicCategoryScope
{
    private function __construct(public readonly array $categories, public readonly array $ids) {}
    public static function closed(): self { return new self([], []); }
    public function isClosed(): bool { return $this->ids === []; }

    public function intersect(self $limit): self
    {
        $categories = array_values(array_filter($this->categories,
            static fn(array $category): bool => in_array($category['public_id'], $limit->ids, true)));
        return new self($categories, array_column($categories, 'public_id'));
    }

    public static function resolve(array $slugs, array $directories, string $locale, bool $localizedSlugs = false): self
    {
        if ($slugs === []) throw new RuntimeException('calendar.public.scope_empty');
        $resolved = []; $ids = [];
        foreach ($slugs as $slug) {
            $found = null; foreach ($directories as $category) if (is_array($category) && ($category['slug'] ?? null) === $slug) { $found = $category; break; }
            $id = $found['public_id'] ?? null;
            if (!is_array($found) || !is_string($id) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $id) !== 1) throw new RuntimeException('calendar.public.scope_missing');
            $translation = $found['localizations'][$locale] ?? [];
            if ($localizedSlugs) $slug = $translation['slug'] ?? $slug;
            $resolved[] = ['public_id' => $id, 'slug' => $slug, 'name' => is_string($translation['name'] ?? null) ? $translation['name'] : ($found['name'] ?? $slug), 'color' => CalendarPublicText::color($found['color'] ?? null)];
            $ids[] = $id;
        }
        return new self($resolved, array_values(array_unique($ids)));
    }
    public function selected(?string $slug): self
    {
        if ($slug === null || $slug === '') return $this;
        foreach ($this->categories as $category) if ($category['slug'] === $slug) return new self([$category], [$category['public_id']]);
        throw new InvalidArgumentException('calendar.public.category_outside_scope');
    }
    public function visibleCategories(array $event): array
    {
        return array_values(array_filter($event['categories'] ?? [],
            fn($category): bool => is_array($category) && in_array($category['public_id'] ?? null, $this->ids, true)));
    }
    public function containsEvent(array $event): bool
    {
        foreach ($event['categories'] ?? [] as $category) if (is_array($category) && in_array($category['public_id'] ?? null, $this->ids, true)) return true;
        return false;
    }
}
