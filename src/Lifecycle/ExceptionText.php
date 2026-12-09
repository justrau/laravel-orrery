<?php

namespace Justrau\Orrery\Lifecycle;

use Illuminate\Database\QueryException;
use Justrau\Orrery\Failures\DriverValues;
use Throwable;

/**
 * The stored text of an exception.
 *
 * - exception: PHP's trace layout without arguments, with SQL bindings and
 *   driver values masked. Invalid UTF-8 is scrubbed and each NUL byte is
 *   written as the two characters \0. Postgres refuses both in a text column.
 * - exception_class: the class name; an anonymous class without the NUL
 *   byte and the declaring file that PHP adds to its name.
 * - exception_message: the sanitised message, cut to 60,000 bytes on a
 *   character boundary (the MySQL TEXT limit is 65,535 bytes).
 * - context: the JSON of $e->context() when the method exists.
 * - Every byte length is measured on the stored value.
 */
final class ExceptionText
{
    public const MESSAGE_BYTES = 60000;

    public const CLASS_CHARACTERS = 255;

    /**
     * @return array{exception: ?string, exception_bytes: ?int, exception_class: ?string, exception_message: ?string, context: ?string, context_bytes: ?int}
     */
    public static function columns(?Throwable $e): array
    {
        if ($e === null) {
            return [
                'exception' => null,
                'exception_bytes' => null,
                'exception_class' => null,
                'exception_message' => null,
                'context' => null,
                'context_bytes' => null,
            ];
        }

        $text = self::sanitise(self::describe($e));
        $context = self::context($e);

        return [
            'exception' => $text,
            'exception_bytes' => strlen($text),
            'exception_class' => mb_substr(self::className($e), 0, self::CLASS_CHARACTERS),
            'exception_message' => mb_strcut(self::sanitise(self::maskedMessage($e->getMessage(), $e)), 0, self::MESSAGE_BYTES, 'UTF-8'),
            'context' => $context,
            'context_bytes' => $context === null ? null : strlen($context),
        ];
    }

    /**
     * The class name without the part after a NUL byte: PHP names an
     * anonymous class `Parent@anonymous`, a NUL byte, and the path and line
     * of the file that declared it.
     */
    private static function className(Throwable $e): string
    {
        $class = $e::class;
        $end = strpos($class, "\0");

        return self::sanitise($end === false ? $class : substr($class, 0, $end));
    }

    /**
     * Valid UTF-8 without NUL bytes.
     */
    public static function sanitise(string $text): string
    {
        return str_replace("\0", '\\0', mb_scrub($text, 'UTF-8'));
    }

    private static function describe(Throwable $e): string
    {
        $entries = [];
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $entry = $current::class.': '.self::maskedMessage($current->getMessage(), $e)
                .' in '.$current->getFile().':'.$current->getLine()."\nStack trace:\n";
            $frames = $current->getTrace();
            foreach ($frames as $index => $frame) {
                $location = isset($frame['file']) ? $frame['file'].'('.($frame['line'] ?? 0).')' : '[internal function]';
                $entry .= '#'.$index.' '.$location.': '.($frame['class'] ?? '').($frame['type'] ?? '').$frame['function']."()\n";
            }
            $entries[] = $entry.'#'.count($frames).' {main}';
        }

        return implode("\n\nNext ", array_reverse($entries));
    }

    /** Match complete messages using objects, so markers inside values cannot create boundaries. */
    private static function maskedMessage(string $message, Throwable $e): string
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (! $current instanceof QueryException || $current->getPrevious() === null || $current->getMessage() === '') {
                continue;
            }
            $parts = explode($current->getMessage(), $message);
            if (count($parts) === 1) {
                continue;
            }

            $previous = $current->getPrevious();
            $masked = new QueryException(
                $current->getConnectionName(), $current->getSql(), $current->getBindings(),
                $previous, $current->getConnectionDetails(), $current->readWriteType,
                maskBindings: true,
            );
            $tail = substr($masked->getMessage(), strlen($previous->getMessage()));
            $replacement = self::maskedMessage($previous->getMessage(), $previous).$tail;

            return implode($replacement, array_map(
                static fn (string $part): string => self::maskedMessage($part, $previous),
                $parts,
            ));
        }

        return DriverValues::redact(self::queryTail($message));
    }

    /** No text delimiter can reliably close SQL that contains interpolated values. */
    public static function queryTail(string $message): string
    {
        $connection = strpos($message, ' (Connection: ');
        $sql = $connection === false ? false : strpos($message, ', SQL: ', $connection);
        if ($sql === false) {
            return $message;
        }

        return substr($message, 0, $sql + 7).'[redacted]'.(str_ends_with($message, ')') ? ')' : '');
    }

    /**
     * Best-effort boundaries for legacy stored traces only; writes use Throwable objects.
     *
     * @param  callable(string): string  $transform
     */
    public static function mapTraceMessages(string $text, callable $transform): string
    {
        $result = '';
        $cursor = 0;
        $offset = 0;
        while (($newline = strpos($text, "\n", $offset)) !== false) {
            $start = $offset;
            $offset = $newline + 1;
            if (substr_compare($text, 'Next ', $offset, 5) === 0) {
                $fragment = substr($text, $cursor, $offset - $cursor);
                $message = rtrim($fragment, "\r\n");
                $result .= $transform($message).substr($fragment, strlen($message));
                $cursor = $offset;
            }
            if (substr_compare($text, 'Stack trace:', $offset, 12) !== 0) {
                continue;
            }
            $line = rtrim(substr($text, $start, $newline - $start), "\r");
            $in = strrpos($line, ' in ');
            $colon = strrpos($line, ':');
            if ($in === false || $colon === false || $colon <= $in + 4 || ! ctype_digit(substr($line, $colon + 1))) {
                continue;
            }
            $end = $start + $in;
            $result .= $transform(substr($text, $cursor, $end - $cursor));
            $result .= substr($text, $end, $offset - $end);
            $cursor = $offset;
        }

        return $result.$transform(substr($text, $cursor));
    }

    private static function context(Throwable $e): ?string
    {
        if (! method_exists($e, 'context')) {
            return null;
        }

        try {
            $json = json_encode($e->context(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        // JSON escapes a NUL byte as \u0000, and the substitution keeps it valid UTF-8.
        return is_string($json) ? self::sanitise($json) : null;
    }
}
