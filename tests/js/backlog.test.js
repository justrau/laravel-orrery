// Tests of resources/js/screens/queues/backlog.js: the rules of the backlog
// charts of the Queues screen. `pnpm test` runs in UTC.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {
    BACKLOG_RANGE_KEY,
    BACKLOG_RANGES,
    BACKLOG_SCALE_KEY,
    BACKLOG_SCALES,
    backlogMarkersRequest,
    backlogPollSeconds,
    backlogRange,
    backlogScale,
    backlogScaleMode,
    cardTitle,
    DEFAULT_BACKLOG_RANGE,
    historyRowsOf,
    queuesFirstRequests,
    rangeLabel,
    readBacklogChoice,
    writeBacklogChoice,
} from '../../resources/js/screens/queues/backlog.js';

const T = 1_800_000_000; // a minute boundary (divisible by 60, 180 and 720)

/** A fake Storage. */
function memory(entries = {}) {
    const map = new Map(Object.entries(entries));

    return {
        getItem: key => (map.has(key) ? map.get(key) : null),
        setItem: (key, value) => map.set(key, String(value)),
        removeItem: key => map.delete(key),
        map,
    };
}

const throwing = {
    getItem() {
        throw new Error('SecurityError');
    },
    setItem() {
        throw new Error('QuotaExceededError');
    },
};

// Rejects: a preset beyond what the history endpoint serves (1440 minutes, the default samples.retention_hours),
// presets out of order, or a default that is not a preset.
// Still passes: presets with other labels.
test('the range presets fit the history endpoint and the default is one of them', () => {
    assert.deepEqual(BACKLOG_RANGES.map(range => range.minutes), [15, 60, 360, 1440]);
    assert.ok(BACKLOG_RANGES.every(range => range.minutes >= 5 && range.minutes <= 1440));
    assert.equal(backlogRange(DEFAULT_BACKLOG_RANGE).key, '1h');
    assert.deepEqual(BACKLOG_SCALES.map(scale => scale.key), ['shared', 'queue']);
});

// Rejects: a stored value that is not a preset used as one (an old or edited value would send minutes=undefined),
// or a scale mode other than the two.
// Still passes: a rule that accepts the key in another case (keys are lower case).
test('backlogRange and backlogScaleMode fall back to the defaults', () => {
    assert.equal(backlogRange('6h').minutes, 360);
    assert.equal(backlogRange('7d').key, '1h');
    assert.equal(backlogRange(null).key, '1h');
    assert.equal(backlogScaleMode('queue'), 'queue');
    assert.equal(backlogScaleMode('log'), 'shared');
    assert.equal(backlogScaleMode(undefined), 'shared');
});

// Rejects: a read or write that throws when the storage throws (a private window), or a key that is not
// scoped by the base path (support/storage.js).
// Still passes: a write that stores a value that the read then refuses (only presets are written).
test('readBacklogChoice and writeBacklogChoice keep the choice per browser, without throwing', () => {
    const storage = memory();

    assert.deepEqual(readBacklogChoice(storage, '/orrery'), {range: '1h', scale: 'shared'});
    assert.equal(writeBacklogChoice({range: '24h', scale: 'queue'}, storage, '/orrery'), true);
    assert.equal(storage.map.get(`${BACKLOG_RANGE_KEY}@/orrery`), '24h');
    assert.equal(storage.map.get(`${BACKLOG_SCALE_KEY}@/orrery`), 'queue');
    assert.deepEqual(readBacklogChoice(storage, '/orrery'), {range: '24h', scale: 'queue'});
    assert.deepEqual(readBacklogChoice(storage, '/other'), {range: '1h', scale: 'shared'});

    assert.deepEqual(readBacklogChoice(throwing, '/orrery'), {range: '1h', scale: 'shared'});
    assert.equal(writeBacklogChoice({range: '6h', scale: 'shared'}, throwing, '/orrery'), false);
});

// Rejects: a poll as fast on a day as on an hour (a day's history is 24 times as large per queue).
// Still passes: other intervals that grow with the range.
test('backlogPollSeconds polls longer ranges less often', () => {
    assert.equal(backlogPollSeconds('15m'), 30);
    assert.equal(backlogPollSeconds('1h'), 30);
    assert.ok(backlogPollSeconds('6h') > 30);
    assert.ok(backlogPollSeconds('24h') >= backlogPollSeconds('6h'));
});

// Rejects: a shared scale that ignores other cards, a per-queue scale that uses them (a small queue stays flat),
// a scale of 0 (a division by zero), or a top that is not a round number for the label.
// Still passes: other round steps.
test('backlogScale: one round top for all cards, or one per queue', () => {
    const slots = {
        big: [{value: 940}, {value: null}],
        small: [{value: 3}, {value: 1}],
        empty: [{value: null}],
    };

    assert.equal(backlogScale('shared', slots, 'small'), 1000);
    assert.equal(backlogScale('shared', slots, 'big'), 1000);
    assert.equal(backlogScale('queue', slots, 'small'), 4);
    assert.equal(backlogScale('queue', slots, 'big'), 1000);
    assert.ok(backlogScale('queue', slots, 'empty') > 0);
    assert.ok(backlogScale('shared', {}, 'none') > 0);
});

// Rejects: a title that is only the queue on one card and connection:queue on another (the old cardName()), or
// a group that is not the connections of the sidebar group ("database, database_b").
// Still passes: another separator in the group.
test('cardTitle: the queue, and its connections as the sidebar groups them', () => {
    assert.deepEqual(cardTitle({name: 'long', connection: 'database', connections: ['database']}), {name: 'long', group: 'database'});
    assert.deepEqual(cardTitle({name: 'default', connection: 'database', connections: ['database', 'database_b']}), {name: 'default', group: 'database, database_b'});
    assert.deepEqual(cardTitle({name: 'default', connection: 'database'}), {name: 'default', group: 'database'});
});

// Rejects: a subtitle that says "past hour" for another range.
// Still passes: other wording per preset.
test('rangeLabel names the window of a preset', () => {
    assert.equal(rangeLabel('15m'), 'past 15 minutes');
    assert.equal(rangeLabel('1h'), 'past hour');
    assert.equal(rangeLabel('6h'), 'past 6 hours');
    assert.equal(rangeLabel('24h'), 'past 24 hours');
    assert.equal(rangeLabel('x'), 'past hour');
});

// Rejects: a markers window that ignores the range (a 24 h chart would miss its markers), or one without its
// tolerance key.
test('backlogMarkersRequest: the markers since the start of the range, two minutes before it', () => {
    assert.deepEqual(backlogMarkersRequest(T + 0.5, '6h'), {url: '/api/markers', params: {since: T - 360 * 60 - 120}, timeKeys: ['since']});
});

// Rejects: a history list without the selected queue, or with it twice.
test('historyRowsOf: the cards on screen, and the selected queue after them', () => {
    const rows = ['a', 'b', 'c'].map(key => ({key}));

    assert.deepEqual(historyRowsOf(rows, 2, rows[2]).map(row => row.key), ['a', 'b', 'c']);
    assert.deepEqual(historyRowsOf(rows, 2, rows[0]).map(row => row.key), ['a', 'b']);
    assert.deepEqual(historyRowsOf(rows, 2, null).map(row => row.key), ['a', 'b']);
});

// Rejects: histories of more cards than the screen starts at once (prefetches it would not take in time), of
// another range, or none for the cards when the workload is known.
// Still passes: the history reads in another order.
test('queuesFirstRequests: the markers, the retention, and the first cards\' histories', () => {
    const workload = ['a', 'b', 'c', 'd', 'e'].map(name => ({name, connection: 'database', length: 1}));
    const requests = queuesFirstRequests(workload, {}, '24h', T);

    assert.deepEqual(requests.slice(0, 2), [
        {url: '/api/markers', params: {since: T - 1440 * 60 - 120}, timeKeys: ['since']},
        {url: '/api/settings/retention', params: {}},
    ]);
    assert.deepEqual(requests.slice(2).map(request => [request.url, request.params.queue, request.params.minutes]), [
        ['/api/queues/history', 'a', 1440], ['/api/queues/history', 'b', 1440], ['/api/queues/history', 'c', 1440], ['/api/queues/history', 'd', 1440],
    ]);
    assert.equal(queuesFirstRequests(null, {}, '1h', T).length, 2);
});
