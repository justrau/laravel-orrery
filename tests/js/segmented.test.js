// Tests of resources/js/support/segmented.js.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {segmentItems} from '../../resources/js/support/segmented.js';

// Rejects: a first option pressed by default when the value matches none, and a loose match of 15 and "15".
test('segmentItems presses only the option whose key is the value', () => {
    const options = [{key: '1h', label: '1 h'}, {key: '24h', label: '24 h'}, {key: '7d', label: '7 d'}];

    assert.deepEqual(segmentItems(options, '24h'), [
        {key: '1h', label: '1 h', active: false},
        {key: '24h', label: '24 h', active: true},
        {key: '7d', label: '7 d', active: false},
    ]);
    assert.deepEqual(segmentItems(options, 'all').map(item => item.active), [false, false, false]);
    assert.deepEqual(segmentItems(options, null).map(item => item.active), [false, false, false]);
    assert.deepEqual(segmentItems([{key: 15, label: '15 min'}, {key: 60, label: '60 min'}], '15').map(item => item.active), [false, false]);
    assert.deepEqual(segmentItems([{key: 15, label: '15 min'}, {key: 60, label: '60 min'}], 60).map(item => item.active), [false, true]);
});

// Rejects: a label lost for a numeric key, and a crash on a missing list.
test('segmentItems labels an option by its key when it has no label, and takes no list as empty', () => {
    assert.deepEqual(segmentItems([{key: 15}], 15), [{key: 15, label: '15', active: true}]);
    assert.deepEqual(segmentItems(null, 'x'), []);
});
