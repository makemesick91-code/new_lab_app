<?php

declare(strict_types=1);

namespace App\Support\Queue\Diagnostics;

/**
 * R2-2 (68m4 §2.4.1, 68ma AC-R22-31/-33) — a minimal PostgreSQL lexer that
 * CLASSIFIES an SQL template and never rewrites it.
 *
 * It is a single linear pass over the bytes with no regular expression and no
 * backtracking, so its cost is bounded by the input bound below. Its only job is
 * to tell the SQL template prover where literals, comments and dollar tokens
 * are, and to leave the lexer in a known state when it finishes. Anything it
 * does not understand is a LEX_ERROR: the caller then keeps only the anchored
 * statement type and leaves the tables and the template out.
 *
 * Token types:
 *  - WORD          a bare word (keyword, function, type or unquoted identifier)
 *  - QIDENT        a double-quoted identifier ("" escape)
 *  - UQIDENT       a Unicode-escape quoted identifier U&"…" (never registry-valid)
 *  - STRING        any single-quoted literal: '…' (standard conforming, '' escape),
 *                  E'…' (backslash escapes), U&'…', B'…', X'…', N'…'
 *  - DOLLAR_STRING a dollar-quoted string $tag$…$tag$
 *  - DOLLAR_PARAM  a positional parameter $1
 *  - COMMENT       a line comment or a (nested) block comment
 *  - NUMBER        a numeric literal
 *  - PARAM         the ? placeholder
 *  - PUNCT         allowed punctuation
 */
final class PgSqlLexer
{
    public const MAX_BYTES = 8192;

    public const WORD = 'WORD';

    public const QIDENT = 'QIDENT';

    public const UQIDENT = 'UQIDENT';

    public const STRING = 'STRING';

    public const DOLLAR_STRING = 'DOLLAR_STRING';

    public const DOLLAR_PARAM = 'DOLLAR_PARAM';

    public const COMMENT = 'COMMENT';

    public const NUMBER = 'NUMBER';

    public const PARAM = 'PARAM';

    public const PUNCT = 'PUNCT';

    private const PUNCTUATION = '(),.;*=<>!+-/:[]|@&%^~';

    /**
     * @return array{ok: bool, tokens: list<array{type: string, text: string}>}
     */
    public function lex(string $sql): array
    {
        $length = strlen($sql);

        if ($length > self::MAX_BYTES) {
            return ['ok' => false, 'tokens' => []];
        }

        $tokens = [];
        $i = 0;

        while ($i < $length) {
            $c = $sql[$i];
            $ord = ord($c);

            // Whitespace.
            if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r" || $c === "\f") {
                $i++;

                continue;
            }

            // Line comment.
            if ($c === '-' && ($sql[$i + 1] ?? '') === '-') {
                $end = strpos($sql, "\n", $i);
                $end = $end === false ? $length : $end;
                $tokens[] = ['type' => self::COMMENT, 'text' => ''];
                $i = $end;

                continue;
            }

            // Block comment, nested per PostgreSQL.
            if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                $depth = 1;
                $i += 2;
                while ($i < $length && $depth > 0) {
                    if ($sql[$i] === '/' && ($sql[$i + 1] ?? '') === '*') {
                        $depth++;
                        $i += 2;
                    } elseif ($sql[$i] === '*' && ($sql[$i + 1] ?? '') === '/') {
                        $depth--;
                        $i += 2;
                    } else {
                        $i++;
                    }
                }
                if ($depth > 0) {
                    return ['ok' => false, 'tokens' => []];
                }
                $tokens[] = ['type' => self::COMMENT, 'text' => ''];

                continue;
            }

            // Prefixed literal forms: E'…', B'…', X'…', N'…', U&'…', U&"…".
            if (($c === 'E' || $c === 'e') && ($sql[$i + 1] ?? '') === "'") {
                $end = $this->scanQuoted($sql, $i + 2, "'", true);
                if ($end === null) {
                    return ['ok' => false, 'tokens' => []];
                }
                $tokens[] = ['type' => self::STRING, 'text' => ''];
                $i = $end;

                continue;
            }
            if (in_array($c, ['B', 'b', 'X', 'x', 'N', 'n'], true) && ($sql[$i + 1] ?? '') === "'") {
                $end = $this->scanQuoted($sql, $i + 2, "'", false);
                if ($end === null) {
                    return ['ok' => false, 'tokens' => []];
                }
                $tokens[] = ['type' => self::STRING, 'text' => ''];
                $i = $end;

                continue;
            }
            if (($c === 'U' || $c === 'u') && ($sql[$i + 1] ?? '') === '&' && in_array($sql[$i + 2] ?? '', ["'", '"'], true)) {
                $quote = $sql[$i + 2];
                $end = $this->scanQuoted($sql, $i + 3, $quote, false);
                if ($end === null) {
                    return ['ok' => false, 'tokens' => []];
                }
                $tokens[] = ['type' => $quote === "'" ? self::STRING : self::UQIDENT, 'text' => ''];
                $i = $end;

                continue;
            }

            // Bare word.
            if ($c === '_' || ($ord >= 65 && $ord <= 90) || ($ord >= 97 && $ord <= 122)) {
                $start = $i;
                $i++;
                while ($i < $length && $this->isWordContinuation($sql[$i])) {
                    $i++;
                }
                $tokens[] = ['type' => self::WORD, 'text' => substr($sql, $start, $i - $start)];

                continue;
            }

            // Single-quoted string (standard_conforming_strings = on: '' only).
            if ($c === "'") {
                $end = $this->scanQuoted($sql, $i + 1, "'", false);
                if ($end === null) {
                    return ['ok' => false, 'tokens' => []];
                }
                $tokens[] = ['type' => self::STRING, 'text' => ''];
                $i = $end;

                continue;
            }

            // Double-quoted identifier.
            if ($c === '"') {
                $end = $this->scanQuoted($sql, $i + 1, '"', false);
                if ($end === null) {
                    return ['ok' => false, 'tokens' => []];
                }
                $tokens[] = ['type' => self::QIDENT, 'text' => str_replace('""', '"', substr($sql, $i + 1, $end - $i - 2))];
                $i = $end;

                continue;
            }

            // Dollar parameter or dollar-quoted string.
            if ($c === '$') {
                $next = $sql[$i + 1] ?? '';
                if ($next !== '' && ctype_digit($next)) {
                    $i++;
                    while ($i < $length && ctype_digit($sql[$i])) {
                        $i++;
                    }
                    $tokens[] = ['type' => self::DOLLAR_PARAM, 'text' => ''];

                    continue;
                }
                $j = $i + 1;
                while ($j < $length && ($sql[$j] === '_' || ctype_alpha($sql[$j]))) {
                    $j++;
                }
                if (($sql[$j] ?? '') !== '$') {
                    return ['ok' => false, 'tokens' => []];
                }
                $tag = substr($sql, $i, $j - $i + 1);
                $close = strpos($sql, $tag, $j + 1);
                if ($close === false) {
                    return ['ok' => false, 'tokens' => []];
                }
                $tokens[] = ['type' => self::DOLLAR_STRING, 'text' => ''];
                $i = $close + strlen($tag);

                continue;
            }

            // Numeric literal.
            if (ctype_digit($c) || ($c === '.' && ctype_digit($sql[$i + 1] ?? ''))) {
                $start = $i;
                while ($i < $length && (ctype_digit($sql[$i]) || $sql[$i] === '.')) {
                    $i++;
                }
                if ($i < $length && ($sql[$i] === 'e' || $sql[$i] === 'E')) {
                    $k = $i + 1;
                    if (in_array($sql[$k] ?? '', ['+', '-'], true)) {
                        $k++;
                    }
                    if (ctype_digit($sql[$k] ?? '')) {
                        $i = $k;
                        while ($i < $length && ctype_digit($sql[$i])) {
                            $i++;
                        }
                    }
                }
                $tokens[] = ['type' => self::NUMBER, 'text' => substr($sql, $start, $i - $start)];

                continue;
            }

            if ($c === '?') {
                $tokens[] = ['type' => self::PARAM, 'text' => '?'];
                $i++;

                continue;
            }

            if (str_contains(self::PUNCTUATION, $c)) {
                $tokens[] = ['type' => self::PUNCT, 'text' => $c];
                $i++;

                continue;
            }

            // Backslash, backtick, #, {, }, non-ASCII or a control byte outside a
            // string: not something this lexer understands.
            return ['ok' => false, 'tokens' => []];
        }

        return ['ok' => true, 'tokens' => $tokens];
    }

    private function isWordContinuation(string $c): bool
    {
        $ord = ord($c);

        return $c === '_' || $c === '$'
            || ($ord >= 48 && $ord <= 57)
            || ($ord >= 65 && $ord <= 90)
            || ($ord >= 97 && $ord <= 122);
    }

    /**
     * Scans to the closing quote. A doubled quote is an escape; with
     * $backslashEscapes, a backslash escapes the next byte (E'…'). Returns the
     * offset just past the closing quote, or null when unterminated.
     */
    private function scanQuoted(string $sql, int $i, string $quote, bool $backslashEscapes): ?int
    {
        $length = strlen($sql);

        while ($i < $length) {
            $c = $sql[$i];
            if ($backslashEscapes && $c === '\\') {
                $i += 2;

                continue;
            }
            if ($c === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i += 2;

                    continue;
                }

                return $i + 1;
            }
            $i++;
        }

        return null;
    }
}
