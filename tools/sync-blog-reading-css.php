<?php

declare(strict_types=1);

// The project compiles the resource with Sass. The standalone preview cannot
// depend on Vite. Only replace the marked block of native nested CSS.
$root = dirname(__DIR__) . '/modules/blog/';
$source = $root . 'resources/project/src/scss/resources/_artBlogArticle01.scss';
$target = $root . 'published/assets/blog-public.css';
$marker = '/* Blog reading layout.';
$end = '/* End Blog reading layout. */';
$read = static fn (string $file): string => str_replace("\r\n", "\n", file_get_contents($file));
$scss = $read($source);
$css = $read($target);
foreach ([$scss, $css] as $input) {
    if (substr_count($input, $marker) !== 1 || substr_count($input, $end) !== 1
        || strpos($input, $marker) >= strpos($input, $end)) {
        throw new RuntimeException('Invalid Blog reading style markers');
    }
}
$expected = substr($css, 0, strpos($css, $marker))
    . substr($scss, strpos($scss, $marker), strpos($scss, $end) - strpos($scss, $marker))
    . substr($css, strpos($css, $end));
if ($expected === $css) {
    exit(0);
}
if (in_array('--check', $argv, true)) {
    fwrite(STDERR, "Run php tools/sync-blog-reading-css.php\n");
    exit(1);
}
if (file_put_contents($target, $expected) !== strlen($expected)) {
    throw new RuntimeException('Could not write standalone Blog styles');
}
