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
            . '<span aria-hidden="true">?</span></summary>'
            . '<div data-webadmin-dialog-body><h2>' . $escape($title) . '</h2>'
            . '<ol>' . $items . '</ol></div></details>';
    }
}
