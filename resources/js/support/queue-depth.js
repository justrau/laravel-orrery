/**
 * The rules of QueueDepthChart (components/ui/QueueDepthChart.vue): the
 * ready jobs of several queues over the past hour as lines on one scale,
 * from `GET /api/queues/history` per queue (the read of the Queues
 * screen's backlog cards). Pure, so Node can test them
 * (tests/js/queue-depth.test.js).
 *
 * A minute without a known `ready` (no bucket, a null value, behind the
 * retention horizon, outside the read window, or a failed read) is
 * unknown: the line breaks there, and the tooltip and the legend say
 * "unknown" or "—", never 0.
 */

import {historyBuckets, historyWindow} from './history.js';
import {axisTicks, niceAxis, slotStarts} from './series.js';
import {formatCount, formatDayMinuteZoned, formatHourMinute, nowSeconds} from './time.js';

/** The most queues the chart draws: one history read each, so a large install does not fire dozens per refresh. */
export const DEPTH_MAX_QUEUES = 8;

/** The window of the chart, in minutes. */
export const DEPTH_MINUTES = 60;

/** The Overview reads the histories every this many seconds (as the Queues screen reads an hour), on its own 10 s polls. */
export const DEPTH_POLL_SECONDS = 30;

/** The colours of the series tokens (`--color-series-1` to `-8`). */
const COLORS = 8;

function byteOrder(a, b) {
    if (a === b) return 0;

    return a < b ? -1 : 1;
}

/**
 * The chart's queues: the first DEPTH_MAX_QUEUES entries (`{key, label,
 * row}`) by connection, then name (byte order, so the set does not move
 * with the waits), and how many are left out.
 */
export function depthTargets(entries) {
    const list = Array.isArray(entries) ? entries.filter(entry => entry && entry.row && typeof entry.row.name === 'string') : [];

    list.sort((a, b) => byteOrder(String(a.row.connection), String(b.row.connection)) || byteOrder(a.row.name, b.row.name));

    return {
        shown: list.slice(0, DEPTH_MAX_QUEUES).map(entry => ({key: entry.key, label: entry.label, connection: entry.row.connection, queue: entry.row.name})),
        more: Math.max(0, list.length - DEPTH_MAX_QUEUES),
    };
}

/** "and 3 more queues", or null when every queue is drawn. */
export function depthMoreText(more) {
    if (!(more > 0)) return null;

    return `and ${formatCount(more)} more ${more === 1 ? 'queue' : 'queues'}`;
}

/** The history read of one queue over the chart's window. */
export function depthRequest(target) {
    return {url: '/api/queues/history', params: {connection: target.connection, queue: target.queue, minutes: DEPTH_MINUTES}};
}

/**
 * A history answer, normalized with the Queues screen's parsers
 * (history.js historyWindow(), historyBuckets()): `{from, to,
 * retentionFrom, buckets: [{at, ready, partial}]}`, or null for another
 * shape.
 */
export function depthHistory(data) {
    const window = historyWindow(data);

    if (!window || !Array.isArray(data.buckets)) return null;

    return {...window, buckets: historyBuckets(data)};
}

function hash(text) {
    // FNV-1a, 32 bit.
    let value = 0x811c9dc5;

    for (let index = 0; index < text.length; index++) {
        value ^= text.charCodeAt(index);
        value = Math.imul(value, 0x01000193) >>> 0;
    }

    return value;
}

/**
 * The colour (1 to 8, the series tokens) of each queue key: the one its
 * key hashes to, so a queue keeps its colour when another queue comes or
 * goes, unless two queues share a hash; a key whose colour an earlier key
 * took takes the next free one.
 */
export function depthColors(keys) {
    const colors = {};
    const taken = new Set();

    (Array.isArray(keys) ? keys : []).forEach(key => {
        let color = hash(String(key)) % COLORS;

        for (let step = 0; step < COLORS && taken.has(color); step++) color = (color + 1) % COLORS;

        taken.add(color);
        colors[key] = color + 1;
    });

    return colors;
}

function minuteValues(history, starts) {
    if (!history) return starts.map(() => null);

    const byStart = new Map(history.buckets.map(bucket => [bucket.at, bucket.ready]));
    const firstMinute = Math.floor(history.from / 60) * 60;
    const horizon = history.retentionFrom;

    return starts.map(minute => {
        if (minute < firstMinute || minute >= history.to) return null;
        if (horizon !== null && minute + 60 <= horizon) return null;

        const ready = byStart.get(minute);

        return typeof ready === 'number' && Number.isFinite(ready) ? ready : null;
    });
}

function coordinate(value) {
    return String(Math.round(value * 10) / 10);
}

function paths(values, step, height, max) {
    const runs = [];
    let current = null;

    values.forEach((value, index) => {
        if (value === null) {
            current = null;

            return;
        }

        const point = `${coordinate((index + 0.5) * step)} ${coordinate(height - (value / max) * height)}`;

        if (current) {
            current.push(point);
        } else {
            current = [point];
            runs.push(current);
        }
    });

    // A lone known minute is a dot: a short stroke with a round cap.
    return runs.map(run => (run.length === 1 ? `M${run[0]}h0.01` : `M${run.join('L')}`));
}

/**
 * The chart of the series (`[{key, label, history}]`, `history` from
 * depthHistory() or null) in a box of `width` × `height`: the minute
 * starts of the newest read's window (from its first minute to its `to`,
 * as the Queues screen draws it), the top of the shared y scale, and per
 * queue its colour (depthColors()), minute values and SVG paths (one per
 * run of known minutes). Empty while no history is read.
 */
export function depthChart(series, {width, height}) {
    const list = Array.isArray(series) ? series : [];
    const read = list.map(entry => entry.history).filter(Boolean);

    if (!read.length) return {starts: [], max: 0, lines: []};

    const newest = read.reduce((best, history) => (history.to > best.to ? history : best));
    const starts = slotStarts(newest.from, newest.to, 60);
    const colors = depthColors(list.map(entry => entry.key));
    const values = list.map(entry => minuteValues(entry.history, starts));
    const peak = Math.max(0, ...values.flat().filter(value => value !== null));
    const max = niceAxis(peak, 3).max;
    const step = width / starts.length;

    return {
        starts,
        max,
        lines: list.map((entry, index) => ({
            key: entry.key,
            label: entry.label,
            color: colors[entry.key],
            values: values[index],
            paths: paths(values[index], step, height, max),
        })),
    };
}

/**
 * The x-axis labels: the round times of the display zone inside the window
 * (series.js axisTicks()), each `{at, fraction, label}` with `fraction` of
 * the width from the left. `offsetOf(epoch)` is the zone's offset
 * (time.js zoneOffset()).
 */
export function depthTicks(chart, offsetOf) {
    const starts = chart && Array.isArray(chart.starts) ? chart.starts : [];

    if (!starts.length) return [];

    const span = starts.length * 60;

    return axisTicks(starts, 60, offsetOf).ticks.map(tick => ({
        at: tick.at,
        fraction: (tick.at - starts[0]) / span,
        label: formatHourMinute(tick.at),
    }));
}

function readyText(value) {
    return value === null ? 'unknown' : `${formatCount(value)} ready`;
}

/** The value of the current or the last full minute (newest first), else null: an older value is not "latest". */
function latest(line, starts, now) {
    if (!line) return null;

    const oldest = Math.floor(now / 60) * 60 - 60;

    for (let index = starts.length - 1; index >= 0 && starts[index] >= oldest; index--) {
        if (line.values[index] !== null) return line.values[index];
    }

    return null;
}

/** The tooltip of one minute: its time and each queue's ready jobs, "unknown" when not known; null outside the chart. */
export function depthTip(chart, index, now = nowSeconds()) {
    if (!chart || !Number.isInteger(index) || index < 0 || index >= chart.starts.length) return null;

    return {
        time: formatDayMinuteZoned(chart.starts[index], now),
        rows: chart.lines.map(line => ({key: line.key, label: line.label, color: line.color, value: readyText(line.values[index])})),
    };
}

/** The live announcement of a tooltip (the keyboard moves): "07:01 UTC: emails 3 ready, default unknown"; '' without one. */
export function depthAnnounce(tip) {
    if (!tip) return '';

    return `${tip.time}: ${tip.rows.map(row => `${row.label} ${row.value}`).join(', ')}`;
}

/**
 * The legend: each queue with its value of the current or the last full
 * minute at `now`, or "—" with the reason in the title.
 */
export function depthLegend(chart, series, now = nowSeconds()) {
    const lines = chart && Array.isArray(chart.lines) ? chart.lines : [];
    const starts = chart && Array.isArray(chart.starts) ? chart.starts : [];
    const colors = depthColors((Array.isArray(series) ? series : []).map(entry => entry.key));

    return (Array.isArray(series) ? series : []).map((entry, index) => {
        const line = lines[index];
        const value = latest(line, starts, now);
        let title;

        if (value !== null) {
            title = `${entry.label}: ${readyText(value)} in the latest minute`;
        } else if (!entry.history && entry.error) {
            title = `${entry.label}: could not be loaded (${entry.error})`;
        } else if (!entry.history) {
            title = `${entry.label}: loading`;
        } else if (line && line.values.some(known => known !== null)) {
            title = `${entry.label}: no count in the current or last full minute`;
        } else {
            title = `${entry.label}: no known minute in the past hour`;
        }

        return {key: entry.key, label: entry.label, color: colors[entry.key], latest: value === null ? '—' : readyText(value), title};
    });
}

/**
 * The error line of the chart, or null: how many history reads failed,
 * "loaded" while none of them has an earlier read, else "refreshed" (the
 * lines keep the last data read), with the first failure ("HTTP 500").
 */
export function depthErrorText(series) {
    const list = Array.isArray(series) ? series : [];
    const failed = list.filter(entry => entry && entry.error);

    if (!failed.length) return null;

    const count = failed.length === list.length
        ? `${formatCount(failed.length)} ${failed.length === 1 ? 'queue' : 'queues'}`
        : `${formatCount(failed.length)} of ${formatCount(list.length)} queues`;
    const refreshed = failed.some(entry => entry.history);

    return refreshed
        ? `The history of ${count} could not be refreshed (${failed[0].error}). The lines show the last data read.`
        : `The history of ${count} could not be loaded (${failed[0].error}).`;
}

/** The accessible description: each queue's value of the current or last full minute (as the legend), and the queues left out. */
export function depthDescription(chart, series, more, now = nowSeconds()) {
    const lines = chart && Array.isArray(chart.lines) ? chart.lines : [];
    const starts = chart && Array.isArray(chart.starts) ? chart.starts : [];
    const parts = (Array.isArray(series) ? series : []).map((entry, index) => `${entry.label} ${readyText(latest(lines[index], starts, now))}`);
    const rest = more > 0 ? `; ${formatCount(more)} more ${more === 1 ? 'queue' : 'queues'} not drawn` : '';

    return `Ready jobs per queue, past hour: ${parts.join(', ')}${rest}.`;
}
