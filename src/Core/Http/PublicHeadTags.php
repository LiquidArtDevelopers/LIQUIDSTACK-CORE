<?php

declare(strict_types=1);

namespace App\Core\Http;

/** Shared scripts for project-owned public heads. The container owns tag consent. */
final class PublicHeadTags
{
    private const WIDGET = 'https://webda.eus';
    private const MANAGER = 'https://www.googletagmanager.com';

    /** @param array<string,mixed> $environment */
    public static function gtm(#[\SensitiveParameter] array $environment, ?string $nonce = null): string
    {
        $id = self::containerId($environment);
        if ($id === '') {
            return '';
        }
        $attribute = self::nonce($nonce);
        $url = self::MANAGER . '/gtm.js?id=' . $id;

        return <<<HTML
<script{$attribute} async src="{$url}"></script>
<script{$attribute}>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
</script>
HTML;
    }

    /** @param array<string,mixed> $environment */
    public static function cookieLad(#[\SensitiveParameter] array $environment, ?string $nonce = null): string
    {
        $key = self::widgetKey($environment);
        if ($key === '') {
            return '';
        }
        $color = self::value($environment, 'COOKIE_LAD_COLOR');
        if (preg_match('/\A#?([0-9a-f]{6})\z/iD', $color, $matches) === 1) {
            $color = strtolower($matches[1]);
        } else {
            $color = '000000';
        }
        $url = self::WIDGET . '/apis/cookielad/loader.js?key=' . rawurlencode($key)
            . '&amp;color=' . $color . '&amp;v=1.802';

        return '<script' . self::nonce($nonce) . ' defer src="' . $url . '"></script>';
    }

    /**
     * Origins are constants, never supplied by a project setting.
     *
     * @param array<string,mixed> $environment
     * @return array<string,list<string>>
     */
    public static function sources(#[\SensitiveParameter] array $environment): array
    {
        $sources = [];
        if (self::widgetKey($environment) !== '') {
            foreach (['script', 'style', 'image', 'connect'] as $family) {
                $sources[$family] = [self::WIDGET];
            }
        }
        if (self::containerId($environment) !== '') {
            $sources['script'][] = self::MANAGER;
            foreach ([self::MANAGER, 'https://www.google-analytics.com', 'https://region1.google-analytics.com'] as $origin) {
                $sources['image'][] = $origin;
                $sources['connect'][] = $origin;
            }
            $sources['connect'][] = 'https://www.google.com';
        }

        return $sources;
    }

    private static function nonce(?string $nonce): string
    {
        return $nonce !== null && preg_match('~\A[A-Za-z0-9+/_=-]+\z~D', $nonce) === 1
            ? ' nonce="' . $nonce . '"'
            : '';
    }

    private static function containerId(#[\SensitiveParameter] array $environment): string
    {
        $id = self::value($environment, 'GTM_ID');

        return preg_match('/\AGTM-[A-Z0-9]{4,32}\z/D', $id) === 1 ? $id : '';
    }

    private static function widgetKey(#[\SensitiveParameter] array $environment): string
    {
        $key = self::value($environment, 'COOKIE_LAD_KEY');

        return preg_match('/\A[a-zA-Z0-9._-]{1,256}\z/D', $key) === 1 ? $key : '';
    }

    private static function value(#[\SensitiveParameter] array $environment, string $key): string
    {
        return is_string($environment[$key] ?? null) ? trim($environment[$key]) : '';
    }
}
