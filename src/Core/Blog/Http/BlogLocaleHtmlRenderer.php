<?php

declare(strict_types=1);

namespace App\Core\Blog\Http;

use App\Core\WebAdmin\Http\WebAdminUi;
use InvalidArgumentException;

/** Server-rendered language controls shared by articles and categories. */
final class BlogLocaleHtmlRenderer
{
    public static function badge(string $locale, ?string $id = null): string
    {
        $label = self::escape(BlogLocalePresentation::label($locale));
        $asset = BlogLocalePresentation::flagAsset($locale);
        $attributes = $id === null ? '' : ' id="' . self::escape($id) . '"';
        if ($asset === null) {
            $visual = '<span class="blogAdminPage__localeFallback">' . $label . '</span>';
        } else {
            // Invalidate the former Spanish crest without changing the published asset path.
            if (str_ends_with($asset, '/es.svg')) {
                $asset .= '?v=530eef6b01c8';
            }
            $visual = '<img src="' . self::escape($asset)
                . '" width="24" height="18" alt="" aria-hidden="true">'
                . '<span class="webadmin-srOnly">' . $label . '</span>';
        }

        return '<span class="blogAdminPage__locale"' . $attributes
            . ' title="' . $label . '">' . $visual . '</span>';
    }

    /**
     * Native radios preserve keyboard navigation, validation and form submission without JS.
     *
     * @param array<string, string> $paths
     */
    public static function choices(
        array $paths,
        string $id,
        string $legend,
        ?string $selected = null,
        bool $filter = false,
        bool $showPaths = true,
        string $name = 'locale'
    ): string {
        if ($paths === [] && !$filter) {
            throw new InvalidArgumentException('Missing Blog languages.');
        }

        $seen = [];
        $choices = '';
        if ($filter) {
            $choices = self::choice($name, '', '', $selected === null, true);
        }
        foreach ($paths as $locale => $path) {
            if (
                !is_string($locale)
                || preg_match('/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/', $locale) !== 1
                || !is_string($path)
                || ($showPaths && (
                    preg_match('/\A\/[^\x00-\x20?#]*\z/u', $path) !== 1
                    || isset($seen[$path])
                ))
            ) {
                throw new InvalidArgumentException('Invalid Blog language presentation.');
            }
            $seen[$path] = true;
            $choices .= self::choice(
                $name,
                $locale,
                $showPaths ? $path : '',
                $locale === $selected,
                $filter
            );
        }

        return '<fieldset class="blogLocalePicker" id="' . self::escape($id)
            . '"><legend>' . self::escape($legend) . '</legend>'
            . '<div class="blogLocalePicker__choices">' . $choices . '</div></fieldset>';
    }

    private static function choice(
        string $name,
        string $locale,
        string $path,
        bool $checked,
        bool $filter
    ): string {
        $label = $locale === '' ? WebAdminUi::text('Todos', 'Guztiak') : BlogLocalePresentation::label($locale);
        $description = $path === '' ? $label : $label . ' — ' . $path;

        return '<label class="blogLocalePicker__choice" title="' . self::escape($label) . '">'
            . '<input type="radio" name="' . self::escape($name) . '" value="'
            . self::escape($locale) . '"' . ($checked ? ' checked' : '')
            . ($filter ? ' data-blog-locale-filter aria-controls="blog-admin-results"' : ' required')
            . ' aria-label="' . self::escape($description) . '">'
            . ($locale === '' ? self::escape($label) : self::badge($locale))
            . ($path === '' ? '' : '<code>' . self::escape($path) . '</code>')
            . '</label>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
