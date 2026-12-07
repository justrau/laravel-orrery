// Tests of resources/js/support/queue-depth.js. `pnpm test` runs them with
// TZ=UTC and LANG=en_US.UTF-8.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {
    DEPTH_MAX_QUEUES,
    DEPTH_MINUTES,
    DEPTH_POLL_SECONDS,
    depthAnnounce,
    depthChart,
    depthColors,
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

// The first minute of a read at T + 30: the API's `from` is the minute of `to` less 59 minutes.
const FIRST = T - 59 * 60;

function entry(name, connection = 'database') {
    return {key: `${connection}:${name}`, label: name, row: {connection, name}};
}

/** A history answer as the API sends it at `to`, with `ready` per minute start. */
function answer(ready, {to = T + 30, retention = null} = {}) {
    return {
        from: Math.floor(to / 60) * 60 - 59 * 60,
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

// Rejects: a request per queue without a cap, a lost count of the queues left out, and the card order (which moves with the waits).
test('depthTargets keeps the first eight queues by connection and name, and counts the rest', () => {
    const entries = Array.from({length: 11}, (value, index) => entry(`q${String(index).padStart(2, '0')}`)).reverse();
    const {shown, more} = depthTargets(entries);

    assert.equal(shown.length, 8);
    assert.equal(more, 3);
    assert.deepEqual(shown[0], {key: 'database:q00', label: 'q00', connection: 'database', queue: 'q00'});
    assert.deepEqual(depthTargets([entry('b'), entry('a', 'redis'), entry('a')]).shown.map(target => target.key), ['database:a', 'database:b', 'redis:a']);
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
        buckets: [{at: T - 60, ready: 4, partial: false}],
    });
});

// Rejects: colours by position (a new queue repaints the others), and two queues of one colour while a colour is free.
test('depthColors gives each queue a stable colour from its key', () => {
    const keys = Array.from({length: 8}, (value, index) => `database:q${index}`);
    const colors = depthColors(keys);

    assert.equal(new Set(keys.map(key => colors[key])).size, 8);
    keys.forEach(key => assert.ok(colors[key] >= 1 && colors[key] <= 8));
    // A new queue keeps the colours of the others, also when it sorts first, unless two queues share a hash.
    assert.equal(depthColors(['database:emails'])['database:emails'], 4);
    assert.equal(depthColors(['database:alerts', 'database:emails'])['database:emails'], 4);
    assert.equal(depthColors(['database:emails', 'redis:zz-last'])['database:emails'], 4);
    // "default" hashes to 4 too: the second key takes the next free colour.
    assert.deepEqual(depthColors(['database:default', 'database:emails']), {'database:default': 4, 'database:emails': 5});
    assert.deepEqual(depthColors([]), {});
});

// Rejects: a gap drawn as 0, a line that crosses a gap, a minute behind the retention horizon shown as data, a scale per queue, and an empty first slot.
test('depthChart draws one line per queue on one scale and breaks it at unknown minutes', () => {
    const series = [
        {key: 'a', label: 'a', history: depthHistory(answer({[FIRST]: 2, [FIRST + 60]: 3, [FIRST + 180]: 40}))},
        {key: 'b', label: 'b', history: depthHistory(answer({[FIRST]: 5, [FIRST + 60]: 6}, {retention: FIRST + 60}))},
        {key: 'c', label: 'c', history: null},
    ];
    const chart = depthChart(series, {width: 600, height: 100});
    const colors = depthColors(['a', 'b', 'c']);

    // The read's own window: its first minute is slot 0, the current minute the last slot.
    assert.equal(chart.starts.length, 60);
    assert.equal(chart.starts[0], FIRST);
    assert.equal(chart.starts[59], T);
    assert.equal(chart.max, 60);
    assert.equal(chart.lines.length, 3);

    const [a, b, c] = chart.lines;

    // a: minutes 0 and 1, then a gap at minute 2, then minute 3 alone.
    assert.equal(a.color, colors.a);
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
    const chart = depthChart([
        {key: 'a', label: 'emails', history: depthHistory(answer({[FIRST]: 1204}))},
        {key: 'b', label: 'default', history: depthHistory(answer({}))},
    ], {width: 100, height: 50});
    const colors = depthColors(['a', 'b']);

    assert.deepEqual(depthTip(chart, 0, T), {
        time: '07:01 UTC',
        rows: [
            {key: 'a', label: 'emails', color: colors.a, value: '1,204 ready'},
            {key: 'b', label: 'default', color: colors.b, value: 'unknown'},
        ],
    });
    assert.equal(depthTip(chart, 99, T), null);
    assert.equal(depthTip(chart, null, T), null);
});

// Rejects: a silent keyboard move, and an unknown minute read out as 0.
test('depthAnnounce reads one minute out for a screen reader', () => {
    const chart = depthChart([
        {key: 'a', label: 'emails', history: depthHistory(answer({[FIRST]: 1204}))},
        {key: 'b', label: 'default', history: depthHistory(answer({}))},
    ], {width: 100, height: 50});

    assert.equal(depthAnnounce(depthTip(chart, 0, T)), '07:01 UTC: emails 1,204 ready, default unknown');
    assert.equal(depthAnnounce(null), '');
});

// Rejects: a failed read or a gap at the end shown as 0 ready, and a value of 40 minutes ago shown as the latest.
test('depthLegend gives each queue its value of the current or last full minute', () => {
    const series = [
        {key: 'a', label: 'emails', history: depthHistory(answer({[T - 60]: 3, [T]: 7}))},
        {key: 'b', label: 'default', history: null, error: 'HTTP 500'},
        {key: 'c', label: 'idle', history: depthHistory(answer({}))},
        {key: 'd', label: 'reports', history: depthHistory(answer({[T - 2400]: 4}))},
        {key: 'e', label: 'mail', history: depthHistory(answer({[T - 60]: 5}))},
    ];
    const chart = depthChart(series, {width: 100, height: 50});
    const colors = depthColors(['a', 'b', 'c', 'd', 'e']);

    assert.deepEqual(depthLegend(chart, series, T + 30), [
        {key: 'a', label: 'emails', color: colors.a, latest: '7 ready', title: 'emails: 7 ready in the latest minute'},
        {key: 'b', label: 'default', color: colors.b, latest: '—', title: 'default: could not be loaded (HTTP 500)'},
        {key: 'c', label: 'idle', color: colors.c, latest: '—', title: 'idle: no known minute in the past hour'},
        {key: 'd', label: 'reports', color: colors.d, latest: '—', title: 'reports: no count in the current or last full minute'},
        {key: 'e', label: 'mail', color: colors.e, latest: '5 ready', title: 'mail: 5 ready in the latest minute'},
    ]);
    // Two minutes later the newest value is too old.
    assert.equal(depthLegend(chart, series, T + 150)[0].latest, '—');
});

test('depthDescription sums up the chart for a screen reader', () => {
    const series = [
        {key: 'a', label: 'emails', history: depthHistory(answer({[T]: 3}))},
        {key: 'b', label: 'default', history: null},
        {key: 'c', label: 'reports', history: depthHistory(answer({[T - 2400]: 4}))},
    ];
    const chart = depthChart(series, {width: 100, height: 50});

    assert.equal(depthDescription(chart, series, 2, T + 30), 'Ready jobs per queue, past hour: emails 3 ready, default unknown, reports unknown; 2 more queues not drawn.');
    assert.equal(depthDescription(chart, series, 0, T + 30), 'Ready jobs per queue, past hour: emails 3 ready, default unknown, reports unknown.');
});

// Rejects: labels outside the window, and labels at uneven times.
test('depthTicks labels round times of the display zone inside the window', () => {
    const chart = depthChart([{key: 'a', label: 'a', history: depthHistory(answer({[FIRST]: 1}))}], {width: 100, height: 50});
    const ticks = depthTicks(chart, () => 0);

    assert.deepEqual(ticks.map(tick => tick.label), ['07:15', '07:30', '07:45', '08:00']);
    assert.equal(ticks[0].fraction, 14 / 60);
    assert.equal(ticks[3].fraction, 59 / 60);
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

    assert.equal(chart.lines[1].values[49], 2);
    assert.equal(chart.lines[1].values[54], null);
});
