<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * The one definition of email placeholder syntax: EmailService resolves with these patterns, the admin
 * template editor validates with them (passed to JS by forScript()), and the admin reference checks and
 * code renames find tokens with tokens(). Syntax: tech_docs/EMAIL_SYSTEM.md.
 */
final class Placeholders
{
    /** Any [[…]] token; 1 = content */
    public const ANY = '/\[\[([^\]]+?)\]\]/';

    /** A field or system placeholder ([[code]], [[form:code]], [[editURL]]); 1 = key (trimmed by readers) */
    public const SIMPLE = '/\[\[([^#\/][^\]]*?)\]\]/';

    /** [[#each:form]] … [[/each]]; 1 = form code, 2 = inner template */
    public const EACH = '/\[\[#each:(.+?)\]\](.*?)\[\[\/each\]\]/s';

    /** [[#table:form]], [[#list:form]], [[#linkedFormURL:form]]; 1 = form code */
    public const TABLE = '/\[\[#table:(.+?)\]\]/';
    public const LIST = '/\[\[#list:(.+?)\]\]/';
    public const LINKED_URL = '/\[\[#linkedFormURL:(.+?)\]\]/';

    /** [[#changes]]: what an edit changed (N34); a block, but names no form (tokens() reports it as 'other') */
    public const CHANGES = '/\[\[\s*#changes\s*\]\]/';

    /** Block kinds that name a form code */
    public const BLOCK_KINDS = ['each', 'table', 'list', 'linkedFormURL'];

    /**
     * Every token of $text in order:
     *   ['kind' => 'simple', 'key' => trimmed key, 'each' => code of the enclosing #each block or null]
     *   ['kind' => 'block',  'block' => each|table|list|linkedFormURL, 'code' => trimmed form code]
     *   ['kind' => 'close'] for [[/each]], ['kind' => 'other'] for anything else starting with #
     * plus 'offset' and 'length' of the whole token and 'content' (the raw text between the brackets).
     */
    public static function tokens(string $text): array
    {
        // Inner ranges of #each blocks, to tell which simple tokens are inside one
        $eachRanges = [];
        if (preg_match_all(self::EACH, $text, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($blocks as $b) {
                $eachRanges[] = [$b[2][1], $b[2][1] + strlen($b[2][0]), trim($b[1][0])];
            }
        }

        $tokens = [];
        preg_match_all(self::ANY, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $m) {
            $content = $m[1][0];
            $token = ['offset' => $m[0][1], 'length' => strlen($m[0][0]), 'content' => $content];
            if ($content[0] === '/') {
                $token['kind'] = 'close';
            } elseif ($content[0] === '#') {
                if (preg_match('/^#(' . implode('|', self::BLOCK_KINDS) . '):(.+)$/s', $content, $bm)) {
                    $token += ['kind' => 'block', 'block' => $bm[1], 'code' => trim($bm[2])];
                } else {
                    $token['kind'] = 'other';
                }
            } else {
                $each = null;
                foreach ($eachRanges as [$from, $to, $code]) {
                    if ($token['offset'] >= $from && $token['offset'] < $to) {
                        $each = $code;
                    }
                }
                $token += ['kind' => 'simple', 'key' => trim($content), 'each' => $each];
            }
            $tokens[] = $token;
        }

        return $tokens;
    }

    /**
     * Rewrite tokens of $text. $map(array $token) returns the new key (simple) or form code (block), or
     * null to leave the token alone. Whitespace inside the brackets is kept; text outside tokens is never
     * touched. Returns [new text, [[old token, new token], …]].
     */
    public static function rewrite(string $text, callable $map): array
    {
        $changes = [];
        $out = '';
        $pos = 0;
        foreach (self::tokens($text) as $token) {
            if (!in_array($token['kind'], ['simple', 'block'], true)) {
                continue;
            }
            $new = $map($token);
            $old = $token['kind'] === 'simple' ? $token['key'] : $token['code'];
            if ($new === null || $new === $old) {
                continue;
            }
            $content = $token['content'];
            // Keep the whitespace around the replaced part
            if ($token['kind'] === 'simple') {
                $replaced = preg_replace('/^(\s*).*?(\s*)$/s', '${1}' . addcslashes($new, '\\$') . '${2}', $content);
            } else {
                $replaced = preg_replace('/^(#' . $token['block'] . ':\s*).*?(\s*)$/s', '${1}' . addcslashes($new, '\\$') . '${2}', $content);
            }
            $out .= substr($text, $pos, $token['offset'] - $pos) . '[[' . $replaced . ']]';
            $pos = $token['offset'] + $token['length'];
            $changes[] = ['[[' . $content . ']]', '[[' . $replaced . ']]'];
        }

        return [$out . substr($text, $pos), $changes];
    }

    /** The patterns as JS RegExp sources and flags: ['any' => ['source' => …, 'flags' => …], …]. */
    public static function forScript(): array
    {
        $js = function (string $pattern): array {
            $end = strrpos($pattern, '/');
            return ['source' => substr($pattern, 1, $end - 1), 'flags' => substr($pattern, $end + 1)];
        };

        return ['any' => $js(self::ANY), 'simple' => $js(self::SIMPLE), 'each' => $js(self::EACH)];
    }
}
