<?php

namespace Justrau\Orrery\Http\Projection;

/**
 * A text during one pipeline of redaction steps (Redactor::pipeline()): the
 * current text, as each step prints it, and the bytes of the source text
 * that its REDACTED markers stand for.
 *
 * A range is one int, its start and end packed (range()), so a long list of
 * ranges stays small: 16 bytes each. The map from the current text to the
 * source holds only the markers, each a current range and the source range
 * it stands for, packed in a string (16 bytes each, as a list of ints would
 * take 32 and more while it grows). Between two markers, the text is a copy
 * of the source, shifted by the source end minus the current end of the
 * marker before it
 * (no shift before the first). A step replaces spans of the current text
 * with REDACTED (replace()); a span that starts or ends inside a marker
 * covers that marker's whole source range. Each replace() reads the markers
 * once: linear in the markers and the spans. Steps only ever hide more, so
 * the hidden source ranges are those of every marker made.
 */
final class RedactedText
{
    private string $text;

    /** Per marker 16 bytes: its current range and its source range (range()), each a machine int (pack('q')). */
    private string $markers = '';

    /** @var list<int> the source ranges of the markers made (range()) */
    private array $hidden = [];

    /** The number of markers in $markers. */
    private int $count = 0;

    /** The current and source range of the marker at $index (marker()). */
    private int $current = 0;

    private int $source = 0;

    /** The first marker that ends after the last offset that seek() passed. */
    private int $index = 0;

    /** The source offset minus the current offset of the text after the last marker that seek() passed. */
    private int $shift = 0;

    public function __construct(string $source)
    {
        $this->text = $source;
    }

    /** A range from $from to $to (exclusive) as one int. */
    public static function range(int $from, int $to): int
    {
        return ($from << 32) | $to;
    }

    /**
     * The start and end of a range (range()).
     *
     * @return array{int, int}
     */
    public static function bounds(int $range): array
    {
        return [$range >> 32, $range & 0xFFFFFFFF];
    }

    /**
     * Print $source with each range hidden: the ranges sorted and merged
     * (merged()), each one REDACTED.
     *
     * @param  list<int>  $ranges
     */
    public static function render(string $source, array $ranges): string
    {
        $redacted = '';
        $cursor = 0;

        foreach (self::merged($ranges) as $range) {
            $from = $range >> 32;
            $redacted .= substr($source, $cursor, $from - $cursor).Redactor::REDACTED;
            $cursor = $range & 0xFFFFFFFF;
        }

        return $redacted === '' ? $source : $redacted.substr($source, $cursor);
    }

    /**
     * The ranges sorted by start, and the ones that touch or overlap merged
     * into one; empty ones are dropped.
     *
     * @param  list<int>  $ranges
     * @return list<int>
     */
    public static function merged(array $ranges): array
    {
        sort($ranges);
        $merged = [];
        $open = [-1, -1];

        foreach ($ranges as $range) {
            self::add($range, $open, $merged);
        }

        if ($open[0] >= 0) {
            $merged[] = self::range($open[0], $open[1]);
        }

        return $merged;
    }

    /**
     * The union of two lists of ranges that are sorted and merged (merged()),
     * sorted and merged, in one pass.
     *
     * @param  list<int>  $a
     * @param  list<int>  $b
     * @return list<int>
     */
    public static function union(array $a, array $b): array
    {
        $merged = [];
        $open = [-1, -1];
        $i = 0;
        $j = 0;
        $countA = count($a);
        $countB = count($b);

        while ($i < $countA || $j < $countB) {
            self::add($j >= $countB || ($i < $countA && $a[$i] <= $b[$j]) ? $a[$i++] : $b[$j++], $open, $merged);
        }

        if ($open[0] >= 0) {
            $merged[] = self::range($open[0], $open[1]);
        }

        return $merged;
    }

    /**
     * Add a range, in order of start, to the open range ([-1, -1] for none):
     * one that touches or overlaps it makes it longer, an empty one that does
     * not is dropped, and any other closes it into $merged and opens.
     *
     * @param  array{int, int}  $open
     * @param  list<int>  $merged
     */
    private static function add(int $range, array &$open, array &$merged): void
    {
        $from = $range >> 32;
        $to = $range & 0xFFFFFFFF;

        if ($open[0] >= 0 && $from <= $open[1]) {
            $open[1] = max($open[1], $to);

            return;
        }

        if ($to <= $from) {
            return;
        }

        if ($open[0] >= 0) {
            $merged[] = self::range($open[0], $open[1]);
        }

        $open = [$from, $to];
    }

    public function text(): string
    {
        return $this->text;
    }

    /**
     * The source ranges that the markers stand for.
     *
     * @return list<int>
     */
    public function hidden(): array
    {
        return $this->hidden;
    }

    /**
     * The ranges as a string of machine ints (pack('q')), 8 bytes each: the
     * form replace() takes.
     *
     * @param  list<int>  $ranges
     */
    public static function packed(array $ranges): string
    {
        return $ranges === [] ? '' : pack('q*', ...$ranges);
    }

    /**
     * Replace spans of the current text with REDACTED, as preg_replace()
     * prints them. With $prefix, it replaces the first bytes of each span
     * and stays a copy of them (the `%3D` of an encoded pair), and REDACTED
     * replaces the rest. The spans (range(), packed: packed()) are sorted
     * and do not overlap.
     */
    public function replace(string $spans, string $prefix = ''): void
    {
        if ($spans === '') {
            return;
        }

        $text = '';
        $markers = '';
        $count = 0;
        $cursor = 0;
        $this->index = 0;
        $this->shift = 0;

        for ($offset = 0; $offset < strlen($spans); $offset += 8) {
            /** @var array{1: int} $read */
            $read = unpack('q', $spans, $offset);
            $span = $read[1];
            $from = $span >> 32;
            $to = $span & 0xFFFFFFFF;
            $this->copy($cursor, $from, $text, $markers, $count);
            $start = $from + strlen($prefix);

            if ($prefix !== '') {
                $this->copy($from, $start, $text, $markers, $count, $prefix);
            }

            $sourceStart = $this->sourceStart($start);
            $sourceEnd = $to > $start ? $this->sourceEnd($to) : $sourceStart;
            $markers .= pack('qq', self::range(strlen($text), strlen($text) + strlen(Redactor::REDACTED)), self::range($sourceStart, $sourceEnd));
            $count++;
            $text .= Redactor::REDACTED;

            if ($sourceEnd > $sourceStart) {
                $this->hide($sourceStart, $sourceEnd);
            }

            $cursor = $to;
        }

        $this->copy($cursor, strlen($this->text), $text, $markers, $count);
        $this->text = $text;
        $this->markers = $markers;
        $this->count = $count;
    }

    /**
     * Add a hidden source range; one that starts inside the last one, or
     * right at its end, makes that one longer, so a pattern that matches
     * nearly every byte keeps one range, not one per match.
     */
    private function hide(int $from, int $to): void
    {
        $last = array_pop($this->hidden);

        if ($last !== null && $from >= $last >> 32 && $from <= ($last & 0xFFFFFFFF)) {
            $this->hidden[] = self::range($last >> 32, max($last & 0xFFFFFFFF, $to));

            return;
        }

        if ($last !== null) {
            $this->hidden[] = $last;
        }

        $this->hidden[] = self::range($from, $to);
    }

    /**
     * Copy the current text from $from to $to into $text (or $bytes of the
     * same length in its place), and the markers it holds, cut to it, into
     * $markers. A cut marker keeps its whole source range.
     */
    private function copy(int $from, int $to, string &$text, string &$markers, int &$count, ?string $bytes = null): void
    {
        $this->seek($from);
        $delta = strlen($text) - $from;

        for ($at = $this->index; $at < $this->count && $this->marker($at) && ($this->current >> 32) < $to; $at++) {
            $start = max($from, $this->current >> 32);
            $end = min($to, $this->current & 0xFFFFFFFF);
            $markers .= pack('qq', self::range($start + $delta, $end + $delta), $this->source);
            $count++;
        }

        $text .= $bytes ?? substr($this->text, $from, $to - $from);
    }

    /** Read the marker at $at into $current and $source; true, so it can stand in a loop condition. */
    private function marker(int $at): bool
    {
        /** @var array{c: int, s: int} $marker */
        $marker = unpack('qc/qs', $this->markers, 16 * $at);
        $this->current = $marker['c'];
        $this->source = $marker['s'];

        return true;
    }

    /** Move past the markers that end at or before $at, and keep the shift of the text after the last one. */
    private function seek(int $at): void
    {
        while ($this->index < $this->count && $this->marker($this->index) && ($this->current & 0xFFFFFFFF) <= $at) {
            $this->shift = ($this->source & 0xFFFFFFFF) - ($this->current & 0xFFFFFFFF);
            $this->index++;
        }
    }

    /** The source offset of the current offset $at as the start of a span; inside a marker, its source start. */
    private function sourceStart(int $at): int
    {
        $this->seek($at);

        if ($this->index < $this->count && $this->marker($this->index) && ($this->current >> 32) <= $at) {
            return $this->source >> 32;
        }

        return $at + $this->shift;
    }

    /** The source offset of the current offset $at as the end of a span; inside a marker, its source end. */
    private function sourceEnd(int $at): int
    {
        $this->seek($at);

        if ($this->index < $this->count && $this->marker($this->index) && ($this->current >> 32) < $at) {
            return $this->source & 0xFFFFFFFF;
        }

        return $at + $this->shift;
    }
}
