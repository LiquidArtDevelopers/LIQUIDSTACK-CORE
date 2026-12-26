<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Calendar\Public;

use App\Core\Modules\ModuleRuntimeContext;
use Closure;
use DOMDocument;
use InvalidArgumentException;
use RuntimeException;

/** Published series and populated categories, without date filters or fallback duplicates. */
final class CalendarSitemap
{
    private const XMLNS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const XHTML = 'http://www.w3.org/1999/xhtml';
    private readonly string $origin;
    private readonly bool $indexable;

    /** @param Closure():CalendarPublicReadRepositoryInterface $reader */
    public function __construct(
        private readonly CalendarPublicConfig $config,
        array $environment,
        private readonly Closure $reader,
    ) {
        $security = new CalendarPublicSecurity($environment, $config);
        $this->origin = $security->origin;
        $host = strtolower(trim((string) parse_url($security->origin, PHP_URL_HOST), '[]'));
        $this->indexable = $config->enabled() && !$security->noindex
            && !in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    public static function current(ModuleRuntimeContext $context): self
    {
        if (!$context->environmentIsUsable()) {
            throw new RuntimeException('calendar.public.unavailable');
        }
        $config = (new CalendarPublicConfigLoader())->load(
            $context->projectRoot(), $context->languages(), $context->environment(),
        );
        return new self($config, $context->environment(), static fn () => CalendarPublicBootstrap::reader($context, $config));
    }

    /** @param 'all'|'events'|'categories' $section */
    public function render(string $section = 'all'): string
    {
        if (!in_array($section, ['all', 'events', 'categories'], true)) {
            throw new InvalidArgumentException('calendar.sitemap.section_invalid');
        }
        $xml = new DOMDocument('1.0', 'UTF-8');
        $xml->formatOutput = true;
        $root = $xml->appendChild($xml->createElementNS(self::XMLNS, 'urlset'));
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xhtml', self::XHTML);

        $groups = $this->indexable ? $this->groups(($this->reader)(), $section) : [];
        $seen = [];
        foreach ($groups as $translations) {
            foreach ($translations as $path) {
                if (isset($seen[$path])) {
                    throw new RuntimeException('calendar.sitemap.duplicate_path');
                }
                $seen[$path] = true;
                $url = $root->appendChild($xml->createElementNS(self::XMLNS, 'url'));
                $loc = $url->appendChild($xml->createElementNS(self::XMLNS, 'loc'));
                $loc->appendChild($xml->createTextNode($this->origin . $path));
                if (count($translations) > 1) {
                    foreach ($translations as $language => $alternate) {
                        $link = $url->appendChild($xml->createElementNS(self::XHTML, 'xhtml:link'));
                        $link->setAttribute('rel', 'alternate');
                        $link->setAttribute('hreflang', $language);
                        $link->setAttribute('href', $this->origin . $alternate);
                    }
                }
            }
        }
        $document = $xml->saveXML();
        if ($document === false || count($seen) > 50000 || strlen($document) > 50 * 1024 * 1024) {
            throw new RuntimeException('calendar.sitemap.invalid_document');
        }
        return $document;
    }

    /** @return array<string,array<string,string>> Canonical paths by entity and actual locale. */
    private function groups(CalendarPublicReadRepositoryInterface $reader, string $section): array
    {
        $groups = [];
        $categories = $section === 'events' ? [] : $reader->directories('categories');
        foreach ($this->config->locales() as $locale) {
            $publishedCategories = [];
            if ($section !== 'categories') {
                $groups['index'][$locale] = $this->config->indexPath($locale);
            }
            // Count real series including past events, never month filters or language fallbacks.
            $events = $reader instanceof CalendarSitemapReadInterface
                ? $reader->sitemapEvents($locale)
                : $reader->publishedEvents($locale);
            foreach ($events as $event) {
                if (!in_array($event['status'] ?? null, ['published', 'cancelled'], true)
                    || ($event['locale'] ?? null) !== $locale) {
                    continue;
                }
                $copy = $event['localizations'][$locale] ?? [];
                $path = $this->config->eventPath($locale, $copy['slug'] ?? '');
                if ($path === null || trim($copy['title'] ?? '') === '') {
                    continue;
                }
                if ($section !== 'categories') {
                    $groups['event:' . $event['public_id']][$locale] = $path;
                }
                foreach ($event['category_ids'] ?? [] as $id) {
                    $publishedCategories[$id] = true;
                }
            }
            foreach ($categories as $category) {
                if (!isset($publishedCategories[$category['public_id']])) {
                    continue;
                }
                $copy = $category['localizations'][$locale] ?? [];
                $slug = $copy['slug'] ?? $category['slug'] ?? '';
                $name = $copy['name'] ?? $category['name'] ?? '';
                $path = $this->config->categoryPath($locale, $slug);
                if ($path !== null && $name !== '') {
                    $groups['category:' . $category['public_id']][$locale] = $path;
                }
            }
        }
        return $groups;
    }
}
