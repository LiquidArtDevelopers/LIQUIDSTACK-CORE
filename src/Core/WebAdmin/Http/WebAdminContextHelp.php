<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

/** Short, on-demand guides. WebAdmin enhances the native disclosure into a dialog. */
final class WebAdminContextHelp
{
    /** @param non-empty-list<string> $steps Plain text only. */
    public static function steps(string $title, array $steps): string
    {
        $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $items = '';
        foreach ($steps as $step) {
            $items .= '<li>' . $escape($step) . '</li>';
        }

        return '<details class="webadminHelp" data-webadmin-dialog>'
            . '<summary aria-label="' . $escape($title) . '" title="' . $escape($title) . '">'
            . '<span aria-hidden="true"><svg width="16" height="16" viewBox="0 0 16 16" focusable="false">'
            . '<circle cx="8" cy="4" r="1.25" fill="currentColor"/><path d="M7 7h1v5m-1.5 0h3" '
            . 'fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></span></summary>'
            . '<div data-webadmin-dialog-body><h2>' . $escape($title) . '</h2>'
            . '<ol>' . $items . '</ol></div></details>';
    }
}
