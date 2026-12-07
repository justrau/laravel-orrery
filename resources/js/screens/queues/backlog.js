import {niceAxis} from '../../support/series.js';
import {readStored, writeStored} from '../../support/storage.js';
import {HISTORY_CONCURRENCY} from '../../support/history.js';
import {CARD_PAGE, findRow, normalizeWorkload, queueRequest} from './queues.js';

/**
 * The rules of the backlog section of the Queues screen: the time range
 * presets, the y scale, the card titles and the first reads. The rules of
 * the chart itself are in support/backlog-chart.js.
 */

/**
 * The time range presets, applied to every card. The history endpoint
 * serves 5..1440 minutes (`GET /api/queues/history`), and the samples are
 * kept `samples.retention_hours` (24 by default): a longer preset could only
 * show gaps.
 */
export const BACKLOG_RANGES = [
    {key: '15m', minutes: 15, label: '15 min', window: 'past 15 minutes'},
    {key: '1h', minutes: 60, label: '1 h', window: 'past hour'},
    {key: '6h', minutes: 360, label: '6 h', window: 'past 6 hours'},
    {key: '24h', minutes: 1440, label: '24 h', window: 'past 24 hours'},
];

export const DEFAULT_BACKLOG_RANGE = '1h';

/**
 * The y scale of the cards: one for all of them (the default, so the cards
 * compare), or one per queue (a small queue next to a large one is
 * readable). The axis label of each card names its top either way.
 */
export const BACKLOG_SCALES = [
    {key: 'shared', label: 'Shared scale'},
    {key: 'queue', label: 'Per queue'},
];

/** The stored keys of the viewer's choice (support/storage.js scopes them by the base path). */
export const BACKLOG_RANGE_KEY = 'orreryBacklogRange';
export const BACKLOG_SCALE_KEY = 'orreryBacklogScale';

/** The preset of a key, or the default preset for any other value. */
export function backlogRange(key) {
    return BACKLOG_RANGES.find(range => range.key === key) || BACKLOG_RANGES.find(range => range.key === DEFAULT_BACKLOG_RANGE);
}

/** The scale mode of a value: 'queue', else 'shared'. */
export function backlogScaleMode(value) {
    return BACKLOG_SCALES.some(scale => scale.key === value) ? value : 'shared';
}

/** "past hour", "past 6 hours": the window of a preset, for the subtitles. */
export function rangeLabel(key) {
    return backlogRange(key).window;
}

/** The viewer's stored range and scale ({range, scale}); the defaults when none is stored or the storage fails. */
export function readBacklogChoice(storage = undefined, basePath = undefined) {
    return {
        range: backlogRange(readStored(BACKLOG_RANGE_KEY, storage, basePath)).key,
        scale: backlogScaleMode(readStored(BACKLOG_SCALE_KEY, storage, basePath)),
    };
}

/** Stores the viewer's range and scale; false when the storage cannot be written. */
export function writeBacklogChoice(choice, storage = undefined, basePath = undefined) {
    const range = writeStored(BACKLOG_RANGE_KEY, backlogRange(choice && choice.range).key, storage, basePath);
    const scale = writeStored(BACKLOG_SCALE_KEY, backlogScaleMode(choice && choice.scale), storage, basePath);

    return range && scale;
}

/**
 * The poll interval of the cards for a preset, in seconds: a day's history
 * is 24 times the size of an hour's per queue, so it is read less often.
 */
export function backlogPollSeconds(key) {
    const minutes = backlogRange(key).minutes;

    if (minutes <= 60) return 30;

    return minutes <= 360 ? 60 : 120;
}

/**
 * The top of a card's y scale: a round number (series.js niceAxis()) over
 * the largest known value of every card (`shared`) or of the card `key`
 * only (`queue`). `slotsByKey` maps each card to its slots.
 */
export function backlogScale(mode, slotsByKey, key) {
    const keys = backlogScaleMode(mode) === 'queue' ? [key] : Object.keys(slotsByKey || {});
    let max = 0;

    keys.forEach(name => {
        ((slotsByKey || {})[name] || []).forEach(slot => {
            if (slot && typeof slot.value === 'number' && slot.value > max) max = slot.value;
        });
    });

    return niceAxis(max, 2).max;
}

/**
 * The title of a card: the queue name, and its connections as the sidebar
 * groups them ("database", "database, database_b"). Every card has both,
 * so no card reads "database:default" while another reads "long".
 */
export function cardTitle(row) {
    const connections = row && Array.isArray(row.connections) && row.connections.length ? row.connections : [row.connection];

    return {name: row.name, group: connections.join(', ')};
}

/** The markers read of the Queues screen: since the start of the range, with two minutes before it. */
export function backlogMarkersRequest(now, key) {
    return {url: '/api/markers', params: {since: Math.floor(now - backlogRange(key).minutes * 60 - 120)}, timeKeys: ['since']};
}

/**
 * The queues whose history is read: the cards on screen (the first
 * `cardLimit` rows) and the selected queue.
 */
export function historyRowsOf(rows, cardLimit, selected) {
    const shown = rows.slice(0, cardLimit);

    if (selected && !shown.some(row => row.key === selected.key)) shown.push(selected);

    return shown;
}

/**
 * The Queues screen's first reads, as it asks them when it mounts with the
 * shell's workload: the markers, the retention settings, and the histories
 * of the first HISTORY_CONCURRENCY cards (the reads that start at once; the
 * rest wait for a slot). None of the histories before the workload loaded.
 */
export function queuesFirstRequests(workload, params, key, now) {
    const requests = [backlogMarkersRequest(now, key), {url: '/api/settings/retention', params: {}}];

    if (!Array.isArray(workload)) return requests;

    const rows = normalizeWorkload(workload);
    const selected = params ? findRow(rows, params.connection, params.queue) : null;

    historyRowsOf(rows, CARD_PAGE, selected).slice(0, HISTORY_CONCURRENCY).forEach(row => {
        requests.push(queueRequest('history', row.connection, row.name, {minutes: backlogRange(key).minutes}));
    });

    return requests;
}
