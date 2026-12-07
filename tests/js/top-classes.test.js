// Tests of resources/js/support/top-classes.js. `pnpm test` runs them with
// TZ=UTC and LANG=en_US.UTF-8.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {TOP_CLASSES_BY, TOP_CLASSES_LIMIT, topClassRows, topClassesEmptyText, topClassesNote} from '../../resources/js/support/top-classes.js';

function row(name, extra = {}) {
    return {name, completed: 10, failed: 0, pushed: 10, runtimeAvgMs: 100, complete: true, ...extra};
}

function data(classes, extra = {}) {
    return {asOf: 1800000000, from: 1799996400, to: 1800000000, classes, truncated: false, capped: false, unknownMinutes: null, ...extra};
}

test('TOP_CLASSES_BY lists the two rankings, failures first', () => {
    assert.deepEqual([...TOP_CLASSES_BY], ['failures', 'runtime']);
    assert.equal(TOP_CLASSES_LIMIT, 5);
});

// Rejects: a ranking by completed (the API's order), a class with 0 or unknown failures in the list, and ties in API order.
test('topClassRows by failures ranks the failing classes, most failures first', () => {
    const rows = topClassRows(data([
        row('App\\Jobs\\Busy', {completed: 900, failed: 0}),
        row('App\\Jobs\\Unknown', {failed: null}),
        row('App\\Jobs\\Some', {failed: 3}),
        row('App\\Jobs\\Many', {failed: 27}),
        row('App\\Jobs\\Also', {failed: 3}),
    ]), 'failures');

    assert.deepEqual(rows.map(entry => entry.name), ['App\\Jobs\\Many', 'App\\Jobs\\Also', 'App\\Jobs\\Some']);
    assert.deepEqual(rows[0], {
        name: 'App\\Jobs\\Many',
        label: 'Many',
        value: '27 failed',
        title: '27 failed in the past hour',
        to: {path: '/classes', query: {class: 'App\\Jobs\\Many'}},
    });
});

// Rejects: a lower bound shown as an exact count.
test('topClassRows by failures says "at least" for an incomplete sum', () => {
    const [entry] = topClassRows(data([row('Mail', {failed: 1204, complete: false})]), 'failures');

    assert.equal(entry.value, '≥ 1,204 failed');
    assert.equal(entry.title, 'at least 1,204 failed in the past hour');
    assert.equal(entry.label, 'Mail');
});

// Rejects: a slowest list that keeps a class without a run (as 0 ms), and more than five rows.
test('topClassRows by runtime ranks the slowest classes and keeps five', () => {
    const rows = topClassRows(data([
        row('A', {runtimeAvgMs: 340}),
        row('B', {runtimeAvgMs: null}),
        row('C', {runtimeAvgMs: 252000}),
        row('D', {runtimeAvgMs: 1234.5}),
        row('E', {runtimeAvgMs: 5}),
        row('F', {runtimeAvgMs: 6}),
        row('G', {runtimeAvgMs: 7}),
    ]), 'runtime');

    assert.deepEqual(rows.map(entry => entry.name), ['C', 'D', 'A', 'G', 'F']);
    assert.equal(rows[0].value, '4 min 12 s avg');
    assert.equal(rows[0].title, 'Average runtime 4 min 12 s in the past hour');
    assert.equal(rows[1].value, '1.2 s avg');
});

// Rejects: a throw for a missing or foreign answer, and an unknown ranking that falls back to another one silently.
test('topClassRows is empty without data or for an unknown ranking', () => {
    assert.deepEqual(topClassRows(null, 'failures'), []);
    assert.deepEqual(topClassRows(data([row('A', {failed: 2})]), 'busiest'), []);
});

// Rejects: "No failed jobs" when a failure count is unknown or some minutes were not counted.
test('topClassesEmptyText never reads an unknown count as none', () => {
    assert.equal(topClassesEmptyText(data([row('A')]), 'failures'), 'No failed jobs in the past hour.');
    assert.equal(topClassesEmptyText(data([]), 'failures'), 'No failed jobs in the past hour.');
    assert.equal(topClassesEmptyText(data([row('A', {failed: null})]), 'failures'), 'The failures of the past hour could not be counted.');
    assert.equal(topClassesEmptyText(data([], {unknownMinutes: {count: 3, first: 1, last: 2}}), 'failures'),
        'No failed job was counted in the past hour, and some minutes could not be counted.');
    assert.equal(topClassesEmptyText(data([]), 'runtime'), 'No job ran in the past hour.');
    assert.equal(topClassesEmptyText(data([], {unknownMinutes: {count: 3, first: 1, last: 2}}), 'runtime'),
        'No job run was counted in the past hour, and some minutes could not be counted.');
});

// Rejects: a ranking of a partial read shown as the whole hour.
test('topClassesNote names a partial read', () => {
    assert.equal(topClassesNote(data([])), null);
    assert.equal(topClassesNote(null), null);
    assert.equal(topClassesNote(data([], {truncated: true})), 'Ranked among the busiest classes only.');
    assert.equal(topClassesNote(data([], {unknownMinutes: {count: 3, first: 1, last: 2}})), 'Some minutes could not be counted: the counts are lower bounds.');
    assert.equal(topClassesNote(data([], {truncated: true, unknownMinutes: {count: 3, first: 1, last: 2}})),
        'Ranked among the busiest classes only. Some minutes could not be counted: the counts are lower bounds.');
});
