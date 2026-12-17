<?php

namespace Justrau\Orrery\Http\Projection;

/**
 * A text during one pipeline of redaction steps (Redactor::pipeline()): the
 * current text, as each step prints it, and the bytes of the source text
 * that its REDACTED markers stand for.
 *
 * The current text is a list of segments: a copy of source bytes, or a
 * marker that stands for a source range. A step replaces spans of the
 * current text with REDACTED (replace()); a span that starts or ends inside
 * a marker covers that marker's whole source range. Each replace() reads the
 * segments once: linear in the segments and the spans. Steps only ever hide
 * more, so the hidden source ranges are those of every marker made.
 */
final class RedactedText
{
    private string $text;

    /** @var list<array{int, int, int, int, bool}> current start, current end, source start, source end, marker */
    private array $segments;

    /** @var list<array{int, int}> */
    private array $hidden = [];

    public function __construct(string $source)
    {
        $this->text = $source;
        $this->segments = $source === '' ? [] : [[0, strlen($source), 0, strlen($source), false]];
    }

    /**
     * Print $source with each range hidden: the ranges sorted and merged
     * (merged()), each one REDACTED.
     *
     * @param  list<array{int, int}>  $ranges
     */
    public static function render(string $source, array $ranges): string
    {
        $redacted = '';
        $cursor = 0;

        foreach (self::merged($ranges) as [$from, $to]) {
            $redacted .= substr($source, $cursor, $from - $cursor).Redactor::REDACTED;
            $cursor = $to;
        }

        return $redacted === '' ? $source : $redacted.substr($source, $cursor);
    }

    /**
     * The ranges sorted by start, and the ones that touch or overlap merged
     * into one; empty ones are dropped.
     *
     * @param  list<array{int, int}>  $ranges
     * @return list<array{int, int}>
     */
    public static function merged(array $ranges): array
    {
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];

        foreach ($ranges as [$from, $to]) {
            $last = count($merged) - 1;

            if ($last >= 0 && $from <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $to);
            } elseif ($to > $from) {
                $merged[] = [$from, $to];
            }
        }

        return $merged;
    }

    public function text(): string
    {
        return $this->text;
    }

    /**
     * The source ranges that the markers stand for.
     *
     * @return list<array{int, int}>
     */
    public function hidden(): array
    {
        return $this->hidden;
    }

    /**
     * Replace spans of the current text with REDACTED, as preg_replace()
     * prints them. Each span is [start, end] or [start, end, prefix]: a
     * prefix of the span's own length or less replaces its first bytes and
     * stays a copy of them (the `%3D` of an encoded pair), and REDACTED
     * replaces the rest. The spans are sorted and do not overlap.
     *
     * @param  list<array{0: int, 1: int, 2?: string}>  $spans
     */
    public function replace(array $spans): void
    {
        if ($spans === []) {
            return;
        }

        $text = '';
        $segments = [];
        $cursor = 0;
        $index = 0;

        foreach ($spans as $span) {
            [$from, $to] = $span;
            $prefix = $span[2] ?? '';
            $this->copy($cursor, $from, $index, $text, $segments);
            $start = $from + strlen($prefix);

            if ($prefix !== '') {
                $this->copy($from, $start, $index, $text, $segments, $prefix);
            }

            $source = [$this->sourceStart($start, $index), $to > $start ? $this->sourceEnd($to, $index) : $this->sourceStart($start, $index)];
            $segments[] = [strlen($text), strlen($text) + strlen(Redactor::REDACTED), $source[0], $source[1], true];
            $text .= Redactor::REDACTED;

            if ($source[1] > $source[0]) {
                $this->hidden[] = $source;
            }

            $cursor = $to;
        }

        $this->copy($cursor, strlen($this->text), $index, $text, $segments);
        $this->text = $text;
        $this->segments = $segments;
    }

    /**
     * Copy the current text from $from to $to into $text (or $bytes of the
     * same length in its place) and its segments into $segments, from
     * segment $index on; $index moves to the segment that holds $to.
     *
     * @param  list<array{int, int, int, int, bool}>  $segments
     */
    private function copy(int $from, int $to, int &$index, string &$text, array &$segments, ?string $bytes = null): void
    {
        $count = count($this->segments);

        while ($index < $count && $this->segments[$index][1] <= $from) {
            $index++;
        }

        for ($at = $index; $at < $count && $this->segments[$at][0] < $to; $at++) {
            [$start, $end, $sourceStart, $sourceEnd, $marker] = $this->segments[$at];
            $clipStart = max($from, $start);
            $clipEnd = min($to, $end);
            $offset = strlen($text) + $clipStart - $from;
            $segments[] = $marker
                ? [$offset, $offset + $clipEnd - $clipStart, $sourceStart, $sourceEnd, true]
                : [$offset, $offset + $clipEnd - $clipStart, $sourceStart + $clipStart - $start, $sourceStart + $clipEnd - $start, false];
        }

        $text .= $bytes ?? substr($this->text, $from, $to - $from);

        while ($index < $count && $this->segments[$index][1] <= $to) {
            $index++;
        }
    }

    /** The source offset of the current offset $at as the start of a span; a marker gives its source start. */
    private function sourceStart(int $at, int $index): int
    {
        $count = count($this->segments);

        while ($index < $count && $this->segments[$index][1] <= $at) {
            $index++;
        }

        if ($index === $count) {
            return $count === 0 ? 0 : $this->segments[$count - 1][3];
        }

        [$start, , $sourceStart, , $marker] = $this->segments[$index];

        return $marker ? $sourceStart : $sourceStart + max(0, $at - $start);
    }

    /** The source offset of the current offset $at as the end of a span; a marker gives its source end. */
    private function sourceEnd(int $at, int $index): int
    {
        $count = count($this->segments);

        while ($index < $count && $this->segments[$index][1] < $at) {
            $index++;
        }

        if ($index === $count) {
            return $count === 0 ? 0 : $this->segments[$count - 1][3];
        }

        [$start, , $sourceStart, $sourceEnd, $marker] = $this->segments[$index];

        return $marker ? $sourceEnd : $sourceStart + $at - $start;
    }
}
