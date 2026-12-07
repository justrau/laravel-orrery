// Tests of resources/js/support/queue-depth.js. `pnpm test` runs them with
// TZ=UTC and LANG=en_US.UTF-8.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {
    DEPTH_MAX_QUEUES,
    DEPTH_MINUTES,
    DEPTH_POLL_SECONDS,
    depthChart,
    depthDescription,
    depthErrorText,
    depthHistory,
    depthLegend,
    depthMoreText,
    depthRequest,
    depthTargets,
    depthTicks,
    depthTip,
} from '../../resources/js/support/queue-depth.js';

// 2027-01-15 08:00:00 UTC, a whole minute.
const T = 1800000000 - (1800000000 % 60);

function entry(name, connection = 'database') {
    return {key: `${connection}:${name}`, label: name, row: {connection, name}};
}

/** A history answer of the past hour that ends at `to`, with `ready` per minute start. */
function answer(ready, {to = T + 30, retention = null} = {}) {
    return {
        from: to - 3600,
        to,
        retention_from: retention,
        buckets: Object.entries(ready).map(([at, value]) => ({at: Number(at), ready: value})),
    };
}

test('the constants: eight queues, the past hour, a read every 30 s', () => {
    assert.equal(DEPTH_MAX_QUEUES, 8);
    assert.equal(DEPTH_MINUTES, 60);
    assert.equal(DEPTH_POLL_SECONDS, 30);
});

// Rejects: a request per queue without a cap, and a lost count of the queues left out.
test('depthTargets keeps the first eight queues and counts the rest', () => {
    const entries = Array.from({length: 11}, (value, index) => entry(`q${index}`));
    const {shown, more} = depthTargets(entries);

    assert.equal(shown.length, 8);
    assert.equal(more, 3);
    assert.deepEqual(shown[0], {key: 'database:q0', label: 'q0', connection: 'database', queue: 'q0'});
    assert.deepEqual(depthTargets(entries.slice(0, 2)).more, 0);
    assert.deepEqual(depthTargets(null), {shown: [], more: 0});
});

test('depthMoreText names the queues left out', () => {
    assert.equal(depthMoreText(0), null);
    assert.equal(depthMoreText(1), 'and 1 more queue');
    assert.equal(depthMoreText(1204), 'and 1,204 more queues');
});

test('depthRequest reads the past hour of one queue', () => {
    assert.deepEqual(depthRequest({connection: 'database', queue: 'emails'}), {
        url: '/api/queues/history',
        params: {connection: 'database', queue: 'emails', minutes: 60},
    });
});

// Rejects: a foreign answer read as an empty hour (unknown is never zero), and string numbers left as text.
test('depthHistory normalizes an answer, or null for another shape', () => {
    assert.equal(depthHistory(null), null);
    assert.equal(depthHistory({from: T - 3600, to: T}), null);
    assert.equal(depthHistory({from: T, to: T - 60, buckets: []}), null);
    assert.deepEqual(depthHistory({from: String(T - 3600), to: T, retention_from: null, buckets: [{at: String(T - 60), ready: '4'}, {at: null, ready: 1}]}), {
        from: T - 3600,
        to: T,
        retentionFrom: null,
        buckets: [{at: T - 60, ready: 4}],
    });
});

// Rejects: a gap drawn as 0, a line that crosses a gap, a minute behind the retention horizon shown as data, and a scale per queue.
test('depthChart draws one line per queue on one scale and breaks it at unknown minutes', () => {
    const first = T - 3600;
    const series = [
        {key: 'a', label: 'a', history: depthHistory(answer({[first]: 2, [first + 60]: 3, [first + 180]: 40}))},
        {key: 'b', label: 'b', history: depthHistory(answer({[first]: 5, [first + 60]: 6}, {retention: first + 60}))},
        {key: 'c', label: 'c', history: null},
    ];
    const chart = depthChart(series, {width: 610, height: 100});

    assert.equal(chart.starts.length, 61);
    assert.equal(chart.starts[0], first);
    assert.equal(chart.max, 60);
    assert.equal(chart.lines.length, 3);

    const [a, b, c] = chart.lines;

    // a: minutes 0 and 1, then a gap at minute 2, then minute 3 alone.
    assert.equal(a.index, 0);
    assert.deepEqual(a.paths, ['M5 96.7L15 95', 'M35 33.3h0.01']);
    assert.deepEqual(a.values.slice(0, 5), [2, 3, null, 40, null]);
    // b: minute 0 ends at the retention horizon, so it is unknown.
    assert.deepEqual(b.values.slice(0, 3), [null, 6, null]);
    assert.deepEqual(b.paths, ['M15 90h0.01']);
    // c: a failed first read draws nothing.
    assert.deepEqual(c.paths, []);
    assert.ok(c.values.every(value => value === null));
});

test('depthChart without a read history is empty', () => {
    assert.deepEqual(depthChart([{key: 'a', label: 'a', history: null}], {width: 100, height: 50}), {starts: [], max: 0, lines: []});
    assert.deepEqual(depthChart([], {width: 100, height: 50}), {starts: [], max: 0, lines: []});
});

// Rejects: an unknown minute shown as 0 in the tooltip.
test('depthTip names each queue at one minute, unknown when not read', () => {
    const first = T - 3600;
    const chart = depthChart([
        {key: 'a', label: 'emails', history: depthHistory(answer({[first]: 1204}))},
        {key: 'b', label: 'default', history: depthHistory(answer({}))},
    ], {width: 100, height: 50});

    assert.deepEqual(depthTip(chart, 0, T), {
        time: '07:00 UTC',
        rows: [
            {key: 'a', label: 'emails', index: 0, value: '1,204 ready'},
            {key: 'b', label: 'default', index: 1, value: 'unknown'},
        ],
    });
    assert.equal(depthTip(chart, 99, T), null);
    assert.equal(depthTip(chart, null, T), null);
});

// Rejects: a failed read or a gap at the end shown as 0 ready.
test('depthLegend gives each queue its latest known value', () => {
    const first = T - 3600;
    const series = [
        {key: 'a', label: 'emails', history: depthHistory(answer({[first]: 3, [first + 60]: 7}))},
        {key: 'b', label: 'default', history: null, error: 'HTTP 500'},
        {key: 'c', label: 'idle', history: depthHistory(answer({}))},
    ];
    const chart = depthChart(series, {width: 100, height: 50});

    assert.deepEqual(depthLegend(chart, series), [
        {key: 'a', label: 'emails', index: 0, latest: '7 ready', title: 'emails: 7 ready at the latest known minute'},
        {key: 'b', label: 'default', index: 1, latest: '—', title: 'default: could not be loaded (HTTP 500)'},
        {key: 'c', label: 'idle', index: 2, latest: '—', title: 'idle: no known minute in the past hour'},
    ]);
});

test('depthDescription sums up the chart for a screen reader', () => {
    const first = T - 3600;
    const series = [
        {key: 'a', label: 'emails', history: depthHistory(answer({[first]: 3}))},
        {key: 'b', label: 'default', history: null},
    ];
    const chart = depthChart(series, {width: 100, height: 50});

    assert.equal(depthDescription(chart, series, 2), 'Ready jobs per queue, past hour: emails 3 ready, default unknown; 2 more queues not drawn.');
    assert.equal(depthDescription(chart, series, 0), 'Ready jobs per queue, past hour: emails 3 ready, default unknown.');
});

// Rejects: labels outside the window, and labels at uneven times.
test('depthTicks labels round times of the display zone inside the window', () => {
    const first = T - 3600;
    const chart = depthChart([{key: 'a', label: 'a', history: depthHistory(answer({[first]: 1}))}], {width: 100, height: 50});
    const ticks = depthTicks(chart, () => 0);

    assert.deepEqual(ticks.map(tick => tick.label), ['07:00', '07:15', '07:30', '07:45', '08:00']);
    assert.equal(ticks[0].fraction, 0);
    assert.equal(ticks[4].fraction, 60 / 61);
    assert.deepEqual(depthTicks({starts: []}, () => 0), []);
});

// Rejects: a silent failed read, and "could not be loaded" for a queue that still shows its last read.
test('depthErrorText counts the failed reads', () => {
    const history = depthHistory(answer({}));

    assert.equal(depthErrorText([{key: 'a', history, error: null}]), null);
    assert.equal(depthErrorText([{key: 'a', history: null, error: 'HTTP 500'}]), 'The history of 1 queue could not be loaded (HTTP 500).');
    assert.equal(depthErrorText([{key: 'a', history, error: 'no response'}, {key: 'b', history: null, error: 'HTTP 500'}, {key: 'c', history, error: null}]),
        'The history of 2 of 3 queues could not be refreshed (no response). The lines show the last data read.');
});

// Rejects: a bucket after the end of an older read drawn as data on the window of a newer read.
test('depthChart leaves the minutes after an older read unknown', () => {
    const chart = depthChart([
        {key: 'a', label: 'a', history: depthHistory(answer({[T]: 1}))},
        {key: 'b', label: 'b', history: depthHistory(answer({[T - 600]: 2, [T - 300]: 9}, {to: T - 570}))},
    ], {width: 100, height: 50});

    assert.equal(chart.lines[1].values[50], 2);
    assert.equal(chart.lines[1].values[55], null);
});
