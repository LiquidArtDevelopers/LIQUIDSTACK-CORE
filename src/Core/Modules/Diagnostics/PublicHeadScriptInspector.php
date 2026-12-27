<?php

declare(strict_types=1);

namespace App\Core\Modules\Diagnostics;

use PhpToken;
use Throwable;

/**
 * Inspect literal script tags without rendering a project template. PHP
 * expressions are projected in source order. No URL, code or nonce leaves
 * this inspector, including when a template cannot be parsed.
 */
final class PublicHeadScriptInspector
{
    public const HEAD = 'App/includes/_globalHead.php';

    // Non-printing placeholders cannot be forged by literal HTML input.
    private const VALUE = "\x01";
    private const OTHER = "\x02";
    private const EARLY = "\x03";
    private const ATTRIBUTE = ' nonce="' . self::VALUE . '" ';

    /**
     * A head without scripts is valid for Calendar. Blog additionally
     * requires its public shell to contain at least one runtime script.
     *
     * @return array{ready:bool, count:int, issues:list<array{code:string,line:int,type:string}>}
     */
    public function inspect(#[\SensitiveParameter] string $source): array
    {
        $invalid = ['ready' => false, 'count' => 0, 'issues' => []];
        if (strpbrk($source, self::VALUE . self::OTHER . self::EARLY) !== false) {
            return $invalid;
        }
        try {
            $tokens = PhpToken::tokenize($source, TOKEN_PARSE);
        } catch (Throwable) {
            return $invalid;
        }
        $projection = $this->project($tokens);
        if ($projection === null) return $invalid;
        $html = preg_replace_callback(
            '/<!--.*?-->/s',
            static fn(array $m): string => str_repeat("\n", substr_count($m[0], "\n")),
            $projection
        );
        if ($html === null) return $invalid;
        $count = preg_match_all(
            '/<script\b((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>/i',
            $html,
            $scripts,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        );
        if ($count === false) return $invalid;

        $line = 1;
        $previous = 0;
        $issues = [];
        foreach ($scripts as $script) {
            $offset = $script[0][1];
            $line += substr_count($html, "\n", $previous, $offset - $previous);
            $previous = $offset;
            $attributes = $script[1][0];
            $values = $this->attributes($attributes);
            if (str_contains($values['nonce'] ?? '', self::VALUE)) continue;
            $issues[] = [
                'code' => str_contains($attributes, self::EARLY)
                    ? 'public_head.nonce_before_assignment'
                    : 'public_head.script_nonce_missing',
                'line' => $line,
                'type' => isset($values['src']) ? 'external' : 'inline',
            ];
        }

        return ['ready' => $issues === [], 'count' => $count, 'issues' => $issues];
    }

    /** @param list<PhpToken> $tokens */
    private function project(array $tokens): ?string
    {
        $assignments = [];
        $lastAssignment = [];
        foreach ($tokens as $i => $token) {
            if ($token->id !== T_VARIABLE) continue;
            $next = $i + 1;
            while (isset($tokens[$next]) && $tokens[$next]->isIgnorable()) ++$next;
            if (($tokens[$next]->text ?? '') !== '=') continue;
            $assignments[$i] = $next + 1;
            $lastAssignment[$token->text] = $i;
            if (count($lastAssignment) > 256) return null;
        }

        $bindings = ['$cspNonce' => self::VALUE];
        $projection = '';
        foreach ($tokens as $i => $token) {
            if ($token->id === T_INLINE_HTML) {
                $projection .= $token->text;
                continue;
            }
            if (isset($assignments[$i])) {
                $bindings[$token->text] = $this->expression(
                    $tokens, $assignments[$i], $bindings, $lastAssignment, true
                );
            } elseif ($token->is([T_OPEN_TAG_WITH_ECHO, T_ECHO])) {
                $projection .= $this->expression(
                    $tokens, $i + 1, $bindings, $lastAssignment, false
                );
            }
            $projection .= str_repeat("\n", substr_count($token->text, "\n"));
        }

        return $projection;
    }

    /**
     * Follow helper assignments only after they have appeared. The template
     * may either print an attribute or escape the raw value inside one.
     *
     * @param list<PhpToken> $tokens
     * @param array<string,string> $bindings
     * @param array<string,int> $lastAssignment
     */
    private function expression(
        array $tokens,
        int $start,
        array $bindings,
        array $lastAssignment,
        bool $assignment
    ): string {
        $usesNonce = $attribute = $early = false;
        $depth = 0;
        for ($i = $start; isset($tokens[$i]); ++$i) {
            $token = $tokens[$i];
            if ($depth === 0 && $token->is([';', T_CLOSE_TAG])) break;
            if ($token->is(['(', '[', '{'])) ++$depth;
            if ($token->is([')', ']', '}'])) $depth = max(0, $depth - 1);
            if ($token->id === T_VARIABLE) {
                $value = $bindings[$token->text] ?? null;
                if ($value === self::ATTRIBUTE) return self::ATTRIBUTE;
                $usesNonce = $usesNonce || $value === self::VALUE;
                $early = $early || $value === self::EARLY
                    || ($value === null && ($lastAssignment[$token->text] ?? -1) > $i);
            }
            if ($assignment && $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])
                && preg_match('/(?<![a-z0-9_:.-])nonce\s*=/i', $token->text) === 1) {
                $attribute = true;
            }
        }
        if ($usesNonce) return $attribute ? self::ATTRIBUTE : self::VALUE;
        return $early ? self::EARLY : self::OTHER;
    }

    /** Consume quoted values whole, so data-nonce and text inside other attributes never count. */
    private function attributes(string $text): array
    {
        $values = [];
        preg_match_all(
            '~\s+([a-zA-Z_:][a-zA-Z0-9_:.-]*)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?~',
            $text,
            $matches,
            PREG_SET_ORDER
        );
        foreach ($matches as $match) {
            $values[strtolower($match[1])] ??= $match[2] ?? '';
        }
        return $values;
    }
}
