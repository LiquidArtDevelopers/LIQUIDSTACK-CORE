<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Diagnostics;

use App\Core\Modules\Diagnostics\ProjectAssetInspector;
use App\Core\Modules\Diagnostics\PublicHeadScriptInspector;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfigLoader;
use PhpToken;
use Throwable;

/** Optional public Calendar diagnostics. Never affects the private editor. */
final class CalendarPublicHeadDiagnostic
{
    /**
     * Only inspect a shared head used by an enabled Calendar. A project
     * rendering its own views may have no global head or scripts at all.
     *
     * @return ?array{path:string,ready:bool,script_issues:list<array>}
     */
    public function inspect(
        string $root,
        array $languages,
        #[\SensitiveParameter] array $environment
    ): ?array {
        if (!is_file($root . '/' . CalendarPublicConfigLoader::PROJECT_FILE)) return null;
        try {
            $calendar = (new CalendarPublicConfigLoader())->load($root, $languages, $environment);
            if (!$calendar->enabled()) return null;
            if (!$this->usesSharedHead($calendar->view('index'))
                && !$this->usesSharedHead($calendar->view('event'))) return null;
        } catch (Throwable) {
            // Invalid configuration is not evidence that a head is used.
            return null;
        }

        $head = PublicHeadScriptInspector::HEAD;
        $inspection = (new ProjectAssetInspector())->inspect($root, [$head]);
        $path = $root . '/' . $head;
        $source = $inspection['ready'] && !is_link($path) && is_readable($path)
            ? @file_get_contents($path) : false;
        $scripts = is_string($source) ? (new PublicHeadScriptInspector())->inspect($source) : null;

        return [
            'path' => $head,
            'ready' => $scripts['ready'] ?? false,
            'script_issues' => $scripts['issues'] ?? [],
        ];
    }

    /** Recognize BASE's static include without executing project views. */
    private function usesSharedHead(?string $view): bool
    {
        if ($view === null || !is_readable($view)) return false;
        $source = @file_get_contents($view);
        if (!is_string($source)) return false;
        $tokens = array_values(array_filter(
            PhpToken::tokenize($source, TOKEN_PARSE),
            static fn(PhpToken $token): bool => !$token->isIgnorable()
        ));
        foreach ($tokens as $i => $token) {
            if (!$token->is([T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE])) continue;
            ++$i;
            $parentheses = ($tokens[$i]->text ?? '') === '(';
            if ($parentheses) ++$i;
            if (($tokens[$i]->id ?? null) !== T_DIR || ($tokens[$i + 1]->text ?? '') !== '.'
                || ($tokens[$i + 2]->id ?? null) !== T_CONSTANT_ENCAPSED_STRING
                || substr($tokens[$i + 2]->text, 1, -1) !== '/../includes/_globalHead.php') continue;
            $i += 3;
            if ($parentheses && ($tokens[$i++]->text ?? '') !== ')') continue;
            if (isset($tokens[$i]) && $tokens[$i]->is([';', T_CLOSE_TAG])) return true;
        }
        return false;
    }
}
