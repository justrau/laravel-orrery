// Tests of resources/js/support/markers.js.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {markerName} from '../../resources/js/support/markers.js';

// Rejects: "Deploy null" for a deploy without a label, and a deploy label kept as a restart.
test('markerName names a deploy with its label and every other marker as a restart', () => {
    assert.equal(markerName({kind: 'deploy', label: 'v1.2'}), 'Deploy v1.2');
    assert.equal(markerName({kind: 'deploy', label: ''}), 'Deploy');
    assert.equal(markerName({kind: 'deploy', label: null}), 'Deploy');
    assert.equal(markerName({kind: 'restart'}), 'Restart requested');
    assert.equal(markerName(null), '');
});
