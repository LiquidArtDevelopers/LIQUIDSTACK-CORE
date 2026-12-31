<?php

declare(strict_types=1);

namespace App\Core\Communications;

/** Only accepts already authorized, sanitized PrivatePost projections. No public article routes. */
final class PrivatePublicationView
{
    private static function icon(string $icon): string
    {
        $path = match ($icon) {
            'clock' => 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18M12 7v5l3 2',
            'date' => 'M4 5h16v16H4zM4 10h16M8 3v4m8-4v4M8 15h3',
            'alert' => 'M12 3 2 21h20ZM12 10v4m0 3v.2',
            'info' => 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18M12 11v6m0-10v.2',
            'noticias' => 'M4 6h13v13H4zM17 10h4v8a1 1 0 0 1-1 1h-3M7 10h7m-7 4h4',
            default => 'M12 4c-4 0-6 3-6 7 0 3-1 4-2 6h16c-1-2-2-3-2-6 0-4-2-7-6-7Zm0 0V2m-2 18q2 2 4 0',
        };
        return '<svg aria-hidden="true" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="' . $path . '"/></svg>';
    }

    public static function render(string $kind, array $cards, string $locale, string $prefix): string
    {
        if (!$cards) return '';
        $eu = $locale === 'eu';
        $heading = $kind === 'avisos' ? ($eu ? 'Oharrak' : 'Avisos') : ($eu ? 'Barneko albisteak' : 'Noticias internas');
        $esc = static fn(string $text) => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<section class="accountPosts accountPosts--' . $kind . '"><h2>' . $heading . '</h2><div class="accountPosts-grid">';
        foreach ($cards as $card) {
            $id = 'entry-' . $esc($card['id']);
            $lang = $card['lang'] === 'eu' ? 'eu' : 'es';
            $title = $esc($card['title']);
            $file = $esc($prefix) . '/publication-image?entry=' . $esc($card['id']) . '&amp;file=';
            $image = empty($card['cover']) ? '' : '<img loading="lazy" src="' . $file . $esc($card['cover']) . '" alt="' . $esc($card['alt']) . '">';
            $content = preg_replace_callback('/src="cid:([a-f0-9]{32})"/', static fn($m) => 'loading="lazy" src="' . $file . $m[1] . '"', $card['html']);
            $html .= '<button type="button" class="accountPosts-card" aria-haspopup="dialog" aria-controls="' . $id . '">'
                . ($image ?: self::icon($card['icon'] ?? $kind)) . '<span lang="' . $lang . '">' . $title . '</span>'
                . '<span aria-hidden="true">›</span></button><dialog class="accountPosts-reader" id="' . $id . '" aria-labelledby="' . $id . '-title">'
                . '<form method="dialog"><button autofocus>' . ($eu ? 'Itxi' : 'Cerrar') . ' ×</button></form>'
                . '<article lang="' . $lang . '"><h2 id="' . $id . '-title">' . $title . '</h2>' . $image . $content . '</article></dialog>';
        }
        return $html . '</div></section>';
    }
}
