// Tests of resources/js/support/data-table.js.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {tableCells, tableColumns, tableRowKey} from '../../resources/js/support/data-table.js';

// Rejects: a string column that is dropped or gets no label, a column without a key that is kept, lost options, and a numeric column that is not aligned right.
test('tableColumns takes a key or a column, and leaves out a column without a key', () => {
    const columns = tableColumns([
        'job',
        {key: 'runtime', label: 'Runtime', note: '· fastest first', flex: '0 0 80px', numeric: true},
        {label: 'No key'},
        null,
        {key: 'name', clip: true, strong: true},
    ]);

    assert.deepEqual(columns.map(column => column.key), ['job', 'runtime', 'name']);
    assert.equal(columns[0].label, 'job');
    assert.equal(columns[0].flex, null);
    assert.equal(columns[0].note, null);
    assert.equal(columns[0].classes, 'o-table__cell');
    assert.equal(columns[1].label, 'Runtime');
    assert.equal(columns[1].note, '· fastest first');
    assert.equal(columns[1].flex, '0 0 80px');
    assert.equal(columns[1].classes, 'o-table__cell o-table__cell--end o-table__cell--numeric');
    assert.equal(columns[2].label, 'name');
    assert.equal(columns[2].classes, 'o-table__cell o-table__cell--clip o-table__cell--strong');
    assert.equal(tableColumns([{key: 'seen', align: 'end'}, {key: 'x', numeric: 'yes'}])[0].classes, 'o-table__cell o-table__cell--end');
    assert.equal(tableColumns([{key: 'x', numeric: 'yes'}])[0].classes, 'o-table__cell');
    assert.equal(tableColumns(null).length, 0);
});

// Rejects: an unknown cell shown as 0 or empty, a lost 0, a formatter that is not used, and a tone or title that is not read per row.
test('tableCells shows an unknown cell as a dash, never 0 or empty, and reads text, title and tone per row', () => {
    const columns = tableColumns([
        'a', 'b', 'c', 'd', 'e',
        {key: 'f', text: row => `${row.f} jobs`, title: row => `Title ${row.f}`, tone: row => (row.f > 1 ? 'danger' : null)},
        {key: 'g', tone: 'muted'},
    ]);

    const cells = tableCells(columns, {a: null, c: '', d: 0, e: Number.NaN, f: 2, g: 'x'});

    assert.deepEqual(cells.map(cell => cell.text), ['—', '—', '—', '0', '—', '2 jobs', 'x']);
    assert.equal(tableCells(columns, {e: Number.POSITIVE_INFINITY})[4].text, '—');
    assert.deepEqual(cells.map(cell => cell.title), [null, null, null, null, null, 'Title 2', null]);
    assert.deepEqual(cells.map(cell => cell.tone), [null, null, null, null, null, 'danger', 'muted']);
    assert.equal(cells[5].column, columns[5]);
    assert.equal(tableCells(columns, {f: 1})[5].tone, null);
});

// Rejects: a key that is read from the wrong place, a real 0 key replaced by the index (`value || index`), and a missing key that collides with another row's numeric key.
test('tableRowKey reads a field or a function, keeps a 0 key, and falls back to a "#" index', () => {
    assert.equal(tableRowKey({name: 'App\\Jobs\\A'}, 'name', 3), 'App\\Jobs\\A');
    assert.equal(tableRowKey({worker_id: null, name: 'w1'}, row => row.worker_id || row.name, 0), 'w1');
    assert.equal(tableRowKey({id: 0}, 'id', 2), 0);
    assert.equal(tableRowKey({}, 'name', 4), '#4');
    assert.equal(tableRowKey({name: null}, 'name', 7), '#7');
    assert.equal(tableRowKey({name: ''}, 'name', 8), '#8');
    assert.equal(tableRowKey({}, row => row.missing, 5), '#5');
    assert.equal(tableRowKey(null, 'name', 6), '#6');

    const keys = [{id: 1}, {id: null}].map((row, index) => tableRowKey(row, 'id', index));
    assert.notEqual(keys[0], keys[1]);
});
