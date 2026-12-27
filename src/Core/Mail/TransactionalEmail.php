<?php

declare(strict_types=1);

namespace App\Core\Mail;

use InvalidArgumentException;
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;
use SensitiveParameter;

/** Shared email stationery. Only contentHtml may contain trusted, pre-escaped markup. */
final class TransactionalEmail
{
    private const LOGO_ID = 'liquid-art-developers@liquidstack.local';

    public static function language(string $locale): string
    {
        return match (strtolower(explode('-', str_replace('_', '-', $locale), 2)[0])) {
            'eu' => 'eu',
            'en' => 'en',
            default => 'es',
        };
    }

    public static function fromText(
        string $locale,
        string $brand,
        string $title,
        #[SensitiveParameter] string $text
    ): string {
        return self::render($locale, $brand, $title, $text);
    }

    /** Attach only to this layout. A custom message must not gain an attachment. */
    public static function embedLogo(PHPMailer $mailer): void
    {
        if (!str_contains($mailer->Body, 'src="cid:' . self::LOGO_ID . '"')) {
            return;
        }
        if (!$mailer->addEmbeddedImage(
            __DIR__ . '/liquid-art-developers.png',
            self::LOGO_ID,
            'liquid-art-developers.png',
            PHPMailer::ENCODING_BASE64,
            'image/png'
        )) {
            throw new RuntimeException('Cannot embed the Liquid Art Developers logo.');
        }
    }

    public static function render(
        string $locale,
        string $brand,
        string $title,
        #[SensitiveParameter] string $intro,
        #[SensitiveParameter] string $contentHtml = '',
        ?string $actionLabel = null,
        #[SensitiveParameter] ?string $actionUrl = null,
        #[SensitiveParameter] string $notice = ''
    ): string {
        $lang = self::language($locale);
        $footer = match ($lang) {
            'eu' => 'Mezu automatikoa',
            'en' => 'Automated message',
            default => 'Mensaje automático',
        };
        $logo = self::LOGO_ID;
        $brand = self::escape(trim($brand) !== '' ? trim($brand) : 'LiquidStack');
        $title = self::escape($title);
        $intro = $intro === '' ? '' : '<p style="margin:18px 0 0">'
            . nl2br(self::escape($intro), false) . '</p>';
        $content = $contentHtml === '' ? '' : '<div style="margin-top:22px">' . $contentHtml . '</div>';
        $action = self::button($actionLabel, $actionUrl);
        $note = $notice === '' ? '' : '<p style="margin:30px 0 0;padding-top:20px;border-top:1px solid #dfe7ea;'
            . 'color:#51616d;font-size:14px;line-height:22px">' . nl2br(self::escape($notice), false) . '</p>';

        // Table layout and inline styles keep the message usable without CSS in the head.
        return <<<HTML
<!doctype html>
<html lang="{$lang}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{$title}</title>
<style>
@media only screen and (max-width:520px) {
  .lad-pad {padding-left:22px!important;padding-right:22px!important}
  .lad-title {font-size:26px!important;line-height:32px!important}
  .lad-shell {padding:16px 8px!important}
  .lad-logo {width:48px!important;height:48px!important}
}
</style>
</head>
<body style="margin:0;padding:0;background:#eff3f5;color:#142332;font-family:Arial,Helvetica,sans-serif">
<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="#eff3f5">
<tr><td class="lad-shell" align="center" style="padding:40px 12px">
<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="max-width:600px;table-layout:fixed;border-radius:20px;overflow:hidden;font-family:Arial,Helvetica,sans-serif;text-align:left">
<tr><td class="lad-pad" style="padding:24px 40px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr><td width="72" style="vertical-align:middle"><img class="lad-logo" alt="" src="cid:{$logo}" width="60" height="60" style="display:block;border:0"></td>
<td style="font-size:18px;line-height:20px;letter-spacing:-0.5px;font-weight:bold;color:#18242d">Liquid Art<br>Developers</td></tr>
</table>
</td></tr>
<tr><td class="lad-pad" bgcolor="#112432" style="padding:32px 40px 34px;border-top:4px solid #31dfc3;overflow-wrap:anywhere;word-break:break-word">
<div style="color:#67efda;font-weight:bold;font-size:13px;line-height:20px;letter-spacing:1.6px">{$brand}</div>
<h1 class="lad-title" style="margin:12px 0 0;font-size:32px;line-height:38px;letter-spacing:-0.8px;color:#ffffff">{$title}</h1>
</td></tr>
<tr><td class="lad-pad" style="padding:14px 40px 36px;color:#304454;font-size:16px;line-height:25px;word-break:break-word;overflow-wrap:anywhere">
{$intro}{$content}{$action}{$note}
</td></tr>
<tr><td class="lad-pad" style="padding:20px 40px;border-top:1px solid #e1e9ed;color:#556779;font-size:13px;line-height:20px">
{$footer} &nbsp;&#183;&nbsp; <strong style="color:#223744">LiquidStack</strong>
</td></tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr></table>
</body>
</html>
HTML;
    }

    private static function button(?string $label, #[SensitiveParameter] ?string $url): string
    {
        if ($label === null && $url === null) {
            return '';
        }
        $parts = $url === null ? false : parse_url($url);
        if ($parts === false || trim((string) $label) === ''
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/[\x00-\x20\x7f\\\\]/', (string) $url)
            || !(($parts['scheme'] ?? '') === 'https' || (
                ($parts['scheme'] ?? '') === 'http'
                && in_array(strtolower($parts['host']), ['127.0.0.1', 'localhost', '[::1]'], true)
            ))
        ) {
            throw new InvalidArgumentException('Invalid transactional email action.');
        }

        return '<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin-top:26px">'
            . '<tr><td align="center" bgcolor="#29dfbf" style="border-radius:10px;mso-padding-alt:15px 24px">'
            . '<a href="' . self::escape($url) . '" style="display:inline-block;padding:15px 24px;'
            . 'color:#09282a;font-size:16px;line-height:22px;font-weight:bold;text-decoration:none">'
            . self::escape($label) . '</a></td></tr></table>';
    }

    private static function escape(#[SensitiveParameter] string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
