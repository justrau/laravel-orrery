// Tests of resources/js/support/facts.js.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {copyState, factColumns, factItems} from '../../resources/js/support/facts.js';

// Rejects: an unknown value shown as 0 or as an empty cell, and a lost 0.
test('factItems shows an unknown value as a dash, never 0 or empty', () => {
    const items = factItems([
        {label: 'Job', value: null},
        {label: 'Queue'},
        {label: 'Runtime', value: ''},
        {label: 'Attempts', value: 0},
        {label: 'Ready', value: Number.NaN},
    ]);

    assert.deepEqual(items.map(item => item.value), ['—', '—', '—', '0', '—']);
});

// Rejects: a text value that is changed, and a key that is not the label when no key is given.
test('factItems keeps the caller text and keys a fact by its key or label', () => {
    const [first, second] = factItems([
        {label: 'Queue', value: 'database:default', to: '/queues/database/default'},
        {key: 'completed', label: 'Completed', value: '60 min', source: 'the default', hint: 'the default', attrs: {'data-kept': 'completed'}},
    ]);

    assert.equal(first.key, 'Queue');
    assert.equal(first.value, 'database:default');
    assert.equal(first.to, '/queues/database/default');
    assert.equal(first.copy, null);
    assert.equal(first.note, null);
    assert.equal(first.source, null);
    assert.deepEqual(first.attrs, {});

    assert.equal(second.key, 'completed');
    assert.equal(second.source, 'the default');
    assert.equal(second.hint, 'the default');
    assert.deepEqual(second.attrs, {'data-kept': 'completed'});
});

// Rejects: a copy button on an unknown value (it would copy "—"), and a copy label that ignores the caller's text.
test('factItems offers copy only for a known value, with the caller label', () => {
    const [known, unknown, plain] = factItems([
        {label: 'UUID', value: 'abc', copy: true, copyLabel: 'Copy the uuid'},
        {label: 'UUID', value: null, copy: true},
        {label: 'Id', value: 'x', copy: true},
    ]);

    assert.equal(known.copy, 'Copy the uuid');
    assert.equal(unknown.copy, null);
    assert.equal(plain.copy, 'Copy');
});

// Rejects: facts without a label kept (an empty dt), and a crash on a list that is not an array.
test('factItems leaves out facts without a label', () => {
    assert.deepEqual(factItems([null, {value: 'x'}, {label: '', value: 'y'}]), []);
    assert.deepEqual(factItems(null), []);
});

// Rejects: one column when a split is asked, a lost second column, and a split that drops or repeats a fact.
test('factColumns splits the facts at the given index', () => {
    const facts = factItems(['A', 'B', 'C', 'D', 'E', 'F'].map(label => ({label, value: label})));
    const columns = factColumns(facts, 4);

    assert.equal(columns.length, 2);
    assert.deepEqual(columns[0].map(fact => fact.label), ['A', 'B', 'C', 'D']);
    assert.deepEqual(columns[1].map(fact => fact.label), ['E', 'F']);
});

// Rejects: a second column when no split is asked (an empty bordered column), and a split of 0 that makes an empty first column.
test('factColumns gives one column without a valid split', () => {
    const facts = factItems([{label: 'A', value: '1'}, {label: 'B', value: '2'}]);

    assert.equal(factColumns(facts, null).length, 1);
    assert.equal(factColumns(facts, 0).length, 1);
    assert.equal(factColumns(facts, -1).length, 1);
    assert.equal(factColumns(facts, 1.5).length, 1);
    assert.deepEqual(factColumns(facts, null)[0], facts);
});

// Rejects: "Copied" on another fact's button, a failed copy said as done, and a status line while nothing was copied.
test('copyState says Copied or Copy failed only for the copied fact', () => {
    const [fact] = factItems([{label: 'UUID', value: 'abc', copy: true, copyLabel: 'Copy the uuid'}]);

    assert.deepEqual(copyState(fact, null), {label: 'Copy the uuid', status: null});
    assert.deepEqual(copyState(fact, {what: 'Other', ok: true}), {label: 'Copy the uuid', status: null});
    assert.deepEqual(copyState(fact, {what: 'UUID', ok: true}), {label: 'Copied', status: 'Copied'});
    assert.deepEqual(copyState(fact, {what: 'UUID', ok: false}), {label: 'Copy failed', status: 'Copy failed'});
});

// Rejects: a factItems() that drops or resets a field (caption, title, labelTitle, mono, note, source, hint, attrs, to), so a screen loses its caption, monospace value or tooltip.
test('factItems keeps every field of a fact', () => {
    const [item] = factItems([{
        key: 'limit',
        label: 'Wait limit',
        value: '2m',
        to: '/queues/database/default',
        copy: true,
        copyLabel: 'Copy the limit',
        note: 'Set in config/orrery.php',
        caption: 'waits',
        source: 'config',
        mono: true,
        title: 'The longest wait before an alert',
        labelTitle: 'May have failed before it',
        hint: 'per queue',
        attrs: {'data-wait-limit': ''},
    }]);

    assert.deepEqual(item, {
        key: 'limit',
        label: 'Wait limit',
        value: '2m',
        to: '/queues/database/default',
        copy: 'Copy the limit',
        note: 'Set in config/orrery.php',
        caption: 'waits',
        source: 'config',
        mono: true,
        title: 'The longest wait before an alert',
        labelTitle: 'May have failed before it',
        hint: 'per queue',
        attrs: {'data-wait-limit': ''},
    });
});
