<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Projection;

use Justrau\Orrery\Http\Projection\RedactedText;
use Justrau\Orrery\Tests\TestCase;

/**
 * The text of one pipeline of redaction steps: what each step prints, and the source bytes its markers hide.
 */
final class RedactedTextTest extends TestCase
{
    /**
     * Rejects: a span that starts inside a marker and hides only from that point of the source (the marker's
     * start is lost); a span that ends inside a marker and hides only up to that marker's start; a text after a
     * marker mapped without its shift; a marker cut by a span that loses its source range; a prefix that is not
     * printed, or not mapped to its own source bytes.
     * Also: a hidden range that starts inside the last one, or at its end, not merged into it.
     * Still passes: a text that merges more of its hidden ranges.
     */
    public function test_spans_map_back_to_the_source(): void
    {
        $text = new RedactedText('abcdefghij');
        $text->replace(self::spans([2, 5]));
        self::assertSame('ab[redacted]fghij', $text->text());
        self::assertSame([[2, 5]], self::bounds($text->hidden()));

        // From inside the marker to `g`: the whole marker, and `fg`; it starts inside the last hidden range, so it
        // makes that one longer.
        $text->replace(self::spans([5, 14]));
        self::assertSame('ab[re[redacted]hij', $text->text());
        self::assertSame([[2, 7]], self::bounds($text->hidden()));

        // After two markers: `i` is source byte 8.
        $text->replace(self::spans([16, 17]));
        self::assertSame('ab[re[redacted]h[redacted]j', $text->text());
        self::assertSame([[2, 7], [8, 9]], self::bounds($text->hidden()));

        $other = new RedactedText('abcdefghij');
        $other->replace(self::spans([2, 5]));
        // From `a` to inside the marker: `ab` and the whole marker.
        $other->replace(self::spans([0, 4]));
        self::assertSame('[redacted]edacted]fghij', $other->text());
        self::assertSame([[2, 5], [0, 5]], self::bounds($other->hidden()));
        // Into the rest of the cut marker (`edacted]`, now at 10 to 18): it still stands for source 2 to 5.
        $other->replace(self::spans([12, 20]));
        self::assertSame('[redacted]ed[redacted]hij', $other->text());
        self::assertSame([[2, 5], [0, 7]], self::bounds($other->hidden()));

        // A range that starts at the last one's end joins it; one that ends inside it leaves it as it is.
        $touching = new RedactedText('abcd');
        $touching->replace(self::spans([0, 1], [1, 2]));
        self::assertSame([[0, 2]], self::bounds($touching->hidden()));
        $touching->replace(self::spans([0, 3]));
        self::assertSame([[0, 2]], self::bounds($touching->hidden()));

        $encoded = new RedactedText('a%3dsecret b');
        $encoded->replace(self::spans([1, 10]), '%3D');
        self::assertSame('a%3D[redacted] b', $encoded->text());
        self::assertSame([[4, 10]], self::bounds($encoded->hidden()));
    }

    /**
     * Rejects: a render that does not merge touching or overlapping ranges, or that keeps an empty one; and a
     * union that drops or cuts a range of either list.
     */
    public function test_render_and_union_merge_the_ranges(): void
    {
        $ranges = [RedactedText::range(4, 7), RedactedText::range(1, 3), RedactedText::range(3, 5), RedactedText::range(6, 6)];
        self::assertSame('a[redacted]h', RedactedText::render('abcdefgh', $ranges));
        self::assertSame('abc', RedactedText::render('abc', [RedactedText::range(1, 1)]));

        $union = RedactedText::union(
            [RedactedText::range(0, 2), RedactedText::range(6, 9)],
            [RedactedText::range(1, 4), RedactedText::range(10, 12)],
        );
        self::assertSame([[0, 4], [6, 9], [10, 12]], self::bounds($union));
    }

    /** @param  array{int, int}  ...$spans */
    private static function spans(array ...$spans): string
    {
        return RedactedText::packed(array_values(array_map(static fn (array $span): int => RedactedText::range($span[0], $span[1]), $spans)));
    }

    /**
     * @param  list<int>  $ranges
     * @return list<array{int, int}>
     */
    private static function bounds(array $ranges): array
    {
        return array_map(RedactedText::bounds(...), $ranges);
    }
}
