#!/usr/bin/env php
<?php

use App\Core\Support\Paths;

$autoload = __DIR__ . '/../../vendor/autoload.php';
if (file_exists($autoload)) {
    require $autoload;
}

Paths::setProjectRoot(dirname(__DIR__, 2));
$appPath    = Paths::appPath();
$publicPath = Paths::publicPath();

// Load available languages
$langs = require $appPath . '/config/langs.php';
$routes = require $appPath . '/config/routes/get.php';

if ($argc < 2) {
    fwrite(STDERR, "Usage: php App/tools/update-languages.php <slug> [--prune-unused]\n");
    exit(1);
}

$slug = $argv[1];
$pruneUnused = in_array('--prune-unused', array_slice($argv, 2), true);

// Validate the complete catalog set before the first possible write. This
// prevents a later malformed language from leaving earlier files half-updated.
validate_language_catalogs($appPath . '/config/languages');

function collect_views(array $routes): array {
    global $publicPath, $appPath;
    $out = [];
    $base = realpath($publicPath);
    foreach ($routes as $langRoutes) {
        foreach ($langRoutes as $info) {
            if (!isset($info['content'], $info['view'])) {
                continue;
            }
            $viewPath = $info['view'];
            if ($base !== false) {
                $viewPath = realpath($base . '/' . $viewPath);
            } else {
                $viewPath = realpath($viewPath);
            }
            if ($viewPath !== false && file_exists($viewPath)) {
                $out[$info['content']] = $viewPath;
            }
        }
    }

    $viewsDir = realpath($appPath . '/views');
    if ($viewsDir !== false) {
        $files = glob($viewsDir . '/*.php');
        if ($files !== false) {
            foreach ($files as $file) {
                $basename = basename($file, '.php');
                if ($basename === '') {
                    continue;
                }
                if ($basename[0] === '_') {
                    continue;
                }
                if (!isset($out[$basename])) {
                    $real = realpath($file);
                    if ($real !== false) {
                        $out[$basename] = $real;
                    }
                }
            }
        }
    }

    return $out;
}

function view_aliases(string $view): array {
    $normalized = str_replace('\\', '/', $view);
    $basename = basename($normalized);
    $filename = pathinfo($basename, PATHINFO_FILENAME);
    $bare = ltrim($filename, '_');

    return array_values(array_unique(array_filter(
        [$basename, $filename, $bare],
        static fn(string $alias): bool => $alias !== ''
    )));
}

function collect_route_view_aliases(array $routes): array {
    $aliases = [];
    foreach ($routes as $langRoutes) {
        foreach ($langRoutes as $info) {
            if (!isset($info['content'], $info['view'])) {
                continue;
            }

            $content = (string) $info['content'];
            $view = (string) $info['view'];
            if ($content === '' || $view === '') {
                continue;
            }

            foreach (view_aliases($view) as $alias) {
                $aliases[$alias][$content] = true;
            }
        }
    }

    return $aliases;
}

$routeContents = [];
foreach ($routes as $langRoutes) {
    foreach ($langRoutes as $info) {
        if (!isset($info['content'], $info['view'])) {
            continue;
        }
        $routeContents[$info['content']] = true;
    }
}

$views = collect_views($routes);
$routeViewAliases = collect_route_view_aliases($routes);
$templateMap = load_template_map($appPath . '/config/languages/templates/es.json');

function match_slugs_by_view(
    string $slug,
    array $views,
    array $routeViewAliases
): array {
    $routeMatches = [];
    foreach (view_aliases($slug) as $alias) {
        foreach (array_keys($routeViewAliases[$alias] ?? []) as $content) {
            if (isset($views[$content])) {
                $routeMatches[$content] = true;
            }
        }
    }
    if ($routeMatches !== []) {
        return array_keys($routeMatches);
    }

    $normalized = basename(str_replace('\\', '/', $slug));
    $filename = pathinfo($normalized, PATHINFO_FILENAME);

    $matches = [];
    $fallback = [];
    foreach ($views as $candidate => $path) {
        $base = basename($path);
        $name = pathinfo($base, PATHINFO_FILENAME);
        if ($normalized === $base || ($filename !== '' && $filename === $name)) {
            if ($filename !== '' && $candidate === $name) {
                $fallback[] = $candidate;
                continue;
            }
            $matches[] = $candidate;
        }
    }

    if ($matches !== []) {
        return array_values(array_unique($matches));
    }

    return array_values(array_unique(array_merge($matches, $fallback)));
}

function is_non_translatable_key(string $key): bool
{
    return substr($key, -9) === '_classVar';
}

// --- Collect controllers from view (and global includes when needed) ---
// Map of slug => list of controller calls
$controllersBySlug = [];
// Map of controller (name#index) => slugs that use it via global includes
$globalUsage = [];
$requestedSlugs = [];
// Inline language keys discovered within files grouped by slug
$inlineKeysBySlug = [];
// Usage map for inline keys found inside global includes
$inlineGlobalUsage = [];

/**
 * Recursively parse a PHP file to collect controller calls.
 *
 * @param string $file     Path to the PHP file
 * @param string $target   Slug to which discovered controllers belong
 * @param array  $map      Accumulator of slug => controller[]
 * @param array  $visited  Tracks processed files to avoid loops
 */
function resolve_include_path(string $include, string $currentFile): ?string {
    global $publicPath;
    $candidates = [
        $include,
        dirname($currentFile) . '/' . $include,
        $publicPath . '/' . $include,
    ];
    foreach ($candidates as $p) {
        $real = realpath($p);
        if ($real !== false) {
            return $real;
        }
    }
    return null;
}

function merge_inline_key_sets(array &$target, array $incoming): void {
    foreach ($incoming as $key => $props) {
        if (!isset($target[$key])) {
            $target[$key] = is_array($props) ? array_values(array_unique($props)) : [];
            continue;
        }

        $existing = $target[$key];
        if (!is_array($existing)) {
            $existing = [];
        }

        if (!is_array($props) || $props === []) {
            $target[$key] = $existing;
            continue;
        }

        $target[$key] = array_values(array_unique(array_merge($existing, $props)));
    }
}

function extract_inline_lang_keys(string $content): array {
    $keys = [];

    $patterns = [
        '/data-lang\s*=\s*"([^"]+)"/',
        "/data-lang\s*=\s*'([^']+)'/",
    ];

    foreach ($patterns as $pattern) {
        if (preg_match_all($pattern, $content, $matches)) {
            foreach ($matches[1] as $key) {
                if ($key === '' || strpos($key, '{$pad}') !== false) {
                    continue;
                }
                if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) {
                    continue;
                }
                if (substr($key, -1) === '_') {
                    continue;
                }
                if (!isset($keys[$key])) {
                    $keys[$key] = [];
                }
            }
        }
    }

    $translatableProps = [
        'text' => true,
        'title' => true,
        'content' => true,
        'alt' => true,
        'placeholder' => true,
        'value' => true,
        'href' => true,
        'src' => true,
        'label' => true,
        'legend' => true,
        'description' => true,
        'subtitle' => true,
        'copy' => true,
        'button' => true,
        'btn' => true,
        'url' => true,
        'target' => true,
        'rel' => true,
        'icon' => true,
        'image' => true,
        'aria_label' => true,
        'aria-labelledby' => true,
        'aria_labelledby' => true,
        'aria-describedby' => true,
        'aria_describedby' => true,
        'aria-hidden' => true,
        'aria_hidden' => true,
        'aria-expanded' => true,
        'aria_expanded' => true,
        'aria-controls' => true,
        'aria_controls' => true,
        'aria-current' => true,
        'aria_current' => true,
        'aria-pressed' => true,
        'aria_pressed' => true,
        'aria-live' => true,
        'aria_live' => true,
        'aria-role' => true,
        'aria_role' => true,
        'aria-selected' => true,
        'aria_selected' => true,
        'aria-sort' => true,
        'aria_sort' => true,
        'aria-checked' => true,
        'aria_checked' => true,
        'aria-owns' => true,
        'aria_owns' => true,
        'aria-haspopup' => true,
        'aria_haspopup' => true,
        'aria-modal' => true,
        'aria_modal' => true,
        'aria-level' => true,
        'aria_level' => true,
        'aria-atomic' => true,
        'aria_atomic' => true,
        'aria-relevant' => true,
        'aria_relevant' => true,
        'aria-setsize' => true,
        'aria_setsize' => true,
        'aria-posinset' => true,
        'aria_posinset' => true,
        'aria-valuemin' => true,
        'aria_valuemin' => true,
        'aria-valuemax' => true,
        'aria_valuemax' => true,
        'aria-valuenow' => true,
        'aria_valuenow' => true,
        'aria-valuetext' => true,
        'aria_valuetext' => true,
        'aria-orientation' => true,
        'aria_orientation' => true,
        'aria-placeholder' => true,
        'aria_placeholder' => true,
        'aria-roledescription' => true,
        'aria_roledescription' => true,
        'aria-details' => true,
        'aria_details' => true,
        'aria-keyshortcuts' => true,
        'aria_keyshortcuts' => true,
        'aria-errormessage' => true,
        'aria_errormessage' => true,
        'aria-flowto' => true,
        'aria_flowto' => true,
        'aria-autocomplete' => true,
        'aria_autocomplete' => true,
        'aria-multiline' => true,
        'aria_multiline' => true,
        'aria-required' => true,
        'aria_required' => true,
        'aria-readonly' => true,
        'aria_readonly' => true,
        'aria-busy' => true,
        'aria_busy' => true,
        'aria-activedescendant' => true,
        'aria_activedescendant' => true,
        'aria-dropeffect' => true,
        'aria_dropeffect' => true,
        'aria-grabbed' => true,
        'aria_grabbed' => true,
        'aria-invalid' => true,
        'aria_invalid' => true,
        'aria-colcount' => true,
        'aria_colcount' => true,
        'aria-colindex' => true,
        'aria_colindex' => true,
        'aria-colspan' => true,
        'aria_colspan' => true,
        'aria-rowcount' => true,
        'aria_rowcount' => true,
        'aria-rowindex' => true,
        'aria_rowindex' => true,
        'aria-rowspan' => true,
        'aria_rowspan' => true,
        'meta' => true,
        'og' => true,
        'twitter' => true,
    ];

    if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)->([A-Za-z_][A-Za-z0-9_]*)/', $content, $props, PREG_SET_ORDER)) {
        $skip = [
            'GLOBALS' => true,
            'this' => true,
            '_GET' => true,
            '_POST' => true,
            '_REQUEST' => true,
            '_SERVER' => true,
            '_COOKIE' => true,
            '_SESSION' => true,
            '_FILES' => true,
            '_ENV' => true,
        ];

        foreach ($props as $match) {
            $var = $match[1];
            if (isset($skip[$var])) {
                continue;
            }

            $key = $var;
            // A local object such as $entry->text is not evidence of a
            // catalog key. Only enrich keys already declared explicitly by
            // data-lang; controller-backed globals are discovered separately
            // by extract_keys().
            $prop = strtolower($match[2]);
            $isAria = strncmp($prop, 'aria', 4) === 0;
            $looksTranslatable = $isAria
                || isset($translatableProps[$prop])
                || str_contains($prop, 'title')
                || str_contains($prop, 'text')
                || str_contains($prop, 'label');
            if (!isset($keys[$key]) || !$looksTranslatable) {
                continue;
            }

            $keys[$key][$match[2]] = true;
        }
    }

    if ($keys === []) {
        return [];
    }

    foreach ($keys as $key => $map) {
        $keys[$key] = array_keys($map);
    }

    return $keys;
}

function find_controller_call_end(string $content, int $openOffset): ?int {
    $length = strlen($content);
    $depth = 0;
    $quote = null;
    $escaped = false;
    $lineComment = false;
    $blockComment = false;

    for ($i = $openOffset; $i < $length; $i++) {
        $char = $content[$i];
        $next = $i + 1 < $length ? $content[$i + 1] : '';

        if ($lineComment) {
            if ($char === "\n" || $char === "\r") {
                $lineComment = false;
            }
            continue;
        }

        if ($blockComment) {
            if ($char === '*' && $next === '/') {
                $blockComment = false;
                $i++;
            }
            continue;
        }

        if ($quote !== null) {
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($char === '\\') {
                $escaped = true;
                continue;
            }
            if ($char === $quote) {
                $quote = null;
            }
            continue;
        }

        if ($char === '/' && $next === '/') {
            $lineComment = true;
            $i++;
            continue;
        }
        if ($char === '#') {
            $lineComment = true;
            continue;
        }
        if ($char === '/' && $next === '*') {
            $blockComment = true;
            $i++;
            continue;
        }
        if ($char === "'" || $char === '"') {
            $quote = $char;
            continue;
        }
        if ($char === '(') {
            $depth++;
            continue;
        }
        if ($char === ')') {
            $depth--;
            if ($depth === 0) {
                return $i;
            }
        }
    }

    return null;
}

function extract_include_paths(string $content): array {
    $paths = [];
    $patterns = [
        "/(?:include|require)(?:_once)?\s*(?:\(|\s)\s*['\"]([^'\"]+)['\"]\s*\)?/",
        "/(?:include|require)(?:_once)?\s*(?:\(|\s)\s*__DIR__\s*\.\s*['\"]([^'\"]+)['\"]\s*\)?/",
    ];

    foreach ($patterns as $pattern) {
        if (!preg_match_all($pattern, $content, $matches)) {
            continue;
        }
        foreach ($matches[1] as $path) {
            $paths[$path] = true;
        }
    }

    return array_keys($paths);
}

function mask_nested_controller_calls(string $call): string {
    if (!preg_match_all(
        '/\bcontroller\s*\(/',
        $call,
        $matches,
        PREG_OFFSET_CAPTURE
    )) {
        return $call;
    }

    $ranges = [];
    foreach ($matches[0] as $match) {
        $start = $match[1];
        if ($start === 0) {
            continue;
        }
        $openOffset = strpos($call, '(', $start);
        if ($openOffset === false) {
            continue;
        }
        $endOffset = find_controller_call_end($call, $openOffset);
        if ($endOffset !== null) {
            $ranges[] = [$start, $endOffset];
        }
    }

    foreach (array_reverse($ranges) as [$start, $end]) {
        $call = substr_replace(
            $call,
            str_repeat(' ', $end - $start + 1),
            $start,
            $end - $start + 1
        );
    }

    return $call;
}

function decode_static_php_string_token(string $literal): ?string {
    $length = strlen($literal);
    if ($length < 2) {
        return null;
    }

    $quote = $literal[0];
    if (($quote !== "'" && $quote !== '"') || $literal[$length - 1] !== $quote) {
        return null;
    }

    $value = substr($literal, 1, -1);
    if ($quote === "'") {
        return str_replace(["\\\\", "\\'"], ["\\", "'"], $value);
    }

    return stripcslashes($value);
}

function extract_static_nav_catalog_keys(
    string $call,
    string $controllerName,
    int $index
): array {
    if ($controllerName !== 'navMegamenu01') {
        return [];
    }

    $fieldProperties = [
        'intro_key' => ['text'],
        'follow_key' => ['text'],
        'text_key' => ['text'],
        'address_key' => ['text'],
        'label_key' => ['text'],
        'link_key' => ['href', 'title'],
        'map_link_key' => ['title'],
        'image_key' => ['src', 'alt', 'title'],
        'map_image_key' => ['src', 'alt', 'title'],
        'href_key' => [],
        'number_key' => [],
    ];
    $prefix = $controllerName . '_' . sprintf('%02d', $index) . '_';
    $tokens = token_get_all('<?php ' . mask_nested_controller_calls($call) . ';');
    $significant = [];

    foreach ($tokens as $token) {
        if (is_array($token) && in_array($token[0], [
            T_OPEN_TAG,
            T_WHITESPACE,
            T_COMMENT,
            T_DOC_COMMENT,
        ], true)) {
            continue;
        }
        $significant[] = $token;
    }

    $keys = [];
    merge_key_props(
        $keys,
        $prefix . 'forward',
        ['src', 'alt', 'title']
    );
    $arrayFrames = [];
    $registerFrame = static function (array $frame) use (
        &$keys,
        $fieldProperties,
        $prefix
    ): void {
        $references = $frame['references'] ?? [];
        $contexts = $frame['contexts'] ?? [];
        $fields = $frame['fields'] ?? [];

        foreach ($references as $field => $reference) {
            if (!array_key_exists($field, $fieldProperties)) {
                continue;
            }

            $key = str_starts_with($reference, $prefix)
                ? $reference
                : $prefix . $reference;
            $properties = $fieldProperties[$field];
            if (
                $field === 'link_key'
                && (
                    isset($fields['href'])
                    || in_array('socials', $contexts, true)
                    || in_array('email', $contexts, true)
                    || in_array('phones', $contexts, true)
                )
            ) {
                $properties = ['title'];
            }
            if (
                $field === 'address_key'
                && in_array('email', $contexts, true)
            ) {
                $properties = [];
            }
            merge_key_props($keys, $key, $properties);
        }
    };
    $count = count($significant);
    for ($position = 0; $position < $count; $position++) {
        if ($significant[$position] === '[') {
            $context = null;
            if (
                $position >= 2
                && is_array($significant[$position - 1])
                && $significant[$position - 1][0] === T_DOUBLE_ARROW
                && is_array($significant[$position - 2])
                && $significant[$position - 2][0] === T_CONSTANT_ENCAPSED_STRING
            ) {
                $context = decode_static_php_string_token(
                    $significant[$position - 2][1]
                );
            }
            $contexts = array_values(array_filter(array_map(
                static fn(array $frame): ?string => $frame['context'] ?? null,
                $arrayFrames
            )));
            if ($context !== null) {
                $contexts[] = $context;
            }
            $arrayFrames[] = [
                'context' => $context,
                'contexts' => $contexts,
                'fields' => [],
                'references' => [],
            ];
            continue;
        }
        if ($significant[$position] === ']') {
            $frame = array_pop($arrayFrames);
            if (is_array($frame)) {
                $registerFrame($frame);
            }
            continue;
        }

        if ($position + 1 >= $count || $arrayFrames === []) {
            continue;
        }

        $fieldToken = $significant[$position];
        $arrowToken = $significant[$position + 1];
        if (
            !is_array($fieldToken)
            || $fieldToken[0] !== T_CONSTANT_ENCAPSED_STRING
            || !is_array($arrowToken)
            || $arrowToken[0] !== T_DOUBLE_ARROW
        ) {
            continue;
        }

        $field = decode_static_php_string_token($fieldToken[1]);
        if ($field === null) {
            continue;
        }

        $frameIndex = count($arrayFrames) - 1;
        $arrayFrames[$frameIndex]['fields'][$field] = true;
        if ($position + 2 >= $count) {
            continue;
        }

        $valueToken = $significant[$position + 2];
        if (
            !array_key_exists($field, $fieldProperties)
            || !is_array($valueToken)
            || $valueToken[0] !== T_CONSTANT_ENCAPSED_STRING
        ) {
            continue;
        }

        $reference = decode_static_php_string_token($valueToken[1]);
        if (
            $reference === null
            || !preg_match('/^[A-Za-z0-9_-]+$/', $reference)
        ) {
            continue;
        }
        $arrayFrames[$frameIndex]['references'][$field] = $reference;
    }

    while ($arrayFrames !== []) {
        $frame = array_pop($arrayFrames);
        if (is_array($frame)) {
            $registerFrame($frame);
        }
    }

    return $keys;
}

function structured_nav_catalog_is_authoritative(
    string $call,
    string $controllerName
): bool {
    if ($controllerName !== 'navMegamenu01') {
        return false;
    }

    $maskedCall = mask_nested_controller_calls($call);
    if (
        preg_match(
            '/[\'"](?:col1|col2|col3)[\'"]\s*=>\s*\[/',
            $maskedCall
        ) !== 1
    ) {
        return false;
    }

    $hasDynamicCollections = preg_match('/\.\.\./', $maskedCall) === 1
        || preg_match(
            '/[\'"](?:items|children|socials|offices|phones)[\'"]'
                . '\s*=>\s*+(?!\[|array\s*\()/i',
            $maskedCall
        ) === 1;
    if (!$hasDynamicCollections) {
        return true;
    }

    // Runtime collections cannot be proven complete through static analysis.
    // A project may opt in only after declaring every possible dynamic entry
    // as static link_key/text_key/etc. records inside catalog_contract.
    return preg_match(
        '/[\'"]catalog_dynamic_complete[\'"]\s*=>\s*true\b/i',
        $maskedCall
    ) === 1;
}

function parse_static_controller_params(string $call): array {
    $call = mask_nested_controller_calls($call);
    $params = [];

    if (preg_match_all(
        '/[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]\s*=>\s*(-?\d+)/',
        $call,
        $matches,
        PREG_SET_ORDER
    )) {
        foreach ($matches as $match) {
            $params[$match[1]] = (int) $match[2];
        }
    }

    if (preg_match_all(
        '/[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]\s*=>\s*(?:\[([^\[\]]*)\]|array\s*\(([^()]*)\))/s',
        $call,
        $matches,
        PREG_SET_ORDER
    )) {
        foreach ($matches as $match) {
            $body = $match[2] !== '' ? $match[2] : ($match[3] ?? '');
            $values = [];
            if (preg_match_all(
                '/(?:[\'"]([A-Za-z0-9_-]+)[\'"]|(\d+))\s*=>\s*(-?\d+)/',
                $body,
                $entries,
                PREG_SET_ORDER
            )) {
                foreach ($entries as $entry) {
                    $key = $entry[1] !== '' ? $entry[1] : (int) $entry[2];
                    $values[$key] = (int) $entry[3];
                }
            }
            if ($values !== []) {
                $params[$match[1]] = $values;
            }
        }
    }

    // Runtime-projected items do not consume the catalog-backed item keys.
    // Keep the zero count in this static model so non-item keys still hydrate.
    if (preg_match('/[\'"]items_data[\'"]\s*=>/', $call) === 1) {
        $params['items'] = 0;
    }

    return $params;
}

function extract_controller_calls(string $content): array {
    $calls = [];
    if (!preg_match_all(
        '/\bcontroller\s*\(\s*([\'"])([A-Za-z0-9_-]+)\1/',
        $content,
        $matches,
        PREG_SET_ORDER | PREG_OFFSET_CAPTURE
    )) {
        return $calls;
    }

    foreach ($matches as $match) {
        $start = $match[0][1];
        $openOffset = strpos($content, '(', $start);
        if ($openOffset === false) {
            continue;
        }

        $endOffset = find_controller_call_end($content, $openOffset);
        if ($endOffset === null) {
            continue;
        }

        $call = substr($content, $start, $endOffset - $start + 1);
        $matchedPrefix = $match[0][0];
        $tail = substr($call, strlen($matchedPrefix));
        $index = 0;

        if (preg_match('/^\s*,\s*(\d+)\b/', $tail, $indexMatch)) {
            $index = (int) $indexMatch[1];
        } elseif (preg_match('/^\s*,/', $tail)) {
            // A dynamic index cannot be mapped safely to a concrete language prefix.
            continue;
        }

        $calls[] = [
            'name' => $match[2][0],
            'index' => $index,
            'params' => parse_static_controller_params($call),
            'catalog_keys' => extract_static_nav_catalog_keys(
                $call,
                $match[2][0],
                $index
            ),
            'catalog_authoritative' => structured_nav_catalog_is_authoritative(
                $call,
                $match[2][0]
            ),
        ];
    }

    return $calls;
}

function parse_file(string $file, string $target, array &$map, array &$visited, string $owner, array &$usage, array &$inlineMap, array &$inlineUsage): void {
    if (isset($visited[$file]) || !file_exists($file)) {
        return;
    }
    $visited[$file] = true;
    $contents = file_get_contents($file);

    $inlineKeys = extract_inline_lang_keys($contents);
    if ($inlineKeys !== []) {
        if (!isset($inlineMap[$target])) {
            $inlineMap[$target] = [];
        }
        merge_inline_key_sets($inlineMap[$target], $inlineKeys);
        if ($target === 'global') {
            foreach (array_keys($inlineKeys) as $key) {
                $inlineUsage[$key][$owner] = true;
            }
        }
    }

    // Find include/require statements
    $includePaths = extract_include_paths($contents);
    if ($includePaths !== []) {
        $needle = DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR;
        foreach ($includePaths as $incPath) {
            $resolved = resolve_include_path($incPath, $file);
            if (!$resolved) {
                continue;
            }
            $isGlobal = str_contains($resolved, $needle);
            $slugHint = $isGlobal ? 'global' : $target;
            parse_file($resolved, $slugHint, $map, $visited, $owner, $usage, $inlineMap, $inlineUsage);
        }
    }

    // Find controller calls and their statically declared numeric parameters.
    foreach (extract_controller_calls($contents) as $ctrl) {
            $map[$target][] = $ctrl;
            if ($target === 'global') {
                $usage[$ctrl['name'] . '#' . $ctrl['index']][$owner] = true;
            }
    }
}

/**
 * Vite entrega la ruta relativa a App/views. Resolver solo dependencias
 * literales, sin ejecutar vistas, crear catálogos de parciales ni confundir
 * dos archivos de igual nombre. La CLI manual conserva sus alias históricos.
 */
function language_view_owners(string $relative, array $views, array $routeContents): array {
    global $appPath;
    $root = realpath($appPath . '/views');
    $file = $root ? realpath($root . '/' . $relative) : false;
    if (!$file || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)
        || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
        return [];
    }

    $owners = [];
    $dependencies = [];
    foreach (array_intersect_key($views, $routeContents) as $slug => $path) {
        $queue = [$path];
        $seen = [];
        while ($queue !== []) {
            $current = array_pop($queue);
            if ($current === $file) {
                $owners[] = $slug;
                break;
            }
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            if (!isset($dependencies[$current])) {
                $dependencies[$current] = [];
                foreach (extract_include_paths((string) file_get_contents($current)) as $include) {
                    $child = resolve_include_path($include, $current);
                    if ($child && str_starts_with($child, $root . DIRECTORY_SEPARATOR)
                        && is_file($child) && strtolower(pathinfo($child, PATHINFO_EXTENSION)) === 'php') {
                        $dependencies[$current][] = $child;
                    }
                }
            }
            array_push($queue, ...$dependencies[$current]);
        }
    }
    // Vistas autónomas sin ruta explícita (p. ej. la página de error).
    return $owners ?: array_keys(array_filter($views, static fn ($path) => $path === $file));
}

if ($slug === 'global') {
    $dir = $appPath . '/includes';
    $files = glob($dir . '/*.php');
    foreach ($files as $file) {
        $visited = [];
        parse_file($file, 'global', $controllersBySlug, $visited, 'global', $globalUsage, $inlineKeysBySlug, $inlineGlobalUsage);
    }
    $requestedSlugs = ['global'];
} else {
    if (($argv[2] ?? '') === '--view-file') {
        $requestedSlugs = language_view_owners($argv[3] ?? '', $views, $routeContents);
        if ($requestedSlugs === []) {
            exit(0);
        }
    } elseif (isset($views[$slug]) && isset($routeContents[$slug])) {
        $requestedSlugs = [$slug];
    } else {
        $requestedSlugs = match_slugs_by_view(
            $slug,
            $views,
            $routeViewAliases
        );
        if ($requestedSlugs === []) {
            fwrite(STDERR, "View for slug '$slug' not found\n");
            exit(1);
        }
    }

    foreach ($requestedSlugs as $viewSlug) {
        $visited = [];
        parse_file($views[$viewSlug], $viewSlug, $controllersBySlug, $visited, $viewSlug, $globalUsage, $inlineKeysBySlug, $inlineGlobalUsage);
    }
}

function key_group(string $key): string {
    if (preg_match('/^(.*?_\d{2})_/', $key, $m)) {
        return $m[1];
    }
    return strtok($key, '_');
}

function encode_json_blocks(array $data): string {
    $indent = '    ';
    $out = "{\n\n"; // match existing style with a blank line after '{'
    $first = true;
    $prev = null;
    foreach ($data as $k => $v) {
        $group = key_group($k);
        if (!$first) {
            $out .= ",\n";
            if ($group !== $prev) {
                $out .= "\n";
            }
        }
        $json = json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $json = str_replace("\n", "\n$indent", $json);
        $out .= $indent . "\"$k\": " . ltrim($json, ' ');
        $prev = $group;
        $first = false;
    }
    $out .= "\n}\n";
    return $out;
}

function template_key(string $key): string {
    if (preg_match('/^(.*?_)(\d{2})(_.+)$/', $key, $m)) {
        return $m[1] . '00' . $m[3];
    }
    return $key;
}

/**
 * @return array<string, mixed>
 */
function decode_json_catalog(string $file): array {
    $contents = file_get_contents($file);
    if ($contents === false) {
        throw new RuntimeException("No se pudo leer el JSON de idiomas: $file");
    }

    try {
        $decoded = json_decode(
            $contents,
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    } catch (JsonException $exception) {
        throw new RuntimeException(
            "JSON de idiomas no válido en $file: " . $exception->getMessage(),
            0,
            $exception
        );
    }

    if (!is_array($decoded)) {
        throw new RuntimeException(
            "El catálogo de idiomas debe ser un objeto JSON: $file"
        );
    }

    return $decoded;
}

function validate_language_catalogs(string $languageRoot): void {
    if (!is_dir($languageRoot)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $languageRoot,
            FilesystemIterator::SKIP_DOTS
        )
    );

    foreach ($iterator as $fileInfo) {
        if (
            !$fileInfo->isFile()
            || strtolower($fileInfo->getExtension()) !== 'json'
        ) {
            continue;
        }

        decode_json_catalog($fileInfo->getPathname());
    }
}

function load_template_map(string $file): array {
    $data = decode_json_catalog($file);
    $map = [];
    foreach ($data as $k => $v) {
        if (is_non_translatable_key($k)) {
            continue;
        }
        if (preg_match('/^([A-Za-z0-9_]+_\d{2})_/', $k, $m)) {
            $map[$m[1]][$k] = is_array($v) ? array_keys($v) : null;
        }
    }
    return $map;
}

function template_value_has_content($value): bool {
    if (is_array($value)) {
        foreach ($value as $item) {
            if (template_value_has_content($item)) {
                return true;
            }
        }
        return false;
    }

    return $value !== null && $value !== '';
}

function merge_template_arrays(array $primary, array $fallback): array {
    $result = $primary;
    foreach ($fallback as $key => $value) {
        if (!array_key_exists($key, $result)) {
            $result[$key] = $value;
            continue;
        }

        if (is_array($result[$key]) && is_array($value)) {
            $result[$key] = merge_template_arrays($result[$key], $value);
        }
    }

    return $result;
}

function load_language_templates(array $langs): array {
    global $appPath;
    $templates = [];
    foreach ($langs as $lang) {
        $path = $appPath . '/config/languages/templates/' . $lang . '.json';
        if (!file_exists($path)) {
            $templates[$lang] = [];
            continue;
        }

        $templates[$lang] = decode_json_catalog($path);
    }

    return $templates;
}

function build_template_fallback(array $templates, array $langs): array {
    $fallback = [];
    foreach ($langs as $lang) {
        $template = $templates[$lang] ?? [];
        foreach ($template as $key => $value) {
            if (!array_key_exists($key, $fallback)) {
                $fallback[$key] = $value;
                continue;
            }

            $current = $fallback[$key];
            if (is_array($current) && is_array($value)) {
                $fallback[$key] = merge_template_arrays($current, $value);
            }
        }
    }

    return $fallback;
}

function resolve_template_value(array $template, array $fallbackMap, string $key)
{
    $hasValue = array_key_exists($key, $template);
    $hasFallback = array_key_exists($key, $fallbackMap);
    $value = $hasValue ? $template[$key] : null;
    $fallback = $hasFallback ? $fallbackMap[$key] : null;

    if (is_array($value) && is_array($fallback)) {
        $value = merge_template_arrays($value, $fallback);
    }

    if ($hasValue) {
        return $value;
    }

    if ($hasFallback) {
        return $fallback;
    }

    return null;
}

function reuse_existing(array $ordered, string $key) {
    $len = strlen($key);
    for ($i = 0; $i < $len; $i++) {
        $char = $key[$i];
        if ($char < 'a' || $char > 'z') {
            continue;
        }
        $prefix = substr($key, 0, $i);
        $suffix = substr($key, $i + 1);
        $found = [];
        foreach ($ordered as $k => $v) {
            if ($k === $key || strlen($k) !== $len) {
                continue;
            }
            if (strncmp($k, $prefix, $i) === 0 && substr($k, $i + 1) === $suffix) {
                $found[$k[$i]] = $v;
            }
        }
        if ($found) {
            ksort($found);
            $letters = array_keys($found);
            $idx = ord($char) - ord('a');
            $ref = $letters[$idx % count($letters)];
            return $found[$ref];
        }
    }
    return null;
}

function key_matches_active_prefix(string $key, array $activePrefixes): bool {
    foreach ($activePrefixes as $prefix) {
        if (str_starts_with($key, $prefix)) {
            return true;
        }
    }

    return false;
}

function update_lang_file(
    string $dir,
    string $lang,
    array $keyMap,
    array $template,
    bool $removeMissing,
    array $fallback,
    array $activePrefixes,
    array $authoritativeCatalogPrefixes
): void {
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $file = "$dir/$lang.json";
    $data = [];
    $isNew = !file_exists($file);
    if (!$isNew) {
        $data = decode_json_catalog($file);
    }

    $originalData = $data;
    if ($removeMissing) {
        $ordered = [];
        $baseKeep = [
            'example' => true,
            'title' => true,
            'description' => true,
            'robots' => true,
            'social_image' => true,
        ];
        // A structured catalog such as navMegamenu01 owns only its exact
        // resource-instance prefix. Prune retired keys there while preserving
        // every unrelated global key. Other resources retain the conservative
        // legacy behavior because their dynamic/backend keys cannot be proven
        // unused through static discovery alone.
        foreach ($data as $k => $v) {
            if (array_key_exists($k, $keyMap)) {
                $ordered[$k] = $v;
                continue;
            }
            if ($authoritativeCatalogPrefixes !== []) {
                if (!key_matches_active_prefix(
                    $k,
                    $authoritativeCatalogPrefixes
                )) {
                    $ordered[$k] = $v;
                }
                continue;
            }
            if (key_matches_active_prefix($k, $activePrefixes)) {
                $ordered[$k] = $v;
                continue;
            }
            if (isset($baseKeep[$k])) {
                $ordered[$k] = $v;
            }
        }
    } else {
        // Keep the entire existing map during normal additive hydration.
        $ordered = $data;
    }

    if ($removeMissing) {
        foreach (array_keys($ordered) as $existingKey) {
            if (is_non_translatable_key($existingKey)) {
                unset($ordered[$existingKey]);
            }
        }
    }

    if ($isNew) {
        foreach (['example', 'title', 'description', 'robots'] as $baseKey) {
            if (isset($ordered[$baseKey])) {
                continue;
            }
            $resolved = resolve_template_value($template, $fallback, $baseKey);
            if ($resolved !== null) {
                $ordered[$baseKey] = $resolved;
            }
        }
    }

    foreach ($keyMap as $k => $props) {
        if (is_non_translatable_key($k)) {
            continue;
        }
        $tmplKey = template_key($k);
        $baseVal = resolve_template_value($template, $fallback, $tmplKey);
        $existingValue = $ordered[$k] ?? null;

        if ($props === [] || $props === null) {
            if (array_key_exists($k, $ordered)) {
                continue;
            }

            $newVal = $existingValue;
            if (!is_array($baseVal)) {
                if ($baseVal === null) {
                    $copy = reuse_existing($ordered, $k);
                    if (!is_array($copy) && $copy !== null) {
                        $newVal = $copy;
                    } else {
                        $newVal = "";
                    }
                } else {
                    $newVal = $baseVal;
                }
            } else {
                $newVal = "";
            }

            $ordered[$k] = $newVal;
            continue;
        }

        if (array_key_exists($k, $ordered) && !is_array($existingValue)) {
            continue;
        }

        $existingArr = is_array($existingValue) ? $existingValue : [];
        $base = is_array($baseVal) ? $baseVal : [];
        if ($base === []) {
            $reuse = reuse_existing($ordered, $k);
            if (is_array($reuse)) {
                $base = $reuse;
            }
        }

        $dummy = resolve_template_value($template, $fallback, 'example');
        $dummy = is_array($dummy) ? $dummy : [];

        // During an explicit prune, authoritative structured catalogs also
        // own the property shape of each entry. This removes obsolete
        // editable fields (for example a legacy `href` now fixed by the
        // sniper) without normal additive hydration rewriting user data.
        $obj = $removeMissing
            && key_matches_active_prefix($k, $authoritativeCatalogPrefixes)
            ? []
            : $existingArr;
        foreach ($props as $p) {
            if (array_key_exists($p, $existingArr)) {
                $obj[$p] = $existingArr[$p];
                continue;
            }

            if (array_key_exists($p, $base) && $base[$p] !== "") {
                $obj[$p] = $base[$p];
                continue;
            }

            if (array_key_exists($p, $dummy) && $dummy[$p] !== "") {
                $obj[$p] = $dummy[$p];
                continue;
            }

            $obj[$p] = $existingArr[$p] ?? "";
        }

        if (!array_key_exists($k, $ordered) || $ordered[$k] !== $obj) {
            $ordered[$k] = $obj;
        }
    }

    $status = 'Sin cambios';
    if ($ordered !== $originalData) {
        $encoded = encode_json_blocks($ordered);
        if (file_put_contents($file, $encoded) === false) {
            throw new RuntimeException(
                "No se pudo escribir el JSON de idiomas: $file"
            );
        }
        $status = $isNew ? 'Creado' : 'Actualizado';
    }

    echo "[update-languages] $status: $file ("
        . count($ordered)
        . " claves)\n";
}

// --- Extract language keys from controllers ---
function extract_keys(string $name, int $index): array {
    global $appPath;
    $file = $appPath . '/controllers/' . $name . '.php';
    if (!file_exists($file)) {
        return [];
    }

    $pad = sprintf('%02d', $index);
    $content = file_get_contents($file);
    $keys = [];

    // collect simple prefix variables like $pref = "navMegamenu01_{$pad}_";
    $prefixes = [];
    if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)\s*=\s*"([^"]*\{\$pad\}[^"]*)"\s*;/', $content, $m, PREG_SET_ORDER)) {
        foreach ($m as $match) {
            $prefixes[$match[1]] = str_replace('{$pad}', $pad, $match[2]);
        }
    }

    $map = [];

    $expand = function(string $raw) use ($pad, $prefixes) {
        $raw = preg_replace_callback('/\{\$([A-Za-z_][A-Za-z0-9_]*)\}/', function($v) use ($prefixes) {
            return $prefixes[$v[1]] ?? $v[0];
        }, $raw);
        return str_replace('{$pad}', $pad, $raw);
    };

    // $GLOBALS['foo']->prop
    if (preg_match_all('/\$GLOBALS\[("|\')([^"\']+)\1\]\s*->\s*([A-Za-z_][A-Za-z0-9_]*)/', $content, $m, PREG_SET_ORDER)) {
        foreach ($m as $g) {
            $key = $expand($g[2]);
            $prop = $g[3];
            if (strpos($key, '{') !== false || strpos($key, '}') !== false) continue;
            if (in_array($key, ['lang', 'arrayRutasGet'], true)) continue;
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) continue;
            if (substr($key, -1) === '_') continue;
            $map[$key][$prop] = true;
        }
    }

    $globalVars = [];

    // $GLOBALS['foo'] without property
    if (preg_match_all('/\$GLOBALS\[("|\')([^"\']+)\1\]/', $content, $m, PREG_SET_ORDER)) {
        foreach ($m as $g) {
            $key = $expand($g[2]);
            if (strpos($key, '{') !== false || strpos($key, '}') !== false) continue;
            if (in_array($key, ['lang', 'arrayRutasGet'], true)) continue;
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) continue;
            if (substr($key, -1) === '_') continue;
            if (!isset($map[$key])) {
                $map[$key] = [];
            }
        }
    }

    // $var = $GLOBALS['foo']; track property usage through $var->prop
    if (preg_match_all('/\$(?<var>[A-Za-z_][A-Za-z0-9_]*)\s*=\s*\$GLOBALS\[("|\')([^"\']+)\2\]/', $content, $assigns, PREG_SET_ORDER)) {
        foreach ($assigns as $assign) {
            $key = $expand($assign[3]);
            if (strpos($key, '{') !== false || strpos($key, '}') !== false) continue;
            if (in_array($key, ['lang', 'arrayRutasGet'], true)) continue;
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) continue;
            if (substr($key, -1) === '_') continue;
            $globalVars[$assign['var']] = $key;
            if (!isset($map[$key])) {
                $map[$key] = [];
            }
        }
    }

    if ($globalVars && preg_match_all('/\$(?<var>[A-Za-z_][A-Za-z0-9_]*)->(?<prop>[A-Za-z_][A-Za-z0-9_]*)/', $content, $props, PREG_SET_ORDER)) {
        foreach ($props as $propMatch) {
            $var = $propMatch['var'];
            if (!isset($globalVars[$var])) {
                continue;
            }
            $key = $globalVars[$var];
            $prop = $propMatch['prop'];
            $map[$key][$prop] = true;
        }
    }

    // Quoted catalog token containing the canonical _{$pad}_ separator.
    // HTML ids commonly use resource-{$pad}; treating those as translation
    // keys pollutes catalogs with entries such as sectionBlogGrid01-00.
    if (preg_match_all('/["\']([A-Za-z0-9_-]*\{\$pad\}[A-Za-z0-9_-]*)["\']/', $content, $m)) {
        foreach ($m[1] as $raw) {
            if (strpos($raw, '_{$pad}_') === false) continue;
            $key = $expand($raw);
            if (strpos($key, '{') !== false || strpos($key, '}') !== false) continue;
            if ($key === 'lang') continue;
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) continue;
            if (substr($key, -1) === '_') continue;
            if (!isset($map[$key])) {
                $map[$key] = [];
            }
        }
    }

    // data-lang="foo_{$pad}_bar"
    if (preg_match_all('/data-lang="([^"]*\{\$pad\}[^"]*)"/', $content, $m)) {
        foreach ($m[1] as $raw) {
            $key = $expand($raw);
            if (strpos($key, '{') !== false || strpos($key, '}') !== false) continue;
            if ($key === 'lang') continue;
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) continue;
            if (substr($key, -1) === '_') continue;
            if (!isset($map[$key])) {
                $map[$key] = [];
            }
        }
    }

    $result = [];
    foreach ($map as $k => $props) {
        if (is_non_translatable_key($k)) {
            continue;
        }
        $result[$k] = array_keys($props);
    }

    return $result;
}

function merge_key_props(array &$target, string $key, $props): void {
    if (!isset($target[$key]) || $target[$key] === null || $target[$key] === []) {
        $target[$key] = $props ?? [];
        return;
    }

    if (!is_array($props) || $props === []) {
        return;
    }

    $current = $target[$key];
    if (!is_array($current)) {
        $target[$key] = $props;
        return;
    }

    $target[$key] = array_values(array_unique(array_merge($current, $props)));
}

function merge_controller_params(array $current, array $incoming): array {
    foreach ($incoming as $name => $value) {
        if (!array_key_exists($name, $current)) {
            $current[$name] = $value;
            continue;
        }

        if (is_array($current[$name]) && is_array($value)) {
            foreach ($value as $key => $count) {
                $existing = $current[$name][$key] ?? 0;
                $current[$name][$key] = max((int) $existing, (int) $count);
            }
            continue;
        }

        if (is_int($current[$name]) && is_int($value)) {
            $current[$name] = max($current[$name], $value);
        }
    }

    return $current;
}

function collect_active_key_prefixes(array $controllers): array {
    $prefixes = [];
    foreach ($controllers as $controller) {
        $name = $controller['name'] ?? '';
        $index = $controller['index'] ?? null;
        if (!is_string($name) || !preg_match('/^[A-Za-z0-9_-]+$/', $name) || !is_int($index)) {
            continue;
        }
        $prefixes[$name . '_' . sprintf('%02d', $index) . '_'] = true;
    }

    return array_keys($prefixes);
}

function collect_authoritative_catalog_prefixes(array $controllers): array {
    $prefixes = [];
    foreach ($controllers as $controller) {
        if (empty($controller['catalog_authoritative'])) {
            continue;
        }

        $name = $controller['name'] ?? '';
        $index = $controller['index'] ?? null;
        if (
            !is_string($name)
            || !preg_match('/^[A-Za-z0-9_-]+$/', $name)
            || !is_int($index)
        ) {
            continue;
        }
        $prefixes[$name . '_' . sprintf('%02d', $index) . '_'] = true;
    }

    return array_keys($prefixes);
}

function nested_item_count($value, string $letter, int $index): int {
    if (!is_array($value)) {
        return max(0, (int) $value);
    }
    if (array_key_exists($letter, $value)) {
        return max(0, (int) $value[$letter]);
    }
    if (array_key_exists($index, $value)) {
        return max(0, (int) $value[$index]);
    }

    return 0;
}

function expand_nested_template_keys(
    array &$target,
    array $templateKeys,
    string $pad,
    array $params,
    array &$handled
): void {
    $nestedCount = $params['list_items'] ?? ($params['subitems'] ?? null);
    if ($nestedCount === null) {
        return;
    }

    $outerCount = isset($params['items'])
        ? max(0, min(26, (int) $params['items']))
        : (is_array($nestedCount) ? min(26, count($nestedCount)) : 0);
    if ($outerCount === 0) {
        return;
    }

    $patterns = [];
    foreach ($templateKeys as $templateKey => $props) {
        $match = null;
        if (preg_match('/^(.*?_00_)([a-z])(_list_)([a-z])(.*)$/', $templateKey, $listMatch)) {
            $match = $listMatch;
        } elseif (preg_match('/^(.*?_00_item)([a-z])(_sub)([a-z])(.*)$/', $templateKey, $subMatch)) {
            $match = $subMatch;
        }
        if ($match === null) {
            continue;
        }

        $handled[$templateKey] = true;
        $signature = $match[1] . '{outer}' . $match[3] . '{inner}' . $match[5];
        if (!isset($patterns[$signature])) {
            $patterns[$signature] = [
                'prefix' => $match[1],
                'middle' => $match[3],
                'suffix' => $match[5],
                'props' => $props,
            ];
        } else {
            $merged = [];
            merge_key_props($merged, 'props', $patterns[$signature]['props']);
            merge_key_props($merged, 'props', $props);
            $patterns[$signature]['props'] = $merged['props'];
        }
    }

    $letters = range('a', 'z');
    foreach ($patterns as $pattern) {
        for ($outerIndex = 0; $outerIndex < $outerCount; $outerIndex++) {
            $outerLetter = $letters[$outerIndex];
            $innerCount = min(
                26,
                nested_item_count($nestedCount, $outerLetter, $outerIndex)
            );
            for ($innerIndex = 0; $innerIndex < $innerCount; $innerIndex++) {
                $key = $pattern['prefix']
                    . $outerLetter
                    . $pattern['middle']
                    . $letters[$innerIndex]
                    . $pattern['suffix'];
                $key = str_replace('_00_', '_' . $pad . '_', $key);
                merge_key_props($target, $key, $pattern['props']);
            }
        }
    }
}

function expand_named_template_keys(
    array &$target,
    array $templateKeys,
    string $pad,
    array $params,
    array &$handled
): void {
    $collections = [
        'benefits' => '/^(.*?_00_benefit_)([a-z])(.*)$/',
        'items_row1' => '/^(.*?_00_row1_item_(?:text|img)_)([a-z])(.*)$/',
        'items_row2' => '/^(.*?_00_row2_item_(?:text|img)_)([a-z])(.*)$/',
    ];
    $letters = range('a', 'z');

    foreach ($collections as $param => $regex) {
        if (!isset($params[$param]) || is_array($params[$param])) {
            continue;
        }
        $count = max(0, min(26, (int) $params[$param]));
        $patterns = [];
        foreach ($templateKeys as $templateKey => $props) {
            if (!preg_match($regex, $templateKey, $match)) {
                continue;
            }
            $handled[$templateKey] = true;
            $signature = $match[1] . '{item}' . $match[3];
            if (!isset($patterns[$signature])) {
                $patterns[$signature] = [
                    'prefix' => $match[1],
                    'suffix' => $match[3],
                    'props' => $props,
                ];
            }
        }

        foreach ($patterns as $pattern) {
            for ($index = 0; $index < $count; $index++) {
                $key = $pattern['prefix'] . $letters[$index] . $pattern['suffix'];
                $key = str_replace('_00_', '_' . $pad . '_', $key);
                merge_key_props($target, $key, $pattern['props']);
            }
        }
    }
}

function collect_key_map(array $controllers, array $templateMap): array {
    $uniq = [];
    foreach ($controllers as $c) {
        $key = $c['name'].'#'.$c['index'];
        if (!isset($uniq[$key])) {
            $uniq[$key] = $c;
        } else {
            $uniq[$key]['params'] = merge_controller_params(
                $uniq[$key]['params'] ?? [],
                $c['params'] ?? []
            );
            if (!empty($c['catalog_authoritative'])) {
                $uniq[$key]['catalog_authoritative'] = true;
            }
            $incomingCatalogKeys = $c['catalog_keys'] ?? [];
            if (is_array($incomingCatalogKeys)) {
                if (
                    !isset($uniq[$key]['catalog_keys'])
                    || !is_array($uniq[$key]['catalog_keys'])
                ) {
                    $uniq[$key]['catalog_keys'] = [];
                }
                merge_inline_key_sets(
                    $uniq[$key]['catalog_keys'],
                    $incomingCatalogKeys
                );
            }
        }
    }
    $langKeys = [];
    foreach ($uniq as $c) {
        $pad = sprintf('%02d', $c['index']);
        $extracted = extract_keys($c['name'], $c['index']);
        if (!empty($c['catalog_authoritative'])) {
            $authoritativePrefix = $c['name'] . '_' . $pad . '_';
            foreach (array_keys($extracted) as $extractedKey) {
                if (str_starts_with($extractedKey, $authoritativePrefix)) {
                    unset($extracted[$extractedKey]);
                }
            }
        }
        foreach (($c['catalog_keys'] ?? []) as $catalogKey => $properties) {
            merge_key_props($extracted, $catalogKey, $properties);
        }
        $tmplGroup = $c['name'] . '_00';
        if (isset($templateMap[$tmplGroup])) {
            $tmplKeys = $templateMap[$tmplGroup];
            $params = $c['params'] ?? [];
            $handledTemplateKeys = [];
            expand_nested_template_keys($extracted, $tmplKeys, $pad, $params, $handledTemplateKeys);
            expand_named_template_keys($extracted, $tmplKeys, $pad, $params, $handledTemplateKeys);
            $items = $c['params']['items'] ?? null;
            if ($items !== null) {
                $letters = range('a','z');
                $itemPatterns = [];
                $registerItemPattern = static function (
                    array &$patterns,
                    string $prefix,
                    string $suffix,
                    $props
                ): void {
                    $signature = $prefix . "\0" . $suffix;
                    if (!isset($patterns[$signature])) {
                        $patterns[$signature] = [
                            'prefix' => $prefix,
                            'suffix' => $suffix,
                            'props' => $props ?? [],
                        ];
                        return;
                    }

                    $current = $patterns[$signature]['props'];
                    if (is_array($current) && is_array($props)) {
                        $patterns[$signature]['props'] = array_values(
                            array_unique(array_merge($current, $props))
                        );
                    }
                };
                foreach ($tmplKeys as $tKey => $props) {
                    if (isset($handledTemplateKeys[$tKey])) {
                        continue;
                    }
                    if (preg_match('/_intro_p_[a-z]$/', $tKey)) {
                        $k = str_replace('_00_', '_' . $pad . '_', $tKey);
                        merge_key_props($extracted, $k, $props);
                        continue;
                    }
                    $parts = explode('_', $tKey);
                    $last  = end($parts);
                    if (strlen($last) === 1 && ctype_lower($last) && $last !== 'p') {
                        $pref = substr($tKey, 0, -2) . '_';
                        $registerItemPattern(
                            $itemPatterns,
                            $pref,
                            '',
                            $props
                        );
                    } elseif (preg_match('/^(.*?_00_(?:[^_]+_)*)([a-z])(_.*)$/', $tKey, $m)) {
                        $registerItemPattern(
                            $itemPatterns,
                            $m[1],
                            $m[3],
                            $props
                        );
                    } else {
                        $k = str_replace('_00_', '_' . $pad . '_', $tKey);
                        merge_key_props($extracted, $k, $props);
                    }
                }
                $limit = min($items, count($letters));
                for ($j = 0; $j < $limit; $j++) {
                    $letter = $letters[$j];
                    foreach ($itemPatterns as $pattern) {
                        $pref = $pattern['prefix'];
                        $suf = $pattern['suffix'];
                        $props = $pattern['props'];
                        $k = str_replace('_00_', '_' . $pad . '_', $pref) . $letter . $suf;
                        merge_key_props($extracted, $k, $props);
                    }
                }
            } else {
                foreach ($tmplKeys as $tKey => $props) {
                    $k = str_replace('_00_', '_' . $pad . '_', $tKey);
                    merge_key_props($extracted, $k, $props);
                }
            }
        }
        foreach ($extracted as $k => $props) {
            if (is_non_translatable_key($k)) {
                continue;
            }
            if (isset($langKeys[$k])) {
                $langKeys[$k] = array_unique(array_merge($langKeys[$k], $props));
            } else {
                $langKeys[$k] = $props;
            }
        }
    }
    foreach (array_keys($langKeys) as $key) {
        if (is_non_translatable_key($key)) {
            unset($langKeys[$key]);
        }
    }

    return $langKeys;
}

$langTemplates = load_language_templates($langs);
$templateFallback = build_template_fallback($langTemplates, $langs);

$slugsToProcess = $requestedSlugs;
if (!in_array('global', $slugsToProcess, true) && !empty($controllersBySlug['global'])) {
    $slugsToProcess[] = 'global';
}
$primarySlugs = array_values(array_filter($requestedSlugs, fn($s) => $s !== 'global'));

foreach ($slugsToProcess as $targetSlug) {
    if ($targetSlug === 'global') {
        $candidates = $controllersBySlug['global'] ?? [];
        if ($primarySlugs === []) {
            $list = $candidates;
        } else {
            $list = [];
            foreach ($candidates as $ctrl) {
                $key = $ctrl['name'] . '#' . $ctrl['index'];
                foreach ($primarySlugs as $originSlug) {
                    if (isset($globalUsage[$key][$originSlug])) {
                        $list[] = $ctrl;
                        break;
                    }
                }
            }
        }
    } else {
        $list = $controllersBySlug[$targetSlug] ?? [];
    }

    if ($targetSlug === 'global' && empty($list)) {
        continue;
    }

    $langKeys = collect_key_map($list, $templateMap);
    $activePrefixes = collect_active_key_prefixes($list);
    $authoritativeCatalogPrefixes = collect_authoritative_catalog_prefixes(
        $list
    );

    $inlineKeys = $inlineKeysBySlug[$targetSlug] ?? [];
    if ($targetSlug === 'global' && $primarySlugs !== []) {
        $filtered = [];
        foreach ($inlineKeys as $key => $props) {
            foreach ($primarySlugs as $originSlug) {
                if (isset($inlineGlobalUsage[$key][$originSlug])) {
                    $filtered[$key] = $props;
                    break;
                }
            }
        }
        $inlineKeys = $filtered;
    }

    merge_inline_key_sets($langKeys, $inlineKeys);

    foreach ($langs as $lang) {
        $dir = $appPath . '/config/languages/' . $targetSlug;
        $template = $langTemplates[$lang] ?? [];
        // Hydration is non-destructive by default. Removing unused entries is
        // an explicit maintenance operation because static discovery cannot
        // prove that a key is not consumed by dynamic or backend code.
        $removeMissing = $pruneUnused
            && (
                $targetSlug !== 'global'
                || $authoritativeCatalogPrefixes !== []
            );
        $file = "$dir/$lang.json";
        if (!$langKeys && !file_exists($file)) {
            continue;
        }
        update_lang_file(
            $dir,
            $lang,
            $langKeys,
            $template,
            $removeMissing,
            $templateFallback,
            $activePrefixes,
            $authoritativeCatalogPrefixes
        );
    }
}
