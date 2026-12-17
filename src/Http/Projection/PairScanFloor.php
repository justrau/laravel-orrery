<?php

namespace Justrau\Orrery\Http\Projection;

use Closure;
use Generator;
use RuntimeException;

/**
 * The pair scan and the encoded pair pattern of 0.5.6 (0401832), kept as
 * the floor of Redactor::text(): it hides the union of what 0.5.6's steps
 * and this release's steps hide (Redactor::hiddenBytes()), so no text is
 * ever hidden less than in 0.5.6, also where 0.5.6 hid more than it
 * needed. The code is a copy of 0.5.6's Redactor::pairRanges() and
 * the methods it calls, with three changes only: ranges() is public and
 * takes the key rules as a closure, REDACTED is Redactor's, and the print_r
 * block pattern turns off PCRE's start optimizations (it matches the same
 * text, in linear time). Change it only to keep that floor.
 */
final class PairScanFloor
{
    /** 0.5.6's pattern of a pair inside a percent-encoded value (Redactor::encodedSpans()). */
    public const ENCODED_PAIR = '/(?:(?<![A-Za-z0-9_.\-%])|(?<=%3[Ff]|%26))([A-Za-z_][A-Za-z0-9_.\-]{0,127})%3[Dd]((?:[^\s&,;"\'<>)}\]%]++|%(?!26))*+)/';

    /**
     * A key: after a non-key character or a JSON-escaped line break (`\n`,
     * `\r`, `\t`), an optional (escaped) quote or `[`, up to two dashes
     * (`--key`), the key (URL-encoded allowed), and the quote or `]`.
     */
    private const PAIR_KEY = '(?:(?<![A-Za-z0-9_.\-%\\\\])|(?<=\\\\[nrt]))(\\\\*["\']|\[)?-{0,2}([A-Za-z_%][A-Za-z0-9_.\-%]{0,127})(\\\\*["\']|\])?';

    /** A key and its separator on the same line: `=>`, `=` or `:`. */
    private const PAIR = '/'.self::PAIR_KEY.'[ \t]*(=>|[=:])[ \t]*/';

    /** Whitespace with line breaks, real or escaped (`\n`, `\r` and `\t` as a letter after backslashes). Possessive, so linear. */
    private const GAP = '(?:[ \t\r\n]++|\\\\++[nrt])*+';

    /**
     * PAIR, where a line break (GAP) may also stand between a closing quote
     * and `=>` or `:`, but only when a quote, a bracket or a number follows
     * the separator: a quoted word at the end of a line never joins a next
     * line of plain text (`: see the log`, `=====`).
     */
    private const JOINED_PAIR = '/'.self::PAIR_KEY.'(?|[ \t]*+(=>|[=:])|(?<=["\'])'.self::GAP.'(=>|:)(?='.self::GAP.'(?:\\\\*+["\']|[\[{0-9-])))[ \t]*+/';

    /** A line break after a closing quote, or after a closing quote and a separator: without one, no pair is joined over a line. */
    private const JOINED = '/["\'][ \t]*+(?:(?:=>|[=:])[ \t]*+)?(?:[\r\n]|\\\\++[nrt])/';

    /**
     * The start of a print_r block at the offset: `Array`, `<Class> Object`
     * or `<Enum> Enum` (`Enum:string`), trailing spaces, a line break, the
     * indentation of the `(` line (group 1), and `(`.
     */
    private const PRINT_R_BLOCK = '/(*NO_START_OPT)\G[ \t]*+(?:Array|[A-Za-z_\\\\][A-Za-z0-9_\\\\]*+ (?:Object|Enum(?::[a-z]++)?))[ \t]*+\r?\n([ \t]*+)\(/';

    /** The rest of a YAML key's line that opens a block scalar: `|` or `>`, an indicator, and an optional comment. */
    private const YAML_BLOCK = '/\A[|>][0-9+-]{0,2}[ \t]*(?:#.*)?\z/';

    /** An unquoted value that is one of these authorization schemes also covers the next token. */
    private const SCHEMES = ['basic', 'bearer', 'digest', 'token', 'negotiate', 'ntlm'];

    /** The characters that end an unquoted value after `=` or after a quoted key. */
    private const VALUE_END = " \t\r\n&,;\"'<>)}]";

    /** The characters of VALUE_END that do not end a value at its first byte (valueRange()). */
    private const LEADING_END = '&,;<>)}]';

    /**
     * The ranges (start, end) to redact of one scan, in order. It reads one
     * match at a time from an offset, so it keeps no list of matches.
     *
     * - $joined false: each pair on its line (PAIR). The next match starts
     *   after the range.
     * - $joined true: each pair, also over line breaks (JOINED_PAIR). It
     *   never skips ahead: the next match starts after the separator, so a
     *   value that is itself a key counts as both, and its own value is
     *   redacted too. A value that starts inside an earlier one is not read,
     *   so the ranges do not overlap: linear. When it ends later than the
     *   earlier one, its end shows, as it does without this scan. Right at
     *   the end of an earlier one, only a quote after an unquoted value is
     *   read as the start of a value (`api_key:"x"` as a value). It can also
     *   close a string around both (`"password=token="`): then the rest of
     *   the text is hidden, never less.
     *
     * An escaped line break after a quoted key is text for the first scan,
     * so it would redact it as a word; that scan then leaves the break out.
     *
     * @return Generator<int, array{int, int}>
     */
    public function ranges(string $text, bool $joined): Generator
    {
        $length = strlen($text);
        $offset = 0;
        $covered = 0;
        $inQuotes = false;

        if ($joined && self::matches(self::JOINED, $text, $match, 0) === 0) {
            return;
        }

        while ($offset < $length) {
            if (self::matches($joined ? self::JOINED_PAIR : self::PAIR, $text, $match, $offset) === 0) {
                return;
            }

            $start = $match[0][1];
            $end = $start + strlen($match[0][0]);
            $offset = max($end, $start + 1);

            if (! ($this->keyMatches)($match[2][0])) {
                continue;
            }

            $opening = $match[1][1] >= 0 ? $match[1][0] : '';
            $form = $opening === '[' ? 'bracket' : ($opening === '' ? 'plain' : 'quoted');
            $separator = $match[4][0];
            $next = $end;

            if ($form !== 'bracket' && in_array(substr($match[3][0], -1), ['"', "'"], true)) {
                self::matches('/'.self::GAP.'/A', $text, $gap, $end);
                $next += strlen($gap[0][0]);
            }

            if ($joined) {
                // At the end of a hidden word only a quote starts a value; at the end of a hidden string it closes that string.
                $read = $next > $covered || ($next === $covered && ! $inQuotes && in_array($text[$next] ?? '', ['"', "'"], true));
                [$from, $to] = $read ? self::valueRange($text, $next, $length, $separator, $form) : [0, 0];

                if ($to > $from) {
                    $covered = $to;
                    $inQuotes = $from > $next;

                    yield [$from, $to];
                }

                // Never skip ahead: the value can itself be a key, and its own value stands after it.
                continue;
            }

            [$from, $to] = self::valueRange($text, $end, $length, $separator, $form);

            if ($to <= $from) {
                continue;
            }

            $offset = max($offset, $to);

            if ($next > $end && $from === $end) {
                // Only the escaped break, and the backslashes before a quote after it, are left out: the second scan
                // redacts the value behind them.
                $from = $next;

                if ($to <= $from + strspn($text, '\\', $from)) {
                    continue;
                }
            }

            yield [$from, $to];
        }
    }

    /**
     * preg_match() with offsets, from an offset; an error throws.
     *
     * @param  array<array-key, array{string, int}>|null  $match
     *
     * @param-out array<array-key, array{string, int}>  $match
     */
    private static function matches(string $pattern, string $text, ?array &$match, int $offset): int
    {
        $found = preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset);

        if ($found === false) {
            throw new RuntimeException('The pair pattern failed.');
        }

        return $found;
    }

    /**
     * @param  'plain'|'quoted'|'bracket'  $form  how the key was written
     * @return array{0: int, 1: int}
     */
    private static function valueRange(string $text, int $at, int $length, string $separator, string $form): array
    {
        $run = strspn($text, '\\', $at);
        $quote = $text[$at + $run] ?? '';

        if ($quote === '"' || $quote === "'") {
            $open = $at + $run + 1;
            $search = $open;

            while (($position = strpos($text, $quote, $search)) !== false) {
                $backslashes = 0;

                while ($position - $backslashes - 1 >= $open && $text[$position - $backslashes - 1] === '\\') {
                    $backslashes++;
                }

                if ($backslashes === $run) {
                    return [$open, $position - $run];
                }

                $search = $position + 1;
            }

            return [$open, $length];
        }

        // print_r's values are not quoted, so its block ends at its own `)` line, never at a `)` inside a value.
        $block = self::printRBlockEnd($text, $at, $length);

        if ($block !== null) {
            return [$at, $block];
        }

        // A header line (`key: value`) and print_r's `[key] => value` run to the end of the line.
        $lineScoped = ($separator === ':' && $form === 'plain') || ($separator === '=>' && $form === 'bracket');

        if ($run === 0 && ($quote === '[' || $quote === '{')) {
            $end = self::bracketEnd($text, $at, $length);

            // A line-scoped value also covers the rest of the line where its bracket closes.
            return [$at, $lineScoped ? $end + strcspn($text, "\r\n", $end) : $end];
        }

        if ($lineScoped) {
            return self::lineValue($text, $at, $length, $form === 'bracket');
        }

        // var_export's `'key' => array (…)`, `(object) array(…)` and `\Class::__set_state(…)`, also on the
        // next line after `=>`; and any other value that is not line-scoped and starts so, to its matching `)`.
        $space = strspn($text, " \t\r\n", $at);
        $exported = preg_match(
            '/\A(?:\(object\)\s{0,8}array\s{0,8}(\()|\\\\?[A-Za-z_][A-Za-z0-9_\\\\]{0,255}::__set_state(\()|array\s{0,8}(\())/i',
            substr($text, $at + $space, 300),
            $array,
            PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );

        if ($exported === 1) {
            // The one group that matched holds the `(`; the others are at -1.
            $open = max($array[1][1], $array[2][1], $array[3][1]);

            return [$at + $space, self::bracketEnd($text, $at + $space + $open, $length)];
        }

        $to = $at + strcspn($text, self::VALUE_END, $at);

        if ($to === $at && strspn($text, self::LEADING_END, $at) > 0) {
            // A value that starts with a character that would end it (`password=&k3y`) runs to the
            // next space or quote: a key that names a secret loses more text rather than keep its value.
            $to = $at + strcspn($text, " \t\r\n\"'", $at);
        }

        if (in_array(strtolower(substr($text, $at, $to - $at)), self::SCHEMES, true)) {
            $next = $to + strspn($text, " \t", $to);
            // A token that the bearer pattern already redacted ends with its `]`.
            $tokenEnd = substr($text, $next, strlen(Redactor::REDACTED)) === Redactor::REDACTED
                ? $next + strlen(Redactor::REDACTED)
                : $next + strcspn($text, self::VALUE_END, $next);

            if ($tokenEnd > $next) {
                $to = $tokenEnd;
            }
        }

        return [$at, $to];
    }

    /**
     * A line-scoped value (`key: value`, print_r's `[key] => value`): to the
     * end of its line. When the rest of the line is empty or only print_r's
     * `Array`, and the next non-blank text is `array (`, `(`, `[` or `{`,
     * the value starts there (print_r's nested array, var_export on the
     * next line) and runs through its matching closer (bracketEnd()) to the
     * end of that line. After print_r's `[key] =>`, a `[` on the next line
     * is a sibling key (`[next] => 1`), never a value: print_r opens a
     * nested value with `(`. A `Array` on the key's line is redacted with it;
     * an empty rest keeps its line break. Every scan is bounded by the
     * value it reads, so the pair scan stays linear.
     *
     * @return array{0: int, 1: int}
     */
    private static function lineValue(string $text, int $at, int $length, bool $printRKey): array
    {
        $lineEnd = $at + strcspn($text, "\r\n", $at);
        $word = $at + strspn($text, " \t", $at, $lineEnd - $at);
        $printR = $lineEnd - $word >= 5 && strncasecmp(substr($text, $word, 5), 'array', 5) === 0
            && $word + 5 + strspn($text, " \t", $word + 5, $lineEnd - $word - 5) === $lineEnd;

        if ($word === $lineEnd || $printR) {
            $next = $lineEnd + strspn($text, " \t\r\n", $lineEnd);
            // A print_r block on the next line; one on the key's line is found by valueRange().
            $block = $printR ? null : self::printRBlockEnd($text, $next, $length);

            if ($block !== null) {
                return [$next, $block];
            }

            $openings = $printRKey ? '/\A(?:array\s{0,8}\(|[({])/i' : '/\A(?:array\s{0,8}\(|[(\[{])/i';

            if (preg_match($openings, substr($text, $next, 16), $opening) === 1) {
                $end = self::bracketEnd($text, $next + strlen($opening[0]) - 1, $length);

                return [$printR ? $at : $next, $end + strcspn($text, "\r\n", $end)];
            }
        }

        // A YAML-style value on the following lines (an empty rest, or a `|` or `>` block scalar):
        // the lines that are blank or indented deeper than the key's line. Never after print_r's
        // `[key] =>`, whose deeper next line is a sibling key.
        $blockScalar = $word < $lineEnd && ($text[$word] === '|' || $text[$word] === '>')
            && preg_match(self::YAML_BLOCK, substr($text, $word, $lineEnd - $word)) === 1;

        if (! $printRKey && ($word === $lineEnd || $blockScalar)) {
            $end = self::deeperLinesEnd($text, $at, $lineEnd, $length);

            if ($end > $lineEnd) {
                return [$word === $lineEnd ? $lineEnd + strspn($text, " \t\r\n", $lineEnd) : $at, $end];
            }
        }

        return [$at, $lineEnd];
    }

    /**
     * The end of the last non-blank line after $lineEnd that is indented
     * deeper than the line that holds $at, or at the same indentation and a
     * YAML sequence item (`- x`, valid YAML under a key); blank lines between
     * them are included. $lineEnd when the next non-blank line is neither. Each
     * line is read once: linear. The key's line start is looked for at most
     * 4,096 bytes back; past that the indentation counts as 0, which only
     * redacts more.
     */
    private static function deeperLinesEnd(string $text, int $at, int $lineEnd, int $length): int
    {
        $before = strrpos(substr($text, max(0, $at - 4096), min($at, 4096)), "\n");
        $lineStart = $before === false ? max(0, $at - 4096) : max(0, $at - 4096) + $before + 1;
        $indent = strspn($text, " \t", $lineStart, $at - $lineStart);
        $end = $lineEnd;
        $position = $lineEnd;

        while ($position < $length) {
            $position += substr($text, $position, 2) === "\r\n" ? 2 : 1;
            $stop = $position + strcspn($text, "\r\n", $position);
            $spaces = strspn($text, " \t", $position, $stop - $position);

            if ($position + $spaces < $stop) {
                $item = $text[$position + $spaces] === '-' && in_array($text[$position + $spaces + 1] ?? "\n", [' ', "\t", "\r", "\n"], true);

                if ($spaces < $indent || ($spaces === $indent && ! $item)) {
                    break;
                }

                $end = $stop;
            }

            $position = $stop;
        }

        return $end;
    }

    /**
     * The end (exclusive) of the print_r block that starts at $at
     * (PRINT_R_BLOCK), or null when none starts there. print_r quotes no
     * value, so a `)` inside a value (`[0] => smile :)`) never closes the
     * block: it ends at the first `)` line with the indentation of its `(`
     * line, followed by a line break or the end of the text; the end of the
     * text when there is none. One forward search: linear.
     */
    private static function printRBlockEnd(string $text, int $at, int $length): ?int
    {
        if (preg_match(self::PRINT_R_BLOCK, $text, $match, 0, $at) !== 1) {
            return null;
        }

        $closing = "\n".$match[1].')';
        $search = $at + strlen($match[0]);

        while (($position = strpos($text, $closing, $search)) !== false) {
            $end = $position + strlen($closing);
            $after = $text[$end] ?? '';

            if ($after === '' || $after === "\n" || $after === "\r") {
                return $end;
            }

            $search = $position + 1;
        }

        return $length;
    }

    /**
     * The end (exclusive) of the bracketed value whose opening `[`, `{` or
     * `(` is at $at: the closer that empties a stack of expected closers.
     * Each opener pushes its own closer; a closer pops only when it is the
     * one expected, and any other closer is ignored, so a mismatched closer
     * never ends the value early. Single- and double-quoted strings and
     * their escapes are skipped (JSON, a Python or PHP repr, var_export).
     * The end of the text when the stack never empties. One pass: linear.
     */
    private static function bracketEnd(string $text, int $at, int $length): int
    {
        $closers = ['[' => ']', '{' => '}', '(' => ')'];
        $expected = [];

        for ($index = $at; $index < $length; $index++) {
            $character = $text[$index];

            if ($character === '"' || $character === "'") {
                for ($index++; $index < $length && $text[$index] !== $character; $index++) {
                    if ($text[$index] === '\\') {
                        $index++;
                    }
                }
            } elseif (isset($closers[$character])) {
                $expected[] = $closers[$character];
            } elseif ($expected !== [] && $character === $expected[count($expected) - 1]) {
                array_pop($expected);

                if ($expected === []) {
                    return $index + 1;
                }
            }
        }

        return $length;
    }

    /**
     * @param  Closure(string): bool  $keyMatches  the key rules (Redactor::keyMatches())
     */
    public function __construct(private readonly Closure $keyMatches) {}

}
