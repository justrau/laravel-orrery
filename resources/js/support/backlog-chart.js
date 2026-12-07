/**
 * The rules of BacklogChart (components/ui/BacklogChart.vue): the slots of a
 * history series with its gaps, the nearest point of the tooltip, the
 * tooltip and description texts, and the x-axis labels. Pure, so Node can
 * test them (tests/js/backlog-chart.test.js).
 *
 * A slot without a known minute is unknown: the chart draws a gap and the
 * tooltip says "unknown", never 0.
 */

import {axisTicks, slotStarts} from './series.js';
import {formatCount, formatDate, formatDayMinuteZoned, formatDayRangeZoned, formatHourMinute, nowSeconds} from './time.js';

/** The most slots one card draws: a day of minutes is drawn as 120 slots of 12 minutes. */
const MAX_SLOTS = 120;

/** The x-axis labels of a small card. */
const MAX_TICKS = 3;

/** The length of one slot for a window of `minutes`, in seconds: whole minutes, at most MAX_SLOTS slots. */
export function slotSecondsFor(minutes) {
    return Math.max(1, Math.ceil(minutes / MAX_SLOTS)) * 60;
}

/**
 * The slots of a history ({from, to, retentionFrom} and buckets {at,
 * ready}) at `slotSeconds`: `{index, at, end, value, minutes,
 * unknownMinutes}`. `value` is the largest known `ready` of the slot's
 * minutes in the window (the peak, so a spike is never averaged away), or
 * null when no minute is known. A minute is unknown without a bucket, with
 * a null `ready`, or when it ends at or before the retention horizon.
 */
export function backlogSlots(window, buckets, slotSeconds) {
    if (!window || !(slotSeconds > 0)) return [];

    const byStart = new Map((Array.isArray(buckets) ? buckets : []).filter(bucket => bucket && Number.isFinite(bucket.at)).map(bucket => [bucket.at, bucket]));
    const horizon = Number.isFinite(window.retentionFrom) ? window.retentionFrom : null;
    const firstMinute = Math.floor(window.from / 60) * 60;

    return slotStarts(window.from, window.to, slotSeconds).map((at, index) => {
        let value = null;
        let minutes = 0;
        let unknownMinutes = 0;

        for (let minute = at; minute < at + slotSeconds; minute += 60) {
            if (minute < firstMinute || minute >= window.to) continue;

            minutes++;

            const bucket = byStart.get(minute);
            const expired = horizon !== null && minute + 60 <= horizon;
            const ready = bucket && !expired && typeof bucket.ready === 'number' && Number.isFinite(bucket.ready) ? bucket.ready : null;

            if (ready === null) {
                unknownMinutes++;
            } else if (value === null || ready > value) {
                value = ready;
            }
        }

        return {index, at, end: at + slotSeconds, value, minutes, unknownMinutes};
    });
}

/** The runs of known slots: each is drawn as one line; a line never crosses an unknown slot. */
export function backlogSegments(slots) {
    const segments = [];
    let current = null;

    (slots || []).forEach(slot => {
        if (slot.value === null) {
            current = null;

            return;
        }

        if (!current) {
            current = [];
            segments.push(current);
        }

        current.push(slot);
    });

    return segments;
}

/** The runs of unknown slots: `{from, to}` (slot indexes) and `{first, end}` (their times). */
export function backlogGaps(slots) {
    const gaps = [];
    let current = null;

    (slots || []).forEach(slot => {
        if (slot.value !== null) {
            current = null;

            return;
        }

        if (current) {
            current.to = slot.index;
            current.end = slot.end;
        } else {
            current = {from: slot.index, to: slot.index, first: slot.at, end: slot.end};
            gaps.push(current);
        }
    });

    return gaps;
}

/** The known slots with unknown minutes: their value is the peak of the known ones, so "at least". */
export function partialSlots(slots) {
    return (slots || []).filter(slot => slot.value !== null && slot.unknownMinutes > 0);
}

/**
 * The accessible description of a chart: the label, the latest known
 * value (a peak "up to" in a wide slot) with its time, the gaps, the partly
 * unknown periods, and the marker titles.
 */
export function backlogDescription(label, slots, markerTitles = [], now = nowSeconds()) {
    const known = (slots || []).filter(slot => slot.value !== null);
    const latest = known.length ? known[known.length - 1] : null;
    const gaps = backlogGaps(slots).length;
    const partial = partialSlots(slots).length;
    const parts = [label];

    if (latest) {
        const bound = latest.minutes > 1 ? (latest.unknownMinutes > 0 ? 'up to at least ' : 'up to ') : '';

        parts.push(`${bound}${formatCount(latest.value)} at ${slotTime(latest, now)}`);
    } else {
        parts.push('no data');
    }

    if (gaps) parts.push(`${gaps} ${gaps === 1 ? 'gap' : 'gaps'} without data`);
    if (partial) parts.push(`${partial} ${partial === 1 ? 'period' : 'periods'} partly without data (values are at least)`);

    return `${[...parts, ...markerTitles].join(', ')}.`;
}

/** The index of the slot at `fraction` (0..1) of the chart's width, or null without slots. */
export function nearestSlot(slots, fraction) {
    if (!Array.isArray(slots) || slots.length === 0) return null;

    const index = Math.floor((Number.isFinite(fraction) ? fraction : 0) * slots.length);

    return Math.min(slots.length - 1, Math.max(0, index));
}

/**
 * The slot that a key moves the tooltip to: Left and Right one slot (from
 * no point: the newest), Home the first, End the last; undefined for any
 * other key (the chart leaves it to the card) or without slots.
 */
export function stepSlot(index, key, count) {
    if (!(count > 0)) return undefined;

    const last = count - 1;
    const current = index === null || index === undefined ? null : Math.min(last, Math.max(0, index));

    switch (key) {
        case 'ArrowLeft':
            return current === null ? last : Math.max(0, current - 1);
        case 'ArrowRight':
            return current === null ? last : Math.min(last, current + 1);
        case 'Home':
            return 0;
        case 'End':
            return last;
        default:
            return undefined;
    }
}

/**
 * The time of a slot in the display zone, with its date when it is not of
 * `now`'s day (the 6 h and 24 h views reach the day before).
 */
export function slotTime(slot, now = nowSeconds()) {
    return slot.minutes > 1 ? formatDayRangeZoned(slot.at, slot.end, now) : formatDayMinuteZoned(slot.at, now);
}

/**
 * The tooltip of a slot: `{value, time, note}`. A one-minute slot gives
 * its value ("12 ready"); a wider slot its peak ("up to 12 ready"), and
 * "at least" when some of its minutes are unknown. An unknown slot says
 * "unknown", never 0.
 */
export function slotTip(slot, now = nowSeconds()) {
    const wide = slot.minutes > 1;
    const time = slotTime(slot, now);

    if (slot.value === null) {
        return {value: 'unknown', time, note: wide ? 'no data in this period' : 'no data for this minute'};
    }

    if (!wide) return {value: `${formatCount(slot.value)} ready`, time, note: null};

    if (slot.unknownMinutes > 0) {
        return {value: `up to at least ${formatCount(slot.value)} ready`, time, note: `${slot.unknownMinutes} of ${slot.minutes} minutes without data`};
    }

    return {value: `up to ${formatCount(slot.value)} ready`, time, note: null};
}

/**
 * The x-axis labels of a card: at most MAX_TICKS round times of the
 * display zone inside the window (series.js axisTicks(), thinned to every
 * nth), each `{at, fraction, label}`: `fraction` of the width from the left,
 * and the date ("11-12") instead of the time on a midnight label.
 * `offsetOf(epoch)` is the zone's offset (time.js zoneOffset()).
 */
export function backlogTicks(starts, slotSeconds, offsetOf) {
    if (!Array.isArray(starts) || starts.length === 0) return [];

    const span = starts.length * slotSeconds;
    let ticks = axisTicks(starts, slotSeconds, offsetOf).ticks;

    if (ticks.length > MAX_TICKS) {
        const every = Math.ceil(ticks.length / MAX_TICKS);

        ticks = ticks.filter((tick, index) => index % every === 0);
    }

    return ticks.map(tick => ({
        at: tick.at,
        fraction: (tick.at - starts[0]) / span,
        label: tick.date ? formatDate(tick.at).slice(5) : formatHourMinute(tick.at),
    }));
}
