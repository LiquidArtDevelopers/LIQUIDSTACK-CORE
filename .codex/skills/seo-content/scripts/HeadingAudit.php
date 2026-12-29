<?php
declare(strict_types=1);

namespace LiquidStack\SeoContent;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;
use RuntimeException;

/** Compara el HTML inicial con el mapa editorial. Los enlaces identifican el tema aunque cambie el texto. */
final class HeadingAudit
{
    private const HEADINGS = 'self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6';

    /**
     * @param array<string,array{lang:string,h1?:string,h2?:list<string>,links?:array<string,int>,within?:array<string,string>}> $pages
     * @param callable(string): string $read HTML de una ruta del mapa
     * @return list<string>
     */
    public static function check(array $pages, callable $read, string $origin = ''): array
    {
        if (!$pages) {
            throw new InvalidArgumentException('El mapa de encabezados está vacío.');
        }
        foreach ($pages as $path => $page) {
            if (!is_string($path) || !preg_match('~^/(?!/)[^\x00-\x20\x7f?#\\\\]*(?:\?page=[1-9][0-9]*)?$~D', $path)
                || !is_array($page) || !is_string($page['lang'] ?? null) || trim($page['lang']) === ''
                || (array_key_exists('h1', $page) && (!is_string($page['h1']) || trim($page['h1']) === ''))
                || (array_key_exists('h2', $page) && (!is_array($page['h2']) || !array_is_list($page['h2'])))
                || (array_key_exists('links', $page) && !is_array($page['links']))
                || (array_key_exists('within', $page) && !is_array($page['within']))) {
                throw new InvalidArgumentException("Revisa la ruta, idioma y expectativas de $path.");
            }
            foreach ($page['h2'] ?? [] as $title) {
                if (!is_string($title) || trim($title) === '') {
                    throw new InvalidArgumentException("H2 esperado inválido en $path.");
                }
            }
            foreach ($page['links'] ?? [] as $target => $level) {
                if ($target === $path || ($pages[$target]['lang'] ?? null) !== $page['lang']
                    || !is_int($level) || $level < 2 || $level > 6) {
                    throw new InvalidArgumentException("Destino, idioma o nivel inválido en $path → $target.");
                }
            }
            foreach ($page['within'] ?? [] as $target => $section) {
                if (($page['links'][$target] ?? null) !== 3 || !is_string($section)
                    || (!preg_match('~^#[^\s#]+$~D', $section) && ($page['links'][$section] ?? null) !== 2)) {
                    throw new InvalidArgumentException("La sección de $target en $path debe ser un ID o el destino de un H2.");
                }
            }
        }

        $errors = [];
        foreach ($pages as $path => $page) {
            try {
                $html = $read($path);
                if (trim($html) === '') {
                    throw new RuntimeException('Respuesta HTML vacía.');
                }
                $issues = self::inspect($html, $page, rtrim($origin, '/'));
            } catch (RuntimeException $exception) {
                $issues = [$exception->getMessage()];
            }
            foreach ($issues as $issue) {
                $errors[] = $path . ' · ' . $issue;
            }
        }
        return $errors;
    }

    private static function text(DOMElement|string $value): string
    {
        // Un espacio estrecho insécable puede preceder a la puntuación francesa.
        return trim(preg_replace('/\s+/u', ' ', $value instanceof DOMElement ? $value->textContent : $value));
    }

    private static function inspect(string $html, array $page, string $origin): array
    {
        $doc = new DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new RuntimeException('HTML ilegible.');
        }
        $xp = new DOMXPath($doc);
        foreach ($xp->query('//template | //script | //style | //noscript') as $node) {
            $node->parentNode->removeChild($node);
        }
        $h1Count = $xp->query('//h1')->length;
        // La navegación, los diálogos y el contenido oculto no aportan títulos editoriales.
        foreach ($xp->query('//nav | //footer | //dialog | //*[@role="dialog" or @role="navigation"'
            . ' or @hidden or @aria-hidden="true"]') as $node) {
            $node->parentNode?->removeChild($node);
        }
        $errors = [];
        if ($doc->documentElement?->getAttribute('lang') !== $page['lang']) {
            $errors[] = 'El idioma del HTML no corresponde al del mapa.';
        }
        if ($xp->query('//main')->length !== 1) {
            return [...$errors, 'Se espera un único main.'];
        }
        $h1 = $xp->query('//h1');
        $headings = $xp->query('//*[' . self::HEADINGS . ']');
        if ($h1Count !== 1 || $h1->length !== 1 || $headings->item(0)->tagName !== 'h1'
            || !$xp->evaluate('boolean(//header[following::main]//h1)')) {
            $errors[] = 'El primer encabezado debe ser el único H1 en un header anterior al main.';
        } elseif (isset($page['h1']) && self::text($h1->item(0)) !== self::text($page['h1'])) {
            $errors[] = 'H1 distinto del previsto para esta URL.';
        }

        $last = 1;
        $links = [];
        $parents = [];
        $sections = [];
        foreach ($headings as $heading) {
            $tag = $heading->tagName;
            if (self::text($heading) === '') {
                $errors[] = "Encabezado $tag vacío u oculto.";
                continue;
            }
            if (!$xp->evaluate('boolean(ancestor::main)', $heading)) {
                continue;
            }
            $level = (int) $tag[1];
            if ($level > $last + 1) {
                $errors[] = "Salto de H$last a H$level en «" . self::text($heading) . '».';
            }
            $last = $level;
            $section = $xp->query('ancestor::section[1]', $heading)->item(0);
            $key = $section?->getNodePath();
            if ($section && $section->hasAttribute('id')) {
                $sections[$key]['#' . $section->getAttribute('id')] = true;
            }
            foreach ($xp->query('ancestor::a[@href] | .//a[@href]', $heading) as $anchor) {
                if (self::text($anchor) === '') {
                    continue;
                }
                $url = trim($anchor->getAttribute('href'));
                $target = $origin !== '' && str_starts_with($url, $origin . '/') ? substr($url, strlen($origin)) : $url;
                // La presentación de una ficha debe titular su sección o su artículo.
                if ($level === 2 || $level === 3) {
                    $unit = $level === 2 ? $section : $xp->query('ancestor::article[1]', $heading)->item(0);
                    $first = $unit ? $xp->query('.//*[' . self::HEADINGS . ']', $unit)->item(0) : null;
                    if (!$section || !$first?->isSameNode($heading)) {
                        if (($page['links'][$target] ?? null) === $level) {
                            $errors[] = "El H$level de $target no abre su unidad editorial.";
                        }
                        continue;
                    }
                    if ($level === 2) {
                        $sections[$key][$target] = true;
                    } else {
                        $parents[$target][] = $key;
                    }
                }
                $links[$target][] = $level;
            }
        }
        $titles = [];
        foreach ($xp->query('//main//section | //main//article') as $unit) {
            $first = $xp->query('.//*[' . self::HEADINGS . ']', $unit)->item(0);
            $owner = $first ? $xp->query('ancestor::*[self::section or self::article][1]', $first)->item(0) : null;
            $section = $unit->tagName === 'section';
            $expected = $section ? 'h2' : 'h3';
            if ($section && $first?->tagName === 'h2') {
                $titles[] = self::text($first);
            }
            // Un artículo único puede expresar el concepto entero de la sección.
            $parent = $xp->query('ancestor::section[1]', $unit)->item(0);
            $container = $section ? $unit : $parent;
            if ($container && $first && $first->tagName === 'h2' && $owner?->tagName === 'article'
                && $xp->query('.//article', $container)->length === 1
                && $first->isSameNode($xp->query('.//*[' . self::HEADINGS . ']', $container)->item(0))) {
                continue;
            }
            if (!$owner || !$owner->isSameNode($unit) || $first->tagName !== $expected || (!$section && !$parent)) {
                $errors[] = $unit->getNodePath() . " debe abrir con $expected en su contexto editorial.";
            }
        }
        foreach ($page['h2'] ?? [] as $title) {
            if (!in_array(self::text($title), $titles, true)) {
                $errors[] = "Falta la sección con H2 «{$title}».";
            }
        }
        foreach ($page['links'] ?? [] as $target => $level) {
            $found = $links[$target] ?? [];
            if (!in_array($level, $found, true)) {
                $actual = $found ? 'H' . implode(', H', $found) : 'ningún encabezado enlazado';
                $errors[] = "Se esperaba H$level con enlace a $target. Encontrado $actual.";
                continue;
            }
            $expected = $page['within'][$target] ?? null;
            if ($expected !== null) {
                foreach ($parents[$target] as $key) {
                    if (!isset($sections[$key][$expected])) {
                        $errors[] = "El H3 de $target debe pertenecer a la sección $expected.";
                    }
                }
            }
        }
        return $errors;
    }
}
