<?php

namespace Justrau\Orrery\Failures;

/** Removes values repeated by database drivers outside the SQL statement. */
final class DriverValues
{
    private const MYSQL = "/(?:Duplicate entry |(?:Truncated )?Incorrect [A-Za-z]++ value: )(\\\\?')/i";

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
            $delimiter = $match[1][0].(strncasecmp($prefix, 'Duplicate entry ', 16) === 0 ? ' for key ' : ' for column');
            $close = strncasecmp($prefix, 'Truncated ', 10) === 0 ? false : strripos($text, $delimiter);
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
        if (preg_match('/Failing row contains \(|(?:Token |Escape sequence |but found (?:character |invalid character )?|syntax error in ts(?:query|vector): |malformed (?:array|multirange|range|record) literal: |(?:date\/time field value|interval field value|date|timestamp|time zone displacement) out of range: )\\\\?"|CONTEXT:[ \t]++JSON data, line [0-9]++:[ \t]*+/i', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
            $start = $match[0][1] + strlen($match[0][0]);
        }

        // A caseless search without the JIT can scan to the end for each line: search a folded copy.
        $folded = strtolower($text);
        $start = min($start, self::delimitedStart($folded, '/key \(/', ')=('));
        foreach (['"', '\\"'] as $quote) {
            $start = min($start, self::delimitedStart($folded, '/invalid input syntax for (?:type )?|invalid input value for enum /', ': '.$quote));

            // Disjoint spans prevent repeated incomplete prefixes rescanning a suffix.
            $offset = 0;
            $closer = $quote.' is out of range for type ';
            while (($close = strpos($folded, $closer, $offset)) !== false) {
                $span = substr($folded, $offset, $close - $offset);
                // A float value has no "value " label: its own quote opens it.
                $open = strrpos($span, $quote);
                if ($open !== false) {
                    $named = strrpos($span, 'value '.$quote);
                    $start = min($start, $offset + ($named !== false ? $named + 6 : $open) + strlen($quote));
                    break;
                }
                $offset = $close + strlen($closer);
            }
            // A cut generic value needs an earlier, specific range diagnostic.
            if (preg_match('/SQLSTATE\[22003\]|out of range/i', $text, $marker, PREG_OFFSET_CAPTURE) === 1) {
                foreach (['value '.$quote, 'ERROR:  '.$quote] as $opener) {
                    $open = stripos($text, $opener, $marker[0][1] + strlen($marker[0][0]));
                    if ($open !== false) {
                        $start = min($start, $open + strlen($opener));
                    }
                }
            }
        }

        // A value runs to the end of the text, escaped or not: an escaped quote inside a value
        // or a cut value can look like its closer, and a later form can start inside it.
        return $start;
    }

    /** A missing delimiter advances past the entire line already examined. */
    private static function delimitedStart(string $text, string $pattern, string $delimiter): int
    {
        $offset = 0;
        while (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1] + strlen($match[0][0]);
            $length = strcspn($text, "\r\n", $start);
            $close = strpos(substr($text, $start, $length), $delimiter);
            if ($close !== false) {
                return $start + $close + strlen($delimiter);
            }
            $offset = $start + $length;
        }

        return strlen($text);
    }
}
