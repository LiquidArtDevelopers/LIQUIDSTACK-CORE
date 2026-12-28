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
    private const PROJECT_LOGO_ID = 'project-logo@liquidstack.local';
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
        if (str_contains($mailer->Body, 'src="cid:' . self::PROJECT_LOGO_ID . '"')) {
            $logo = TransactionalEmailBrand::logo();
            if ($logo !== null && !$mailer->addEmbeddedImage(
                $logo['path'],
                self::PROJECT_LOGO_ID,
                'project-logo.png',
                PHPMailer::ENCODING_BASE64,
                'image/png'
            )) {
                throw new RuntimeException('Cannot embed the project logo.');
            }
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
        $mark = self::mark($brand);
        $align = $actionUrl !== null && $contentHtml === '' ? 'center' : 'left';
        $body = $intro === '' ? '' : self::row(nl2br(self::escape($intro), false), $align);
        $body .= $contentHtml === '' ? '' : self::row($contentHtml, 'left');
        $body .= self::button($actionLabel, $actionUrl);
        $note = $notice === '' ? '' :
            '<tr><td class="lad-pad" align="center" style="padding:0 44px 30px;background:#ffffff">'
            . '<p style="margin:0;border-top:1px solid #e1e9ed;padding-top:22px;font:14px/22px Arial,Helvetica,sans-serif;'
            . 'color:#556773">' . nl2br(self::escape($notice), false) . '</p></td></tr>';

        // Keep all vertical spacing on table cells. Mobile clients may strip the head.
        return <<<HTML
<!doctype html>
<html lang="{$lang}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="x-apple-disable-message-reformatting">
<title>{$title}</title>
<style>
@media only screen and (max-width:520px) {
  .lad-pad {padding-left:22px!important;padding-right:22px!important}
  .lad-title {font-size:26px!important;line-height:32px!important}
  .lad-shell {padding:16px 8px!important}
  .lad-logo {width:70px!important;height:70px!important}
  .lad-action {font-size:15px!important}
}
</style>
<!--[if mso]>
<style>.lad-action {background:transparent!important;line-height:20px!important;mso-line-height-rule:exactly}</style>
<![endif]-->
</head>
<body style="margin:0;padding:0;background:#edf3f4;color:#142332;font-family:Arial,Helvetica,sans-serif">
<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="#edf3f4">
<tr><td class="lad-shell" align="center" style="padding:36px 12px">
<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="max-width:600px;table-layout:fixed;border-radius:22px;overflow:hidden;font-family:Arial,Helvetica,sans-serif;text-align:left">
<tr><td class="lad-pad" bgcolor="#101b23" style="padding:14px 32px 14px 40px;background-color:#101b23;background-image:radial-gradient(ellipse at 10% 110%,#17504e 0%,#101b23 65%);border-radius:22px 22px 0 0">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr><td align="left" valign="middle" style="color:#ffffff;font:bold 22px/28px Arial,Helvetica,sans-serif;word-break:break-word">{$mark}</td>
<td width="88" align="right" valign="middle"><img class="lad-logo" alt="Liquid Art Developers" src="cid:{$logo}" width="88" height="88" style="display:block;border:0;color:#ffffff;font:12px/16px Arial,Helvetica,sans-serif"></td></tr>
</table>
</td></tr>
<tr><td class="lad-pad" align="{$align}" style="padding:38px 44px 0;word-break:break-word;overflow-wrap:anywhere">
<h1 class="lad-title" style="margin:0;font:700 32px/38px Arial,Helvetica,sans-serif;letter-spacing:-0.8px;color:#102433">{$title}</h1>
</td></tr>
{$body}
<tr><td height="34" style="font-size:0;line-height:0">&nbsp;</td></tr>
{$note}
<tr><td class="lad-pad" align="center" bgcolor="#f7fafb" style="padding:18px 32px 20px;border-radius:0 0 22px 22px;color:#566875;font:13px/20px Arial,Helvetica,sans-serif">
{$footer} &nbsp;&#183;&nbsp; <strong style="color:#294251">{$brand}</strong><br>
Liquid Art Developers &nbsp;&#183;&nbsp; LiquidStack
</td></tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr></table>
</body>
</html>
HTML;
    }

    private static function mark(string $escapedBrand): string
    {
        $logo = TransactionalEmailBrand::logo();
        if ($logo === null) {
            return $escapedBrand;
        }
        return '<img src="cid:' . self::PROJECT_LOGO_ID . '" alt="' . self::escape($logo['alt'])
            . '" width="' . $logo['width'] . '" height="' . $logo['height']
            . '" style="display:block;border:0;color:#ffffff;font:bold 18px/22px Arial,Helvetica,sans-serif">';
    }

    private static function row(#[SensitiveParameter] string $html, string $align): string
    {
        return '<tr><td class="lad-pad" align="' . $align . '" style="padding:18px 44px 0;'
            . 'font:16px/25px Arial,Helvetica,sans-serif;color:#334c5b;word-break:break-word;overflow-wrap:anywhere">'
            . $html . '</td></tr>';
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

        // Use the very same anchor inside the classic Outlook VML textbox.
        // Each MIME part must contain a credential-bearing URL exactly once.
        $href = self::escape($url);
        $text = self::escape($label);
        return <<<HTML
<tr><td class="lad-pad" align="center" valign="middle" style="padding:28px 44px 0;text-align:center;font-size:0;line-height:0">
<!--[if mso]><v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" arcsize="100%" fillcolor="#31dfc3" stroked="false" style="width:210pt;height:39pt;v-text-anchor:middle"><v:textbox inset="0,0,0,0"><center><![endif]-->
<a class="lad-action" href="{$href}" style="display:inline-block;width:100%;max-width:280px;background-color:#31dfc3;border-radius:26px;color:#082a2c;font-family:Arial,Helvetica,sans-serif;font-size:16px;font-weight:bold;line-height:52px;text-align:center;text-decoration:none;vertical-align:middle">{$text}</a>
<!--[if mso]></center></v:textbox></v:roundrect><![endif]-->
</td></tr>
HTML;
    }

    private static function escape(#[SensitiveParameter] string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
