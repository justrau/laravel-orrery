<?php

namespace Justrau\Orrery\Failures;

/** Removes values repeated by database drivers outside the SQL statement. */
final class DriverValues
{
    public static function redact(string $text): string
    {
        $end = strlen($text);
        $result = '';
        $cursor = 0;

        // A value may contain a closing phrase: only the last one is usable.
        while (preg_match("/(?:Duplicate entry |(?:Truncated )?Incorrect [A-Za-z]++ value: )(\\\\?')/i", $text, $match, PREG_OFFSET_CAPTURE, $cursor) === 1) {
            [$prefix, $at] = $match[0];
            $start = $at + strlen($prefix);
            $delimiter = $match[1][0].(strncasecmp($prefix, 'Duplicate entry ', 16) === 0 ? ' for key ' : ' for column');
            $close = strncasecmp($prefix, 'Truncated ', 10) === 0 ? false : strripos($text, $delimiter);
            $stop = $close === false || $close < $start ? $end : $close;
            if (strcspn($text, "\r\n", $start, $stop - $start) < $stop - $start) {
                $stop = $end;
            }
            $result .= substr($text, $cursor, $start - $cursor).'[redacted]';
            $cursor = $stop;
        }

        return self::postgres($result.substr($text, $cursor));
    }

    private static function postgres(string $text): string
    {
        $start = strlen($text);
        if (preg_match('/Failing row contains \(|(?:Token |malformed array literal: |date\/time field value out of range: )\\\\?"|CONTEXT:[ \t]++JSON data, line [0-9]++:[ \t]*+/i', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
            $start = $match[0][1] + strlen($match[0][0]);
        }

        $start = min($start, self::delimitedStart($text, '/Key \(/i', ')=('));
        foreach (['"', '\\"'] as $quote) {
            $start = min($start, self::delimitedStart($text, '/invalid input syntax for (?:type )?|invalid input value for enum /i', ': '.$quote));

            // Disjoint spans prevent repeated incomplete prefixes rescanning a suffix.
            $folded = strtolower($text);
            $offset = 0;
            $closer = $quote.' is out of range for type ';
            while (($close = strpos($folded, $closer, $offset)) !== false) {
                $open = strrpos(substr($folded, $offset, $close - $offset), 'value '.$quote);
                if ($open !== false) {
                    $start = min($start, $offset + $open + 6 + strlen($quote));
                    break;
                }
                $offset = $close + strlen($closer);
            }
            // A cut generic value needs an earlier, specific range diagnostic.
            if (preg_match('/SQLSTATE\[22003\]|out of range/i', $text, $marker, PREG_OFFSET_CAPTURE) === 1) {
                $open = stripos($text, 'value '.$quote, $marker[0][1] + strlen($marker[0][0]));
                if ($open !== false) {
                    $start = min($start, $open + 6 + strlen($quote));
                }
            }
        }

        if ($start === strlen($text)) {
            return $text;
        }
        // Keep the JSON wrapper after a complete escaped value; a cut value consumes the rest.
        $close = $start >= 2 && substr($text, $start - 2, 2) === '\\"' ? strrpos($text, '\\"') : false;
        $suffix = $close !== false && $close >= $start ? substr($text, $close) : '';

        // The suffix has no escaped opener after its leading quote: at most one more scan.
        return substr($text, 0, $start).'[redacted]'.self::postgres($suffix);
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
