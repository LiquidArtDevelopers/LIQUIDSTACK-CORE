<?php

declare(strict_types=1);

namespace App\Core\Communications;

use DOMDocument;
use DOMElement;
use DOMNode;
use DomainException;
use SensitiveParameter;

/**
 * Contrato común del editor, la revisión y el worker. Se reconstruye el HTML
 * desde texto y atributos permitidos. El borrador no incluye rutas ni bytes.
 */
final class MailRichText
{
    private const BLOCKS = [
        'p'=>'margin:0 0 14px', 'div'=>'', 'h2'=>'margin:16px 0 10px;font-size:23px;line-height:30px',
        'h3'=>'margin:12px 0 8px;font-size:19px;line-height:26px',
        'ol'=>'margin:0 0 14px;padding-left:28px', 'ul'=>'margin:0 0 14px;padding-left:28px',
        'li'=>'margin:0 0 4px', 'blockquote'=>'margin:12px 0;padding:12px 16px;background-color:#eef6f4;border-radius:8px',
    ];
    private const IGNORE = [
        'script','style','iframe','object','embed','template','svg','math','noscript',
        'link','base','head','title','meta','audio','video','form','input','button','textarea','select',
    ];
    private int $nodes = 0;
    private int $previewBytes = 0;
    private array $images = [];

    private function __construct(
        private readonly array $files,
        private readonly bool $email,
        private readonly bool $signature = false
    ) {}

    /** @return array{html:string,text:string,images:list<string>} */
    public static function clean(#[SensitiveParameter] string $html, #[SensitiveParameter] array $files): array
    {
        return (new self($files, false))->parse($html);
    }

    /** El transporte revalida el contenido de la cola antes de producir HTML con estilos. */
    public static function forMail(
        #[SensitiveParameter] string $html, #[SensitiveParameter] array $files, bool $signature = false
    ): array
    {
        return (new self($files, true, $signature))->parse($html);
    }

    private function parse(#[SensitiveParameter] string $source): array
    {
        if (strlen($source) > 200000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{7F}-\x{9F}]/u', $source) !== 0) {
            throw new DomainException('Revisa la longitud y el formato del mensaje.');
        }
        $dom = new DOMDocument('1.0', 'UTF-8');
        $parsed = $dom->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>'
            . $source . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $root = $dom->getElementsByTagName('body')->item(0);
        if (!$parsed || !$root) throw new DomainException('No se pudo interpretar el formato del mensaje.');

        [$html, $text] = $this->children($root, 0);
        $text = trim(preg_replace(['/[\h]+/u','/ *\n */','/\n{3,}/'], [' ', "\n", "\n\n"], $text));
        if (mb_strlen($text, 'UTF-8') > 15000 || (!$this->email && strlen($html) > 200000)) {
            throw new DomainException('El mensaje admite hasta 15.000 caracteres. Revisa también el formato.');
        }
        return ['html'=>$html, 'text'=>$text, 'images'=>array_keys($this->images)];
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function href(DOMElement $node): string
    {
        $url = $node->getAttribute('href');
        if (strlen($url) > 2048 || preg_match('/[\p{C}\\\\]/u', $url)) return '';
        $url = trim($url);
        if (preg_match('/\Amailto:([a-z0-9._+-]+@[a-z0-9.-]+)\z/i', $url, $parts)) {
            return filter_var($parts[1], FILTER_VALIDATE_EMAIL) ? 'mailto:'.$parts[1] : '';
        }
        if (preg_match('/\Atel:(\+?[0-9 ().-]+)\z/i', $url, $parts)) {
            $number = preg_replace('/[ ().-]/', '', $parts[1]);
            return preg_match('/\A\+?[0-9]{3,15}\z/', $number) ? 'tel:'.$number : '';
        }
        if (!preg_match('~\Ahttps?://~i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) return '';
        $parts = parse_url($url);
        return isset($parts['host']) && !isset($parts['user']) && !isset($parts['pass']) ? $url : '';
    }

    private function blockAttributes(DOMElement $node, string $tag): string
    {
        $align = strtolower(trim($node->getAttribute('align')));
        if (preg_match('/(?:^|;)\s*text-align\s*:\s*(left|center|right)\s*(?:;|$)/i', $node->getAttribute('style'), $m)) {
            $align = strtolower($m[1]);
        }
        $valid = in_array($align, ['left','center','right'], true);
        $attrs = $valid ? ' align="'.$align.'"' : '';
        $style = self::BLOCKS[$tag] . ($valid ? ';text-align:'.$align : '');
        return $this->email && $style !== '' ? $attrs.' style="'.ltrim($style, ';').'"' : $attrs;
    }

    private function image(DOMElement $node): array
    {
        $id = $node->getAttribute('data-id');
        if ($id === '') return ['', ''];
        $file = $this->files[$id] ?? null;
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id) || ($file['kind'] ?? '') !== 'image'
            || !in_array($file['mime'] ?? '', ['image/png','image/jpeg'], true)) {
            throw new DomainException('Una imagen ya no está disponible. Quítala o vuelve a insertarla.');
        }
        // El CID se adjunta una vez, pero la vista previa incluye los bytes en cada aparición.
        $this->previewBytes += (int)($file['size'] ?? 0);
        if ($this->previewBytes > 16 * 1024 * 1024) {
            throw new DomainException('Las imágenes del mensaje superan 16 MiB contando las repeticiones. Reduce su tamaño o quita alguna.');
        }
        if (!isset($this->images[$id])) {
            // Los metadatos de un borrador pueden llegar sin los bytes del archivo.
            $natural = (int)($file['width'] ?? 464);
            if (isset($file['data'])) {
                $bytes = base64_decode($file['data'], true);
                $dimensions = $bytes === false ? false : @getimagesizefromstring($bytes);
                if (!$dimensions) throw new DomainException('No se pudo leer una imagen del comunicado.');
                $natural = min($natural, $dimensions[0]);
            }
            $this->images[$id] = max(1, min(464, $natural));
        }
        $alt = trim(mb_substr($node->getAttribute('alt'), 0, 250, 'UTF-8'));
        $align = strtolower(trim($node->getAttribute('data-align')));
        $width = $this->images[$id];
        $requested = $node->getAttribute('data-width');
        $attrs = 'data-id="'.$id.'"';
        if (in_array($align, ['left','center','right'], true)) $attrs .= ' data-align="'.$align.'"';
        else $align = $this->signature ? 'left' : 'center';
        if ($width >= 32 && preg_match('/\A[0-9]{1,6}\z/', $requested)) {
            $width = min($width, max(32, (int)$requested));
            $attrs .= ' data-width="'.$width.'"';
        }
        $escaped = self::escape($alt);
        if ($this->email) {
            $markup = '<span style="display:block;text-align:'.$align.';margin:12px 0">'
                .'<img src="cid:'.$id.'@inline" width="'.$width.'" alt="'.$escaped.'" '
                .'style="border:0;width:'.$width.'px;max-width:100%;height:auto;vertical-align:middle"></span>';
        } else {
            $markup = '<img '.$attrs.' alt="'.$escaped.'">';
        }
        return [$markup, $alt !== '' ? ' ['.$alt.'] ' : ''];
    }

    /** @return array{string,string} */
    private function children(DOMNode $parent, int $depth): array
    {
        if ($depth > 32) throw new DomainException('Reduce los niveles de formato del mensaje.');
        $html = $text = '';
        $number = 0;
        foreach ($parent->childNodes as $node) {
            if (++$this->nodes > 2048) throw new DomainException('Simplifica el formato del mensaje.');
            if ($node->nodeType === XML_TEXT_NODE) {
                $part = preg_replace('/[ \t\r\n]+/', ' ', $node->nodeValue);
                $html .= self::escape($part);
                $text .= $part;
                continue;
            }
            if (!$node instanceof DOMElement) continue;
            $tag = match (strtolower($node->tagName)) {
                'b'=>'strong', 'i'=>'em', default=>strtolower($node->tagName),
            };
            if (in_array($tag, self::IGNORE, true)) continue;
            if ($tag === 'br') {
                $html .= '<br>';
                $text .= "\n";
                continue;
            }
            if ($tag === 'img') {
                [$markup, $label] = $this->image($node);
                $html .= $markup;
                $text .= $label;
                continue;
            }
            [$inner, $plain] = $this->children($node, $depth + 1);
            if (isset(self::BLOCKS[$tag])) {
                $html .= '<'.$tag.$this->blockAttributes($node, $tag).'>'.$inner.'</'.$tag.'>';
                if ($tag === 'li') $plain = ($parent->nodeName === 'ol' ? ++$number.'. ' : '• ') . ltrim($plain);
                $text .= ($text !== '' && !str_ends_with($text, "\n") ? "\n" : '') . $plain
                    . (in_array($tag, ['li','div'], true) ? "\n" : "\n\n");
            } elseif (in_array($tag, ['strong','em','u'], true)) {
                $html .= '<'.$tag.'>'.$inner.'</'.$tag.'>';
                $text .= $plain;
            } elseif ($tag === 'a' && ($href = self::href($node)) !== '') {
                $attributes = $this->email
                    ? ' target="_blank" rel="noopener noreferrer" style="color:#293991;text-decoration:underline;word-break:break-word"'
                    : '';
                $html .= '<a href="'.self::escape($href).'"'.$attributes.'>'.$inner.'</a>';
                $destination = preg_replace('/\A(?:tel|mailto):/', '', $href);
                $label = str_starts_with($href, 'tel:') ? preg_replace('/[ ().-]/', '', $plain) : trim($plain);
                $text .= $plain . ($label === $destination ? '' : ' ('.$destination.')');
            } else {
                $html .= $inner;
                $text .= $plain;
            }
        }
        return [$html, $text];
    }
}
