// Tests of resources/js/support/tiles.js.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {tileText} from '../../resources/js/support/tiles.js';

// Rejects: 0 or an empty text for an unknown value, and a "≥" on an unknown value.
test('tileText shows an unknown value as a dash, never 0', () => {
    assert.equal(tileText({value: null}), '—');
    assert.equal(tileText({}), '—');
    assert.equal(tileText({value: ''}), '—');
    assert.equal(tileText({value: Number.NaN}), '—');
    assert.equal(tileText({value: 12, unknown: true}), '—');
    assert.equal(tileText({value: null, atLeast: true}), '—');
    assert.equal(tileText(null), '—');
});

// Rejects: a count without grouping, a lost 0, and a changed text value.
test('tileText formats a count and keeps a text value', () => {
    assert.equal(tileText({value: 0}), '0');
    assert.equal(tileText({value: 1200}), '1,200');
    assert.equal(tileText({value: '80%'}), '80%');
});

// Rejects: a lower bound shown as an exact value.
test('tileText marks a lower bound with ≥', () => {
    assert.equal(tileText({value: 1000, atLeast: true}), '≥ 1,000');
    assert.equal(tileText({value: 1000, atLeast: false}), '1,000');
    assert.equal(tileText({value: '123k', atLeast: true}), '≥ 123k');
});
