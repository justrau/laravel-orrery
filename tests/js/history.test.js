// Tests of resources/js/support/history.js. `pnpm test` runs them with
// TZ=UTC and LANG=en_US.UTF-8.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {HISTORY_CONCURRENCY, HISTORY_DEBOUNCE_MS, historyBuckets, historyWindow, runLimited} from '../../resources/js/support/history.js';

test('the history constants: four reads at once, a 1.5 s delay for a changed queue set', () => {
    assert.equal(HISTORY_CONCURRENCY, 4);
    assert.equal(HISTORY_DEBOUNCE_MS, 1500);
});

// Rejects: more tasks in flight than the limit, results out of order, and a rejection that stops the rest.
test('runLimited keeps the limit and settles in order', async () => {
    let inFlight = 0;
    let peak = 0;
    const task = (value, fail = false) => async () => {
        inFlight++;
        peak = Math.max(peak, inFlight);
        await new Promise(resolve => setTimeout(resolve, 5));
        inFlight--;

        if (fail) throw new Error(`fail ${value}`);

        return value;
    };

    const results = await runLimited([task(1), task(2, true), task(3), task(4), task(5)], 2);

    assert.equal(peak, 2);
    assert.deepEqual(results.map(result => result.status), ['fulfilled', 'rejected', 'fulfilled', 'fulfilled', 'fulfilled']);
    assert.deepEqual(results.filter(result => result.value).map(result => result.value), [1, 3, 4, 5]);
    assert.equal(results[1].reason.message, 'fail 2');
});

// Rejects: tasks that still start after stop() is true.
test('runLimited skips the tasks after a stop', async () => {
    let started = 0;
    let stopped = false;
    const task = () => async () => { started++; stopped = true; return started; };

    const results = await runLimited([task(), task(), task()], 1, () => stopped);

    assert.equal(started, 1);
    assert.deepEqual(results.map(result => result.status), ['fulfilled', 'rejected', 'rejected']);
    assert.deepEqual(await runLimited([], 4), []);
});

// Rejects: a null ready count turned into 0 (a gap is unknown, never zero).
test('historyBuckets keeps a null ready count as a gap', () => {
    assert.deepEqual(historyBuckets({buckets: [{at: 60, ready: null}, {at: 120, ready: 'x'}]}), [
        {at: 60, ready: null, partial: false},
        {at: 120, ready: null, partial: false},
    ]);
});

// Rejects: a string time or count that is lost, and a bucket without a start that is kept at 0.
test('historyBuckets coerces numbers and drops buckets without a start', () => {
    assert.deepEqual(historyBuckets({buckets: [
        {at: '60', ready: '12', partial: true},
        {at: null, ready: 5},
        {ready: 5},
        null,
        {at: 180, ready: 0},
    ]}), [
        {at: 60, ready: 12, partial: true},
        {at: 180, ready: 0, partial: false},
    ]);
});

// Rejects: a throw on a response without buckets.
test('historyBuckets of a response without buckets is empty', () => {
    assert.deepEqual(historyBuckets(null), []);
    assert.deepEqual(historyBuckets({buckets: 'x'}), []);
});

// Rejects: a window with to <= from, and 0 for a missing from.
test('historyWindow needs a valid window', () => {
    assert.deepEqual(historyWindow({from: '0', to: 3600, retention_from: null}), {from: 0, to: 3600, retentionFrom: null});
    assert.deepEqual(historyWindow({from: 0, to: 3600, retention_from: '10'}), {from: 0, to: 3600, retentionFrom: 10});
    assert.equal(historyWindow({from: 3600, to: 3600}), null);
    assert.equal(historyWindow({from: null, to: 3600}), null);
    assert.equal(historyWindow(null), null);
});
