// Tests of resources/js/support/tabs.js.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {tabItems, tabsKind} from '../../resources/js/support/tabs.js';

// Rejects: a loose key match ("1" for 1), more than one active item, and a 0 count dropped as if absent.
test('tabItems marks the active item by its exact key and keeps the optional parts', () => {
    assert.deepEqual(tabItems([
        {key: 'a', label: 'Alpha'},
        {key: 1, label: 'One', count: 0},
        {key: 'c', label: 'Cycle 3', tone: 'danger'},
        {key: 'd', label: 'Jobs', to: {path: '/jobs'}},
    ], 1), [
        {key: 'a', label: 'Alpha', count: null, tone: null, to: null, active: false},
        {key: 1, label: 'One', count: '0', tone: null, to: null, active: true},
        {key: 'c', label: 'Cycle 3', count: null, tone: 'danger', to: null, active: false},
        {key: 'd', label: 'Jobs', count: null, tone: null, to: {path: '/jobs'}, active: false},
    ]);
    assert.equal(tabItems([{key: 1, label: 'One'}], '1')[0].active, false);
});

// Rejects: a throw on a missing list, and an item without a key that renders as a tab.
test('tabItems skips items without a key and labels an item by its key', () => {
    assert.deepEqual(tabItems(null, 'a'), []);
    assert.deepEqual(tabItems([null, {label: 'No key'}, {key: 'x'}], null), [
        {key: 'x', label: 'x', count: null, tone: null, to: null, active: false},
    ]);
});

// Rejects: links rendered as tabs (a link is never a tab), and a pressed switch announced as tabs.
test('tabsKind: links when an item links, else the kind asked for', () => {
    assert.equal(tabsKind([{key: 'a'}, {key: 'b', to: '/jobs'}], 'tabs'), 'links');
    assert.equal(tabsKind([{key: 'a'}, {key: 'b'}], 'tabs'), 'tabs');
    assert.equal(tabsKind([{key: 'a'}], 'pressed'), 'pressed');
    assert.equal(tabsKind([{key: 'a'}], 'other'), 'tabs');
});
