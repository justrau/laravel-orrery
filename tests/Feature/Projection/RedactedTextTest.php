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
     * start is lost); a span that ends inside a marker and hides only up to that marker's start; a prefix that
     * is not printed, or not mapped to its own source bytes.
     * Still passes: a text that merges two markers that touch into one hidden range in hidden().
     */
    public function test_spans_map_back_to_the_source(): void
    {
        $text = new RedactedText('abcdefghij');
        $text->replace([[2, 5]]);
        self::assertSame('ab[redacted]fghij', $text->text());
        self::assertSame([[2, 5]], $text->hidden());

        // From inside the marker to `g`: the whole marker, and `fg`.
        $text->replace([[5, 14]]);
        self::assertSame('ab[re[redacted]hij', $text->text());
        self::assertSame([[2, 5], [2, 7]], $text->hidden());

        $other = new RedactedText('abcdefghij');
        $other->replace([[2, 5]]);
        // From `a` to inside the marker: `ab` and the whole marker.
        $other->replace([[0, 4]]);
        self::assertSame('[redacted]edacted]fghij', $other->text());
        self::assertSame([[2, 5], [0, 5]], $other->hidden());

        $encoded = new RedactedText('a%3dsecret b');
        $encoded->replace([[1, 10, '%3D']]);
        self::assertSame('a%3D[redacted] b', $encoded->text());
        self::assertSame([[4, 10]], $encoded->hidden());
    }

    /**
     * Rejects: a render that does not merge touching or overlapping ranges, or that keeps an empty one.
     */
    public function test_render_merges_the_ranges(): void
    {
        self::assertSame('a[redacted]h', RedactedText::render('abcdefgh', [[4, 7], [1, 3], [3, 5], [6, 6]]));
        self::assertSame('abc', RedactedText::render('abc', [[1, 1]]));
    }
}
