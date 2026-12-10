<?php

namespace Justrau\Orrery\Failures;

/** Removes values repeated by database drivers outside the SQL statement. */
final class DriverValues
{
    private const MYSQL = "/(?:Duplicate entry |(?:Truncated )?Incorrect [A-Za-z]++ value: |Invalid [A-Za-z0-9_]++ character string: |Cannot convert string |Illegal [A-Za-z0-9_]++ |Foreign key constraint for table \\\\?'[^'\\r\\n]*+\\\\?', record )(\\\\?')/i";

    /** A double quote after no backslash or an odd run of them: plain, or JSON-escaped once, twice or more. */
    private const QUOTE = '(?:(?:\\\\\\\\)*+\\\\)?"';

    /**
     * The backslashes before a quote that plain text and text JSON-encoded one to four times give.
     * Only these depths compile a pattern from NAMED, so a worker caches at most five of them.
     */
    private const NAMED_DEPTHS = [0, 1, 3, 7, 15];

    /**
     * The rest of each PostgreSQL 18 message (postgres and plpgsql catalogs) that begins with a quoted
     * name, never a value, in folded case. %q is the quote of the first name; %n is a further name.
     * The message then ends: an optional period, then the end of the text or %e, the end of the
     * enclosing JSON string; Laravel's connection suffix; or %b, a line break (raw, or escaped at
     * the enclosing string's depth) before a PostgreSQL field line or the end. Other text can be a value.
     */
    private const NAMED = '/\G(?:'
        .' array must not contain null values'
        .'| cannot be (?:empty\.|higher than %q%n%q)'
        .'| exists but is not a directory'
        .'| has now caught up with upstream server'
        .'| is a (?:composite type|deferrable index|directory|foreign table|function\.|hypothetical-set aggregate\.|partial index|partitioned table|procedure\.|reserved prefix\.|system table|table|view|window function\.)'
        .'| is already (?:a child of %q%n%q\.|a partition|a view|an attribute of type (?:[a-z0-9_.$]|%q)++(?: (?:[a-z0-9_.$]|%q)++){0,2}+)'
        .'| is an (?:aggregate function\.?|index|ordered-set aggregate\.|ordinary aggregate function\.)'
        .'| is not a (?:brin index|gin index|composite type|directory or symbolic link|domain|foreign table|hash partitioned table|materialized view|partitioned table|physical replication slot\.|sequence|table(?:,? (?:or )?(?:view|materialized view|composite type|index|sequence|foreign table|toast table))*+|type|typed table|unique index|valid (?:base type for a domain|data directory|encoding name|operator name)|view|known variable|scalar variable)'
        .'| is not an (?:existing enum label|index(?: for table %q%n%q)?)'
        .'| is not (?:partitioned|supported (?:for (?:wal|data) because [a-z0-9_]++ is too small\.|on this platform\.))'
        .'| is now a reserved prefix\.'
        .'| is of the wrong type'
        .'| must be (?:0 or between [0-9]++ kb and [0-9]++ kb\.|a multiple of [0-9]++\.|at least twice %q%n%q)'
        .'| parser failed\.'
        .'| setting %q%n%q not supported by this build'
        .'| versus %q%n%q'
        .'| was renamed to %q%n%q\.'
        .'|: (?:found [0-9]++ removable, [0-9]++ nonremovable row versions in [0-9]++ (?:out of [0-9]++ )?pages|removed [0-9]++ row versions in [0-9]++ pages|scanned [0-9]++ of [0-9]++ pages, containing [0-9]++ live rows and [0-9]++ dead rows; [0-9]++ rows in sample, [0-9]++ estimated total rows|(?:stopping|suspending) truncate due to conflicting lock request|truncated [0-9]++ to [0-9]++ pages)'
        .')\.?+(?=\z%e| \(connection: |%b(?:line |detail:  |hint:  |context:  |query:  |where:  |statement:  |\z%e))/';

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
            if (str_contains($span, '"')) {
                $start = min($start, $offset + self::rangeOpener($span));
                break;
            }
            $offset = $close + strlen($closer);
        }
        $start = min($start, self::rangeStartPerQuote($folded));

        // A cut generic value needs an earlier, specific range diagnostic.
        if (preg_match('/SQLSTATE\[22003\]|out of range/i', $text, $marker, PREG_OFFSET_CAPTURE) === 1
            && preg_match('/(?:value |error:  )'.self::QUOTE.'/', $folded, $match, PREG_OFFSET_CAPTURE, $marker[0][1] + strlen($marker[0][0])) === 1) {
            $start = min($start, $match[0][1] + strlen($match[0][0]));
        }

        // PostgreSQL's severity prefix opens a value (a cut float, "is not a number", a RAISE text),
        // unless a whole PostgreSQL message that quotes a name follows it.
        $offset = 0;
        while (preg_match('/error:  '.self::QUOTE.'/', $folded, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $value = $match[0][1] + strlen($match[0][0]);
            $end = self::nameMessageEnd($folded, $value, substr($match[0][0], 8));
            if ($end === null) {
                $start = min($start, $value);
                break;
            }
            $offset = $end;
        }

        // A value runs to the end of the text, escaped or not: an escaped quote inside a value
        // or a cut value can look like its closer, and a later form can start inside it.
        return $start;
    }

    /**
     * Where a range value opens in the span before its closing quote: after the last "value " label,
     * else after the last quote, with the closer's escape depth (a quote of another depth is inside the
     * value; without one of that depth, the earliest quote of any depth opens it). The last label of
     * another depth opens it when that is earlier, so a mixed text never shows more than one depth did.
     */
    private static function rangeOpener(string $span): int
    {
        $length = strlen($span);
        $depth = self::backslashesBefore($span, $length, 0);
        $same = null;
        $labels = [];
        $at = $length - $depth;
        // Each step searches only before the previous quote, so the walk reads the span once.
        while ($at > 0 && ($quote = strrpos($span, '"', $at - $length - 1)) !== false) {
            $slashes = self::backslashesBefore($span, $quote, 0);
            $label = $quote - $slashes - 6;
            if ($label >= 0 && ! isset($labels[$slashes]) && substr_compare($span, 'value ', $label, 6) === 0) {
                $labels[$slashes] = $quote + 1;
            }
            if ($slashes === $depth) {
                $same ??= $quote + 1;
            }
            $at = $quote - $slashes;
        }
        $open = $labels[$depth] ?? $same ?? (int) strpos($span, '"') + 1;

        return $labels === [] ? $open : min($open, ...array_values($labels));
    }

    /**
     * The 0.5.2 range opener: a separate scan for plain and once-escaped closers, each opening after
     * its last "value " label, else its last quote of that form. Taking the earlier of this and
     * rangeOpener() never shows more than 0.5.2 did when closers of two depths nest.
     */
    private static function rangeStartPerQuote(string $folded): int
    {
        $start = strlen($folded);
        foreach (['"', '\\"'] as $quote) {
            // Disjoint spans prevent repeated incomplete prefixes rescanning a suffix.
            $offset = 0;
            $closer = $quote.' is out of range for type ';
            while (($close = strpos($folded, $closer, $offset)) !== false) {
                $span = substr($folded, $offset, $close - $offset);
                $open = strrpos($span, $quote);
                if ($open !== false) {
                    $named = strrpos($span, 'value '.$quote);
                    $start = min($start, $offset + ($named !== false ? $named + 6 : $open) + strlen($quote));
                    break;
                }
                $offset = $close + strlen($closer);
            }
        }

        return $start;
    }

    /**
     * The offset after a whole PostgreSQL message that quotes a name opened by $quote at $value,
     * or null when the quoted text can be a value.
     */
    private static function nameMessageEnd(string $folded, int $value, string $quote): ?int
    {
        $slashes = strlen($quote) - 1;
        $close = strpos($folded, '"', $value);
        if ($close === false || ! in_array($slashes, self::NAMED_DEPTHS, true)) {
            return null;
        }
        $length = $close - $slashes - $value;
        // A name on one line, without a backslash: an escaped character (a newline written as \n
        // in JSON) or a closing quote of another depth makes the quoted text a value.
        if ($length < 0
            || strcspn($folded, "\r\n\\", $value, $length) < $length
            || strspn($folded, '\\', $value + $length, $slashes) !== $slashes) {
            return null;
        }
        // A quote after an odd run of 2n + 1 backslashes sits in a string whose own quote has n
        // backslashes, and whose line break is written with n + 1 backslashes before "n".
        $enclosing = $break = '';
        if ($slashes > 0) {
            $level = intdiv($slashes - 1, 2);
            $enclosing = '|'.preg_quote(str_repeat('\\', $level).'"', '/');
            $escape = preg_quote(str_repeat('\\', $level + 1), '/');
            $break = '|(?:'.$escape.'r)?+'.$escape.'n';
        }
        $pattern = strtr(self::NAMED, [
            '%q' => preg_quote($quote, '/'),
            '%n' => '[^"\\\\\r\n]*+',
            '%e' => $enclosing,
            '%b' => '(?:\r\n?+|\n'.$break.')',
        ]);
        if (preg_match($pattern, $folded, $named, 0, $close + 1) !== 1) {
            return null;
        }
        $end = $close + 1 + strlen($named[0]);
        // A later quote of the same depth before the connection suffix's line ends can close a value
        // that holds a whole name message.
        $next = strpos($folded, '"', $end);
        if ($next !== false
            && str_starts_with(substr($folded, $end, 14), ' (connection: ')
            && strcspn($folded, "\r\n", $end, $next - $end) === $next - $end
            && self::backslashesBefore($folded, $next, $end) >= $slashes) {
            return null;
        }

        return $end;
    }

    /** The length of the run of backslashes that ends before $at, reading back no further than $floor. */
    private static function backslashesBefore(string $text, int $at, int $floor): int
    {
        $count = 0;
        while ($at - $count > $floor && $text[$at - $count - 1] === '\\') {
            $count++;
        }

        return $count;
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
