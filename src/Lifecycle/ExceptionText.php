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

    /** The parts of a legacy stored trace, read by withoutStoredArguments(). */
    private const MESSAGE = 0;

    private const FRAMES = 1;

    private const AFTER_MAIN = 2;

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

        $messages = self::maskedMessages($e);
        $text = self::sanitise(self::describe($e, $messages));
        $context = self::context($e);

        return [
            'exception' => $text,
            'exception_bytes' => strlen($text),
            'exception_class' => mb_substr(self::className($e), 0, self::CLASS_CHARACTERS),
            'exception_message' => mb_strcut(self::sanitise($messages[spl_object_id($e)]), 0, self::MESSAGE_BYTES, 'UTF-8'),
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

    /** @param array<int, string> $messages */
    private static function describe(Throwable $e, array $messages): string
    {
        $entries = [];
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $entry = $current::class.': '.$messages[spl_object_id($current)]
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

    /** @return array<int, string> */
    private static function maskedMessages(Throwable $e): array
    {
        $chain = [];
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $chain[] = $current;
        }
        $messages = [];
        $replacements = [];
        foreach (array_reverse($chain) as $current) {
            $previous = $current->getPrevious();
            if (! $current instanceof QueryException || $previous === null || $current->getMessage() === '') {
                $messages[spl_object_id($current)] = self::maskedMessage($current->getMessage(), $replacements);

                continue;
            }
            $masked = new QueryException(
                $current->getConnectionName(), $current->getSql(), [],
                $previous, $current->getConnectionDetails(), $current->readWriteType,
            );
            $tail = substr($masked->getMessage(), strlen($previous->getMessage()));
            $replacement = $messages[spl_object_id($previous)].$tail;
            $messages[spl_object_id($current)] = $replacement;
            $replacements[$current->getMessage()] = $replacement;
        }

        return $messages;
    }

    /**
     * Match complete messages using objects, so markers inside values cannot create boundaries.
     *
     * @param  array<non-empty-string, string>  $replacements
     */
    private static function maskedMessage(string $message, array $replacements): string
    {
        if (isset($replacements[$message])) {
            return $replacements[$message];
        }
        if (str_contains($message, ' (Connection: ')) {
            foreach (array_reverse($replacements, true) as $original => $replacement) {
                $parts = explode($original, $message);
                if (count($parts) === 1) {
                    continue;
                }

                return implode($replacement, array_map(
                    static fn (string $part): string => self::maskedMessage($part, $replacements),
                    $parts,
                ));
            }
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
        // Remove arguments first: a transform such as the SQL cut must never see them. A transform
        // changes text only inside one message or frame segment, so the layout stays as it is.
        $text = self::withoutStoredArguments($text);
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

    /**
     * Legacy stored traces keep only PHP's own layout, and fail closed. A
     * trace section starts at a `Stack trace:` line after a line that ends in
     * ` in <file>:<line>`. In it, only these lines stay:
     *
     * - a frame line numbered one above the frame before it (the first is
     *   `#0`), with its arguments removed;
     * - the `#<n> {main}` line with the next number, which ends the frames;
     * - after `{main}`: empty lines, then a `Next ` header after at least one
     *   of them (PHP writes one), which starts the next exception's message.
     *
     * A message can hold a whole trace (a wrapped exception, a PHP fatal
     * error). Its `{main}` line can carry the outer location (`#1 {main} in
     * /app/x.php:6`, a file without spaces), or message lines can follow it. Those lines are held
     * back. When no line of their section was removed, no frame of it had
     * arguments that did not close on their line, and a `Stack trace:`
     * line follows them straight after a line that ends in a location, they
     * are the rest of the message: they stay, and a new section starts at
     * `#0`. Otherwise they are removed, except that a `{main}` line with
     * the outer location keeps its bare `#<n> {main}`, so the section still
     * ends there on a second pass. A removed line can be part of an
     * argument, and an argument can forge the lines after it. A held
     * line never parses as a frame, so 0.5.3 showed it unchanged too, and
     * never starts with `Next `.
     *
     * Every other non-empty line in a section (the continuation lines of an
     * argument, a frame with the wrong number, a forged `{main}`, `Next ` or
     * `Stack trace:` line) is removed with its line break. Empty lines stay.
     * Without a `{main}` line (a cut trace), lines are removed to the end.
     * The result is stable: a second pass changes nothing.
     */
    public static function withoutStoredArguments(string $text): string
    {
        $lines = explode("\n", $text);
        $previous = '';
        $section = self::MESSAGE;
        $expected = '0';
        $blank = false;
        $held = [];
        $clean = true;
        $dropped = [];
        // The bare `#<n> {main}` line of each held outer `{main}` line, by line index (see heldDropped()).
        $bare = [];
        foreach ($lines as $index => &$line) {
            $plain = rtrim($line, "\r");
            if ($section === self::MESSAGE) {
                if ($plain === 'Stack trace:' && self::endsInLocation($previous)) {
                    $section = self::FRAMES;
                    $expected = '0';
                    $clean = true;
                }
                $previous = $plain;

                continue;
            }
            if ($plain === '') {
                $blank = true;

                continue;
            }
            if ($section === self::AFTER_MAIN) {
                if ($clean && $plain === 'Stack trace:' && end($held) === $index - 1 && self::endsInLocation(rtrim($lines[$index - 1], "\r"))) {
                    // The held lines are the rest of a message that held a trace.
                    $held = [];
                    $section = self::FRAMES;
                    $expected = '0';
                } elseif ($blank && str_starts_with($plain, 'Next ')) {
                    array_push($dropped, ...self::heldDropped($lines, $held, $bare));
                    $held = [];
                    $section = self::MESSAGE;
                    $previous = $plain;
                } else {
                    $blank = false;
                    $digits = str_starts_with($plain, '#') ? strspn($plain, '0123456789', 1) : 0;
                    // PHP writes no frame and no `Next ` header without an empty line here.
                    if (str_starts_with($plain, 'Next ') || ($digits > 0 && substr($plain, $digits + 1, 1) === ' ' && self::frameWithoutArguments($plain, $digits + 2) !== null)) {
                        $dropped[] = $index;
                        // A forged line here can sit inside an argument: trust no later held line.
                        $clean = false;
                    } else {
                        $held[] = $index;
                    }
                }

                continue;
            }
            $main = '#'.$expected.' {main}';
            $outer = str_starts_with($plain, $main.' in ') && self::isFileAndLine(substr($plain, strlen($main) + 4));
            if ($plain === $main || $outer) {
                $section = self::AFTER_MAIN;
                $blank = false;
                if ($outer) {
                    // The outer location after the `{main}` line of a trace in a message.
                    $held[] = $index;
                    $bare[$index] = $main.(str_ends_with($line, "\r") ? "\r" : '');
                }

                continue;
            }
            $frame = str_starts_with($plain, '#'.$expected.' ') ? self::frameWithoutArguments($plain, strlen($expected) + 2) : null;
            if ($frame === null) {
                $dropped[] = $index;
                $clean = false;

                continue;
            }
            if (! str_ends_with($plain, ')')) {
                // The arguments may go on over the next lines and forge what follows.
                $clean = false;
            }
            $line = $frame.(str_ends_with($line, "\r") ? "\r" : '');
            $expected = (string) ((int) $expected + 1);
        }
        unset($line);
        foreach ([...$dropped, ...self::heldDropped($lines, $held, $bare)] as $index) {
            unset($lines[$index]);
        }

        return implode("\n", $lines);
    }

    /**
     * The held lines to remove. A held outer `{main}` line (`#<n> {main} in
     * <file>:<line>`) is not removed: it becomes its bare `#<n> {main}` line,
     * so its section still ends there and a second pass changes nothing.
     *
     * @param  array<int, string>  $lines
     * @param  list<int>  $held
     * @param  array<int, string>  $bare
     * @return list<int>
     */
    private static function heldDropped(array &$lines, array $held, array $bare): array
    {
        $dropped = [];
        foreach ($held as $index) {
            if (isset($bare[$index])) {
                $lines[$index] = $bare[$index];
            } else {
                $dropped[] = $index;
            }
        }

        return $dropped;
    }

    /** True for `<file>:<line>` with no space in the file, as PHP appends it to a message. */
    private static function isFileAndLine(string $text): bool
    {
        $colon = strrpos($text, ':');

        return $colon !== false && $colon > 0 && ! str_contains($text, ' ') && ctype_digit(substr($text, $colon + 1));
    }

    /** True when the line ends in ` in <file>:<line>`, as an exception header does. */
    private static function endsInLocation(string $line): bool
    {
        $in = strrpos($line, ' in ');
        $colon = strrpos($line, ':');

        return $in !== false && $colon !== false && $colon > $in + 4 && ctype_digit(substr($line, $colon + 1));
    }

    /** A frame line from its location on, cut before its arguments, or null when it is no frame. */
    private static function frameWithoutArguments(string $line, int $location): ?string
    {
        if (substr_compare($line, '[internal function]: ', $location, 21) === 0) {
            $callable = $location + 21;
        } else {
            $end = strpos($line, '): ', $location);
            $open = $end === false ? false : strrpos(substr($line, $location, $end - $location), '(');
            if ($end === false || $open === false || ! ctype_digit(substr($line, $location + $open + 1, $end - $location - $open - 1))) {
                return null;
            }
            $callable = $end + 3;
        }
        $arguments = $callable;
        $depth = 0;
        $length = strlen($line);
        while ($arguments < $length) {
            $character = $line[$arguments];
            if ($depth === 0 && $character === '(') {
                break;
            }
            if ($character === '{' && ($depth > 0 || substr_compare($line, '{closure:', $arguments, 9) === 0)) {
                $depth++;
            } elseif ($character === '}' && $depth > 0) {
                $depth--;
            }
            $arguments++;
        }
        if ($arguments >= $length) {
            // An unbalanced closure name: fail closed at the first parenthesis.
            $arguments = strpos($line, '(', $callable);
            if ($arguments === false) {
                return null;
            }
        }

        return substr($line, 0, $arguments).'()';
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
