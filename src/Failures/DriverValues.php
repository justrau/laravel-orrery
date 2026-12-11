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
     * Only these depths compile a pattern from NAMED, FORMAT or JSONPATH, so a worker caches at most fifteen of them.
     */
    private const NAMED_DEPTHS = [0, 1, 3, 7, 15];

    /**
     * The end of a whole message: the end of the text or %e, the end of the enclosing JSON string;
     * Laravel's connection suffix; or %b, a line break (raw, or escaped at the enclosing string's depth)
     * before a PostgreSQL field line or the end.
     */
    private const END = '(?=\z%e| \(connection: |%b(?:line |detail:  |hint:  |context:  |query:  |where:  |statement:  |\z%e))/';

    /**
     * The rest of each PostgreSQL 18 message (postgres and plpgsql catalogs) that begins with a quoted
     * name, never a value, in folded case. %q is the quote of the first name; %n is a further name.
     * The message then ends: an optional period, then END. Other text can be a value.
     */
    private const NAMED = '/\G(?:'
        .' array must not contain null values'
        .'| cannot be (?:empty\.|higher than %q%n%q)'
        .'| exists but is not a directory'
        .'| has now caught up with upstream server'
        .'| is a (?:composite type|deferrable index|directory|foreign table|function\.|hypothetical-set aggregate\.|partial index|partitioned table|procedure\.|reserved prefix\.|system table|table|view|window function\.)'
        .'| is already (?:a child of %q%n%q\.|a partition|a view|an attribute of type (?:%q%n%q|[a-z0-9_.$])++(?: (?:%q%n%q|[a-z0-9_.$])++){0,2}+)'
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
        .')\.?+'.self::END;

    /**
     * The rest of PostgreSQL 18's format message 'invalid value "%s" for "%s"' (formatting.c) after its
     * value, in folded case: the name of a format pattern (every keyword of DCH_keywords), then END.
     * The fixed DETAIL and HINT lines of a partly parsed integer come before END, because that HINT
     * quotes "FM" and a later quote can close a value. %q is the quote of the value.
     */
    private const FORMAT = '/\G for %q(?:a\.d\.|a\.m\.|ad|am|b\.c\.|bc|cc|d|day|dd|ddd|dy|ff[1-6]|fx|hh|hh12|hh24|i|id|iddd|iw|iy|iyy|iyyy|j|mi|mm|mon|month|ms|of|p\.m\.|pm|q|rm|ss|ssss|sssss|tz|tzh|tzm|us|w|ww|y|y,yyy|yy|yyy|yyyy)%q'
        .'(?:%bdetail:  field requires [0-9]++ characters, but only [0-9]++ could be parsed\.'
        .'%bhint:  if your source string is not fixed-width, try using the %qfm%q modifier\.)?+'.self::END;

    /**
     * The rest of PostgreSQL 18's jsonpath message 'argument "%s" of jsonpath item method .%s() is
     * invalid for type %s' (jsonpath_exec.c) after its value, in folded case: every method and type
     * that the message names, then END.
     */
    private const JSONPATH = '/\G of jsonpath item method \.(?:bigint|boolean|decimal|double|integer|number)\(\) is invalid for type (?:bigint|boolean|double precision|integer|numeric)'.self::END;

    public static function redact(string $text): string
    {
        $end = strlen($text);
        $limit = self::postgresStart($text, $closed);
        $next = 0;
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
            $result .= self::shown($text, $cursor, $start, $closed, $next).'[redacted]';
            $cursor = $stop;
            if ($stop === $end) {
                break;
            }
        }

        return $cursor > $limit || $limit === $end ? $result.self::shown($text, $cursor, $end, $closed, $next) : $result.self::shown($text, $cursor, $limit, $closed, $next).'[redacted]';
    }

    /**
     * The text from $from to $to, with each closed value in it replaced. Calls come in text order,
     * so $next only moves forward.
     *
     * @param  list<array{int, int}>  $closed
     */
    private static function shown(string $text, int $from, int $to, array $closed, int &$next): string
    {
        $result = '';
        $count = count($closed);
        while ($next < $count && $closed[$next][0] < $to) {
            [$open, $close] = $closed[$next];
            if ($close > $from) {
                $result .= substr($text, $from, max($open, $from) - $from).'[redacted]';
                $from = min($close, $to);
                if ($close > $to) {
                    break;
                }
            }
            $next++;
        }

        return $result.substr($text, $from, $to - $from);
    }

    /**
     * The offset where the first PostgreSQL value that runs to the end starts, or the text length.
     * $closed receives the closed values before it, as [start, end] offsets in text order.
     *
     * @param  list<array{int, int}>|null  $closed
     *
     * @param-out list<array{int, int}> $closed
     */
    private static function postgresStart(string $text, ?array &$closed): int
    {
        $closed = [];
        $start = strlen($text);
        if (preg_match('/Failing row contains \(|(?:Token |Escape sequence |but found (?:character |invalid character )?|syntax error in ts(?:query|vector): |malformed (?:array|multirange|range|record) literal: |(?:date\/time field value|interval field value|date|timestamp|time zone displacement) out of range: |time zone |format is not recognized: )'.self::QUOTE.'|CONTEXT:[ \t]++JSON data, line [0-9]++:[ \t]*+/i', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
            $start = $match[0][1] + strlen($match[0][0]);
        }

        // A caseless search without the JIT can scan to the end for each line: search a folded copy.
        $folded = strtolower($text);
        $start = min($start, self::formatValues($folded, $closed));
        // 'invalid value for parameter "%s": "%s"' (guc.c, also with an unquoted number): the name, an
        // identifier, stays readable and the value runs to the end; any other name is hidden with it.
        if (preg_match('/invalid value for parameter ('.self::QUOTE.')(?:[a-z0-9_$.]++\1: (?:\1)?+)?+/', $folded, $match, PREG_OFFSET_CAPTURE) === 1) {
            $start = min($start, $match[0][1] + strlen($match[0][0]));
        }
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
     * The values of PostgreSQL 18's format messages (formatting.c) in folded text. A value that closes
     * goes to $closed, and the format pattern after it stays readable; the offset of the first value
     * that does not close is returned, or the text length.
     *
     * @param  list<array{int, int}>  $closed
     */
    private static function formatValues(string $folded, array &$closed): int
    {
        $start = strlen($folded);

        // 'hour "%d" is invalid for the 12-hour clock': the value is an integer.
        $offset = 0;
        while (preg_match('/hour '.self::QUOTE.'(?=-?[0-9])/', $folded, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $value = $match[0][1] + strlen($match[0][0]);
            $close = $value + ($folded[$value] === '-' ? 1 : 0);
            $close += strspn($folded, '0123456789', $close);
            $closer = substr($match[0][0], 5).' is invalid for the 12-hour clock';
            if (substr_compare($folded, $closer, $close, strlen($closer)) !== 0) {
                $start = $value;
                break;
            }
            $closed[] = [$value, $close];
            $offset = $close + strlen($closer);
        }

        // 'invalid value "%s" for "%s"': PostgreSQL cuts the value at its first whitespace when no
        // allowed value matches, copies the field's length (at most 6 characters, which can hold a
        // space) for an integer, and shows the rest of the input for the patterns TZ and Y,YYY.
        $start = min($start, self::closedValues($folded, 'invalid value ', self::FORMAT, $closed));

        // 'argument "%s" of jsonpath item method .%s() is invalid for type %s': the value is the
        // JSON item as text, which can hold any character.
        $start = min($start, self::closedValues($folded, 'argument ', self::JSONPATH, $closed));
        usort($closed, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $start;
    }

    /**
     * The values that $opener and a quote open, up to the first one that does not close. A value
     * closes only at its first whitespace, with a quote of its own depth before it and the rest of a
     * whole message ($pattern) after it: a value with whitespace can hold a false closer, so it runs
     * to the end. Each closed value goes to $closed; the offset of the first other value is returned,
     * or the text length.
     *
     * @param  list<array{int, int}>  $closed
     */
    private static function closedValues(string $folded, string $opener, string $pattern, array &$closed): int
    {
        $offset = 0;
        while (preg_match('/'.$opener.self::QUOTE.'/', $folded, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $value = $match[0][1] + strlen($match[0][0]);
            $quote = substr($match[0][0], strlen($opener));
            $slashes = strlen($quote) - 1;
            $space = $value + strcspn($folded, " \t\n\r\f\v", $value);
            $end = $space - 1 - $slashes >= $value && $folded[$space - 1] === '"' && self::backslashesBefore($folded, $space - 1, $value) === $slashes
                ? self::wholeMessageEnd($folded, $space, $quote, $pattern)
                : null;
            if ($end === null) {
                return $value;
            }
            $closed[] = [$value, $space - 1 - $slashes];
            $offset = $end;
        }

        return strlen($folded);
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

        return self::wholeMessageEnd($folded, $close + 1, $quote, self::NAMED);
    }

    /**
     * The offset after the rest of a message that $pattern matches at $at, where $quote opened the
     * quoted text before it; null when no such message follows or the quoted text can be a value.
     */
    private static function wholeMessageEnd(string $folded, int $at, string $quote, string $pattern): ?int
    {
        $slashes = strlen($quote) - 1;
        if (! in_array($slashes, self::NAMED_DEPTHS, true)) {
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
        $pattern = strtr($pattern, [
            '%q' => preg_quote($quote, '/'),
            '%n' => '[^"\\\\\r\n]*+',
            '%e' => $enclosing,
            '%b' => '(?:\r\n?+|\n'.$break.')',
        ]);
        if (preg_match($pattern, $folded, $named, 0, $at) !== 1) {
            return null;
        }
        $end = $at + strlen($named[0]);
        // A later quote of the same or a deeper depth, on any later line, can close a value that holds
        // a whole name message and a field line. The next quote decides: a shallower one ends the
        // enclosing JSON string, so text after it is outside the message.
        $next = strpos($folded, '"', $end);
        if ($next !== false && self::backslashesBefore($folded, $next, $end) >= $slashes) {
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
