<?php

declare(strict_types=1);

namespace App\Core\Blog\StructuredContent\Rendering;

/** Project cards from the public feed without booting the public application in a draft. */
final class BlogPreviewNavigation
{
    public static function render(string $locale, array $context): string
    {
        $latest = $context['latest'] ?? false;
        [$title, $back] = match (explode('-', $locale)[0]) {
            'eu' => [$latest ? 'Azken albisteak' : 'Lotutako albisteak', 'Albiste guztiak ikusi'],
            'es' => [$latest ? 'Últimas noticias' : 'Noticias relacionadas', 'Ver todas las noticias'],
            default => [$latest ? 'Latest news' : 'Related news', 'View all news'],
        };
        $e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $items = '';
        $count = 0;
        foreach ($context['related'] ?? [] as $card) {
            if (($card['locale'] ?? null) !== $locale || !self::local($card['url'] ?? null) || empty($card['h1'])) continue;
            $thumb = $card['thumbnail'] ?? [];
            $media = self::local($thumb['src'] ?? null)
                ? '<figure class="sectionBlogRelated01-media"><img loading="lazy" src="' . $e($thumb['src'])
                    . '" alt="' . $e($thumb['alt'] ?? '') . '" width="' . (int) $thumb['width']
                    . '" height="' . (int) $thumb['height'] . '"></figure>' : '';
            $date = $card['published_at'] ?? '';
            $dateLabel = preg_replace('~^(\d{4})-(\d\d)-(\d\d).*~', '$3/$2/$1', $date);
            $items .= '<article class="sectionBlogRelated01-item">' . $media
                . '<p class="sectionBlogRelated01-date"><time datetime="' . $e($date) . '">' . $e($dateLabel) . '</time></p>'
                . '<h3><a href="' . $e($card['url']) . '">' . $e($card['h1']) . '</a></h3>'
                . '<p class="sectionBlogRelated01-excerpt">' . $e($card['excerpt'] ?? '') . '</p></article>';
            $count++;
        }
        $html = $items === '' ? '' : '<section class="sectionBlogRelated01 sectionBlogRelated01--items-' . $count
            . '"><h2>' . $title . '</h2><div class="sectionBlogRelated01-list">' . $items . '</div></section>';
        return $html . (!self::local($context['index'] ?? null) ? ''
            : '<div class="artBlogArticle01-footer artBlogArticle01-footer--newsIndex"><a class="moduleButtonType04 '
                . 'artBlogArticle01-backAction artBlogArticle01-newsIndexAction" href="' . $e($context['index'])
                . '" rel="up"><span>' . $back . '</span></a></div>');
    }

    private static function local(mixed $path): bool
    {
        return is_string($path) && str_starts_with($path, '/') && !str_starts_with($path, '//')
            && !preg_match('/[\x00-\x20\\\\]/', $path);
    }
}
