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

import {axisTicks, niceAxis, slotStarts} from './series.js';
import {formatCount, formatDayMinuteZoned, formatHourMinute, nowSeconds, toSeconds} from './time.js';

/** The most queues the chart draws: one history read each, so a large install does not fire dozens per refresh. */
export const DEPTH_MAX_QUEUES = 8;

/** The window of the chart, in minutes. */
export const DEPTH_MINUTES = 60;

/** The Overview reads the histories every this many seconds (as the Queues screen reads an hour), on its own 10 s polls. */
export const DEPTH_POLL_SECONDS = 30;

/** The chart's queues: the first DEPTH_MAX_QUEUES entries (`{key, label, row}`), and how many are left out. */
export function depthTargets(entries) {
    const list = Array.isArray(entries) ? entries.filter(entry => entry && entry.row && typeof entry.row.name === 'string') : [];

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

/** A history answer, normalized: `{from, to, retentionFrom, buckets: [{at, ready}]}`, or null for another shape. */
export function depthHistory(data) {
    if (!data || typeof data !== 'object' || !Array.isArray(data.buckets)) return null;

    const from = toSeconds(data.from);
    const to = toSeconds(data.to);

    if (from === null || to === null || to <= from) return null;

    return {
        from,
        to,
        retentionFrom: toSeconds(data.retention_from),
        buckets: data.buckets
            .map(bucket => ({at: toSeconds(bucket && bucket.at), ready: toSeconds(bucket && bucket.ready)}))
            .filter(bucket => bucket.at !== null),
    };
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
 * starts of the window that ends at the newest read, the top of the
 * shared y scale, and per queue its minute values and SVG paths (one per
 * run of known minutes). Empty while no history is read.
 */
export function depthChart(series, {width, height}) {
    const list = Array.isArray(series) ? series : [];
    const read = list.map(entry => entry.history).filter(Boolean);

    if (!read.length) return {starts: [], max: 0, lines: []};

    const to = Math.max(...read.map(history => history.to));
    const starts = slotStarts(to - DEPTH_MINUTES * 60, to, 60);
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
            index,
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

function latest(values) {
    for (let index = values.length - 1; index >= 0; index--) {
        if (values[index] !== null) return values[index];
    }

    return null;
}

/** The tooltip of one minute: its time and each queue's ready jobs, "unknown" when not known; null outside the chart. */
export function depthTip(chart, index, now = nowSeconds()) {
    if (!chart || !Number.isInteger(index) || index < 0 || index >= chart.starts.length) return null;

    return {
        time: formatDayMinuteZoned(chart.starts[index], now),
        rows: chart.lines.map(line => ({key: line.key, label: line.label, index: line.index, value: readyText(line.values[index])})),
    };
}

/** The legend: each queue with its latest known value, or "—" with the reason in the title. */
export function depthLegend(chart, series) {
    const lines = chart && Array.isArray(chart.lines) ? chart.lines : [];

    return (Array.isArray(series) ? series : []).map((entry, index) => {
        const line = lines[index];
        const value = line ? latest(line.values) : null;
        let title;

        if (value !== null) {
            title = `${entry.label}: ${readyText(value)} at the latest known minute`;
        } else if (!entry.history && entry.error) {
            title = `${entry.label}: could not be loaded (${entry.error})`;
        } else if (!entry.history) {
            title = `${entry.label}: loading`;
        } else {
            title = `${entry.label}: no known minute in the past hour`;
        }

        return {key: entry.key, label: entry.label, index, latest: value === null ? '—' : readyText(value), title};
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

/** The accessible description: each queue's latest known value, and the queues left out. */
export function depthDescription(chart, series, more) {
    const lines = chart && Array.isArray(chart.lines) ? chart.lines : [];
    const parts = (Array.isArray(series) ? series : []).map((entry, index) => `${entry.label} ${readyText(lines[index] ? latest(lines[index].values) : null)}`);
    const rest = more > 0 ? `; ${formatCount(more)} more ${more === 1 ? 'queue' : 'queues'} not drawn` : '';

    return `Ready jobs per queue, past hour: ${parts.join(', ')}${rest}.`;
}
