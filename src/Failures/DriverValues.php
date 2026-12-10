<?php

namespace Justrau\Orrery\Failures;

/** Removes values repeated by database drivers outside the SQL statement. */
final class DriverValues
{
    private const MYSQL = "/(?:Duplicate entry |(?:Truncated )?Incorrect [A-Za-z]++ value: |Invalid [A-Za-z0-9_]++ character string: |Cannot convert string |Illegal [A-Za-z0-9_]++ |Foreign key constraint for table \\\\?'[^'\\r\\n]*+\\\\?', record )(\\\\?')/i";

    /** A double quote after no backslash or an odd run of them: plain, or JSON-escaped once, twice or more. */
    private const QUOTE = '(?:(?:\\\\\\\\)*+\\\\)?"';

    /** The text after the closing quote of a PostgreSQL message that quotes a name, never a value. */
    private const NAMED = '/\G(?: is (?:a |an |already |now |of |not (?:an |partitioned|supported|a (?!n|valid (?:bi|h))))| (?:cannot|array|exists|has|must|parser|setting|versus|was) |: )/';

    public static function redact(string $text): string
    {
        $end = strlen($text);
        $limit = self::postgresStart($text);
        $result = '';
        $cursor = 0;

        // A value may contain a closing phrase: only the last one is usable.
        $found = preg_match(self::MYSQL, $text, $match, PREG_OFFSET_CAPTURE);
        while ($found === 1) {
            [$prefix, $at] = $match[0];
            $start = $at + strlen($prefix);
            if ($start >= $limit) {
                break;
            }
            // Only a duplicate entry and an incorrect value have a closing phrase; other values run to the end.
            $delimiter = match (true) {
                strncasecmp($prefix, 'Duplicate entry ', 16) === 0 => ' for key ',
                strncasecmp($prefix, 'Incorrect ', 10) === 0 => ' for column',
                default => null,
            };
            $close = $delimiter === null ? false : strripos($text, $match[1][0].$delimiter);
            // The last closer can belong to a PostgreSQL value that starts before or at it.
            $stop = $close === false || $close < $start || $close >= $limit ? $end : $close;
            if (strcspn($text, "\r\n", $start, $stop - $start) < $stop - $start) {
                $stop = $end;
            }
            // The last closer can belong to a later MySQL value: then text between could be a value.
            $found = preg_match(self::MYSQL, $text, $match, PREG_OFFSET_CAPTURE, $start);
            if ($found === 1 && $match[0][1] < $stop) {
                $stop = $end;
            }
            $result .= substr($text, $cursor, $start - $cursor).'[redacted]';
            $cursor = $stop;
            if ($stop === $end) {
                break;
            }
        }

        return $cursor > $limit || $limit === $end ? $result.substr($text, $cursor) : $result.substr($text, $cursor, $limit - $cursor).'[redacted]';
    }

    /** The offset where the first PostgreSQL value starts, or the text length. */
    private static function postgresStart(string $text): int
    {
        $start = strlen($text);
        if (preg_match('/Failing row contains \(|(?:Token |Escape sequence |but found (?:character |invalid character )?|syntax error in ts(?:query|vector): |malformed (?:array|multirange|range|record) literal: |(?:date\/time field value|interval field value|date|timestamp|time zone displacement) out of range: )'.self::QUOTE.'|CONTEXT:[ \t]++JSON data, line [0-9]++:[ \t]*+/i', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
            $start = $match[0][1] + strlen($match[0][0]);
        }

        // A caseless search without the JIT can scan to the end for each line: search a folded copy.
        $folded = strtolower($text);
        $start = min($start, self::delimitedStart($folded, '/key \(/', '/\)=\(/'));
        $start = min($start, self::delimitedStart($folded, '/invalid input syntax for (?:type )?|invalid input value for enum /', '/: '.self::QUOTE.'/'));

        // Disjoint spans prevent repeated incomplete prefixes rescanning a suffix.
        $offset = 0;
        $closer = '" is out of range for type ';
        while (($close = strpos($folded, $closer, $offset)) !== false) {
            $span = substr($folded, $offset, $close - $offset);
            // A float value has no "value " label: its own quote opens it.
            $open = strrpos($span, '"');
            if ($open !== false) {
                $start = min($start, $offset + (self::labelEnd($span) ?? $open + 1));
                break;
            }
            $offset = $close + strlen($closer);
        }

        // A cut generic value needs an earlier, specific range diagnostic.
        if (preg_match('/SQLSTATE\[22003\]|out of range/i', $text, $marker, PREG_OFFSET_CAPTURE) === 1
            && preg_match('/(?:value |error:  )'.self::QUOTE.'/', $folded, $match, PREG_OFFSET_CAPTURE, $marker[0][1] + strlen($marker[0][0])) === 1) {
            $start = min($start, $match[0][1] + strlen($match[0][0]));
        }

        // PostgreSQL's severity prefix opens a value (a cut float, "is not a number"), unless the
        // same quote closes it on its line and a message that quotes a name follows.
        $offset = 0;
        while (preg_match('/error:  '.self::QUOTE.'/', $folded, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $value = $match[0][1] + strlen($match[0][0]);
            $slashes = strlen($match[0][0]) - 9;
            $close = strpos($folded, '"', $value);
            if ($close === false
                || $close - $slashes < $value
                || strcspn($folded, "\r\n", $value, $close - $value) < $close - $value
                || strspn($folded, '\\', $close - $slashes, $slashes) !== $slashes
                || ($close - $slashes > $value && $folded[$close - $slashes - 1] === '\\')
                || preg_match(self::NAMED, $folded, $named, 0, $close + 1) !== 1) {
                $start = min($start, $value);
                break;
            }
            $offset = $close + 1;
        }

        // A value runs to the end of the text, escaped or not: an escaped quote inside a value
        // or a cut value can look like its closer, and a later form can start inside it.
        return $start;
    }

    /** The offset after the quote of the last "value " label in a span, or null without one. */
    private static function labelEnd(string $span): ?int
    {
        $length = strlen($span);
        $at = $length;
        // Each step searches only before the previous quote, so the walk reads the span once.
        while ($at > 0 && ($quote = strrpos($span, '"', $at - $length - 1)) !== false) {
            $slashes = 0;
            while ($quote > $slashes && $span[$quote - $slashes - 1] === '\\') {
                $slashes++;
            }
            $label = $quote - $slashes - 6;
            if (($slashes === 0 || $slashes % 2 === 1) && $label >= 0 && substr_compare($span, 'value ', $label, 6) === 0) {
                return $quote + 1;
            }
            $at = $quote;
        }

        return null;
    }

    /** A missing delimiter advances past the entire line already examined. */
    private static function delimitedStart(string $text, string $pattern, string $delimiter): int
    {
        $offset = 0;
        while (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1] + strlen($match[0][0]);
            $length = strcspn($text, "\r\n", $start);
            if (preg_match($delimiter, substr($text, $start, $length), $close, PREG_OFFSET_CAPTURE) === 1) {
                return $start + $close[0][1] + strlen($close[0][0]);
            }
            $offset = $start + $length;
        }

        return strlen($text);
    }
}
