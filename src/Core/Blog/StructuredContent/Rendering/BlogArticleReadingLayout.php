<?php

declare(strict_types=1);

namespace App\Core\Blog\StructuredContent\Rendering;

use App\Core\Blog\StructuredContent\Presentation\BlogH1ModuleCatalog;
use App\Core\Blog\StructuredContent\Presentation\BlogHeaderSelection;
use App\Core\Blog\StructuredContent\Presentation\BlogHeroCatalog;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use IntlDateFormatter;

/**
 * Shared by the article and the private preview. Only inspect the renderer's
 * sanitized projection. Never reserialize the author's HTML, IDs or links.
 */
final class BlogArticleReadingLayout
{
    /** @var array<string, array{label: string, step: string, nested: bool}> */
    private array $headings = [];
    /** @var array{string,string,string,string} */
    private readonly array $labels;
    private int $minutes = 0;
    private string $lead = '';
    private bool $enabled = false;
    private string $redactionId = '';
    private bool $legacyColumn = false;
    private bool $authorNumbering = false;

    public function __construct(
        private readonly string $main,
        private readonly string $locale,
        string $scopedCss = '',
        bool $showIndex = true
    ) {
        $this->labels = match (strtolower(substr($locale, 0, 2))) {
            'es' => ['En este artículo', 'Ampliar imagen', 'Cerrar imagen', 'min de lectura'],
            'eu' => ['Artikulu honetan', 'Handitu irudia', 'Itxi irudia', 'min irakurtzeko'],
            'fr' => ['Dans cet article', 'Agrandir l’image', 'Fermer l’image', 'min de lecture'],
            'ca' => ['En aquest article', 'Amplia la imatge', 'Tanca la imatge', 'min de lectura'],
            'de' => ['In diesem Artikel', 'Bild vergrößern', 'Bild schließen', 'Min. Lesezeit'],
            default => ['In this article', 'Enlarge image', 'Close image', 'min read'],
        };
        if (!str_starts_with($main, '<div class="blogDocument ')
            || !class_exists(DOMDocument::class)) {
            return;
        }

        $tree = new DOMDocument('1.0', 'UTF-8');
        $loaded = $tree->loadHTML(
            '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'
                . $main . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        if (!$loaded) {
            return;
        }
        $query = new DOMXPath($tree);
        $this->redactionId = $tree->getElementsByTagName('div')->item(0)?->getAttribute('data-blog-redaction') ?? '';
        // Local styles on an identified text block (e.g. list spacing) are
        // independent of the page layout. Leave embeds and unknown scopes alone.
        if (str_contains($scopedCss, '[data-ls-blog-custom=')) {
            $textIds = [];
            foreach ($query->query('//*[@data-ls-blog-custom]') as $custom) {
                if ($custom instanceof DOMElement
                    && preg_match('/(?:^|\s)blogDocument__text(?:\s|$)/', $custom->getAttribute('class'))) {
                    $textIds[] = $custom->getAttribute('data-ls-blog-custom');
                }
            }
            preg_match_all('/\[data-ls-blog-custom="([^"]+)"\]/', $scopedCss, $scopes);
            if (count($scopes[1]) !== substr_count($scopedCss, '[data-ls-blog-custom=')
                || array_diff($scopes[1], $textIds) !== []) {
                return;
            }
        }
        // A foreground photo, video or a one-track flow must not force every
        // paragraph onto a full-viewport canvas. Preserve deliberate compositions.
        // Redaction tracks are validated explicitly, including three-column rows.
        foreach ($this->redactionId === '' ? $tree->getElementsByTagName('*') : [] as $node) {
            $class = $node->getAttribute('class');
            if (preg_match(
                '/\bblogDocument__(?:layout--(?![12](?:-|\b))|image--(?:wide|cover)\b'
                . '|container--(?:background|text-|padding-(?!none)))/',
                $class
            ) || (preg_match('/\bblogDocument__container--(?:width-(?:40|60|80)|align-(?:center|end))\b/', $class)
                && !preg_match('/(?:^|\s)blogDocument__layout--1(?:\s|$)/', $class))
                || (preg_match('/\bblogDocument__module--(?:width-(?:40|60|80)|align-(?:center|end))\b/', $class)
                    && !preg_match('/(?:^|\s)blogDocument__(?:text|heading|paragraph|list|image|video)(?:\s|$)/', $class))) {
                return;
            }
        }
        if ($this->redactionId === '') {
            $this->legacyColumn = self::uniformTextColumn($query);
        }
        $this->enabled = true;
        $first = $tree->getElementsByTagName('p')->item(0);
        $this->lead = self::normalize($first?->textContent ?? '');
        $text = $query->evaluate('normalize-space(//body)');
        $words = preg_match_all('/\S+/u', (string) $text);
        $this->minutes = (int) ceil($words / 225);

        if (!$showIndex) {
            return;
        }
        $links = [];
        $firstStep = null;
        $major = 0;
        $minor = 0;
        foreach ($query->query('//h2[@id] | //h3[@id]') as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $id = $node->getAttribute('id');
            $title = self::normalize($node->textContent);
            if ($title !== '' && preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/D', $id)) {
                // Only a consecutive 1./2. or 1)/2) pair at the same level wins
                // over generated counters. Never strip digits from the labels.
                if (!$this->authorNumbering) {
                    $this->authorNumbering = preg_match('/\A0?2([.)])\s+\S/u', $title, $number)
                        && $firstStep === [$node->tagName, $number[1]];
                    $firstStep = preg_match('/\A0?1([.)])\s+\S/u', $title, $number)
                        ? [$node->tagName, $number[1]] : null;
                }
                $nested = $this->redactionId !== '' && $node->tagName === 'h3' && $major > 0;
                if ($nested) {
                    $step = $major . '.' . ++$minor;
                } else {
                    $step = sprintf('%02d', ++$major);
                    $minor = 0;
                }
                $links[$id] = ['label' => $title, 'step' => $step, 'nested' => $nested];
            }
        }
        if (count($links) >= ($this->redactionId === '' ? 2 : 1)) {
            $this->headings = $links;
        }
    }

    /** A uniform legacy text column was sized against the viewport. Mixed
     * widths are intentional editor choices. Ignore media and nested tracks. */
    private static function uniformTextColumn(DOMXPath $query): bool
    {
        $width = null;
        foreach ($query->query('//*[contains(concat(" ", normalize-space(@class), " "), " blogDocument__section ")]/*') as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $class = $child->getAttribute('class');
            if (preg_match('/(?:^|\s)blogDocument__(?:image|video)(?:\s|$)/', $class)) {
                continue;
            }
            if (!preg_match('/(?:^|\s)blogDocument__(?:text|paragraph|heading|list|layout--1)(?:\s|$)/', $class)
                || !preg_match('/\bblogDocument__(?:container|module)--align-center\b/', $class)
                || !preg_match('/\bblogDocument__(?:container|module)--width-(40|60|80)\b/', $class, $match)
                || ($width !== null && $width !== $match[1])) {
                return false;
            }
            $width = $match[1];
        }
        return $width !== null;
    }

    public function html(): string
    {
        if (!$this->enabled) {
            return $this->main;
        }
        [$title, $enlarge, $close] = $this->labels;
        $html = '<div class="artBlogArticle01-reading"'
            . ($this->redactionId === '' ? '' : ' data-blog-redaction="' . self::escape($this->redactionId) . '"')
            . ($this->legacyColumn ? ' data-blog-legacy-column' : '')
            . ' data-blog-enlarge="'
            . self::escape($enlarge) . '" data-blog-close="' . self::escape($close) . '">';
        if ($this->headings !== []) {
            $html .= '<aside class="artBlogArticle01-side">'
                . '<details class="artBlogArticle01-contents" open><summary>'
                . self::escape($title) . '</summary><ol>';
            foreach ($this->headings as $id => $heading) {
                $html .= ($heading['nested'] ? '<li class="artBlogArticle01-subheading">' : '<li>')
                    . '<a href="#' . self::escape($id) . '"'
                    . ($this->authorNumbering ? '' : ' data-step="' . $heading['step'] . '"')
                    . '>' . self::escape($heading['label']) . '</a></li>';
            }
            $html .= '</ol></details></aside>';
        }
        return $html . $this->main . '</div>';
    }

    /** Keep a distinct introduction. A verbatim lead stays in the body. */
    public function intro(BlogHeaderSelection $selection, ?string $excerpt): ?string
    {
        if (!$this->splitCover($selection) || $excerpt === null) {
            return $excerpt;
        }
        $text = self::normalize($excerpt);
        if ($text === $this->lead) {
            return null;
        }
        $prefix = preg_replace('/(?:…|\.{3})$/u', '', $text);
        return is_string($prefix) && $prefix !== $text && $prefix !== ''
            && str_starts_with($this->lead, $prefix) ? null : $excerpt;
    }

    /** Plain text, escaped by the existing moduleH1 renderer. */
    public function eyebrow(
        BlogHeaderSelection $selection,
        ?DateTimeImmutable $publishedAt,
        ?string $category = null
    ): ?string {
        if (!$this->splitCover($selection)) {
            return null;
        }
        $parts = [];
        if ($category !== null && trim($category) !== '') {
            $parts[] = trim($category);
        }
        if ($publishedAt !== null) {
            // A date-only label avoids server times and ICU's literal Basque suffix placeholders.
            $date = class_exists(IntlDateFormatter::class) && strtolower(substr($this->locale, 0, 2)) !== 'eu'
                ? IntlDateFormatter::formatObject($publishedAt, [IntlDateFormatter::LONG, IntlDateFormatter::NONE], $this->locale)
                : false;
            $parts[] = is_string($date) ? $date : $publishedAt->format(
                strtolower(substr($this->locale, 0, 2)) === 'eu' ? 'Y/m/d' : 'd/m/Y'
            );
        }
        if ($this->minutes > 0) {
            $parts[] = $this->minutes . ' ' . $this->labels[3];
        }
        return $parts === [] ? null : implode(' · ', $parts);
    }

    private function splitCover(BlogHeaderSelection $selection): bool
    {
        return $this->enabled && $selection->hero() === BlogHeroCatalog::HERO07
            && $selection->h1Module() === BlogH1ModuleCatalog::TYPE04;
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
