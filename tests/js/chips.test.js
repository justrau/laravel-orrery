// Tests of resources/js/support/chips.js.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {chipTone, jobStatusChip, queueStateChip} from '../../resources/js/support/chips.js';

// Rejects: an unknown or missing tone passed through as a class (no colour, or a state colour it never had).
test('chipTone keeps a known tone and makes every other one neutral', () => {
    for (const tone of ['neutral', 'accent', 'success', 'warning', 'danger']) assert.equal(chipTone(tone), tone);
    assert.equal(chipTone('running'), 'neutral');
    assert.equal(chipTone('info'), 'neutral');
    assert.equal(chipTone(''), 'neutral');
    assert.equal(chipTone(null), 'neutral');
    assert.equal(chipTone(undefined), 'neutral');
});

// Rejects: a status chip that reads a missing status as pending, or a running row labelled with the raw code "reserved".
test('jobStatusChip labels and tones each status', () => {
    assert.deepEqual(jobStatusChip('failed'), {label: 'Failed', tone: 'danger'});
    assert.deepEqual(jobStatusChip('reserved'), {label: 'Running', tone: 'accent'});
    assert.deepEqual(jobStatusChip('completed'), {label: 'Completed', tone: 'success'});
    assert.deepEqual(jobStatusChip('completed', true), {label: 'Completed · silenced', tone: 'success'});
    assert.deepEqual(jobStatusChip('retrying'), {label: 'Retrying', tone: 'warning'});
    assert.deepEqual(jobStatusChip('pending'), {label: 'Pending', tone: 'neutral'});
    assert.deepEqual(jobStatusChip('unknown'), {label: 'Unknown', tone: 'neutral'});
    assert.deepEqual(jobStatusChip(null), {label: 'Status unknown', tone: 'neutral'});
    assert.deepEqual(jobStatusChip('archived'), {label: 'archived', tone: 'neutral'});
});

// Rejects: a silenced flag that changes a status other than completed, and a shared table entry that a caller can change.
test('jobStatusChip silences only a completion and returns a copy', () => {
    assert.deepEqual(jobStatusChip('failed', true), {label: 'Failed', tone: 'danger'});

    jobStatusChip('failed').label = 'changed';
    assert.equal(jobStatusChip('failed').label, 'Failed');
});

// Rejects: the running dot on an unknown, idle or unrecognised state, and an over-limit pill without its warning icon.
test('queueStateChip gives each queue state its tone, dot and icon; unknown is never running', () => {
    assert.deepEqual(queueStateChip({key: 'running', label: 'Running'}), {tone: 'success', label: 'Running', dot: true, icon: null, plain: true});
    assert.deepEqual(queueStateChip({key: 'quiet', label: 'Workers quiet'}), {tone: 'warning', label: 'Workers quiet', dot: true, icon: null, plain: true});
    assert.deepEqual(queueStateChip({key: 'over', label: 'Over limit'}), {tone: 'warning', label: 'Over limit', dot: false, icon: {name: 'warning-small', size: 10}, plain: false});
    assert.deepEqual(queueStateChip({key: 'paused', label: 'Paused'}), {tone: 'neutral', label: 'Paused', dot: false, icon: {name: 'paused-small', size: 12}, plain: false});
    assert.deepEqual(queueStateChip({key: 'unknown', label: 'Workers unknown'}), {tone: 'neutral', label: 'Workers unknown', dot: false, icon: null, plain: false});
    assert.deepEqual(queueStateChip({key: 'idle', label: 'No workers'}), {tone: 'neutral', label: 'No workers', dot: false, icon: null, plain: false});
    assert.deepEqual(queueStateChip({key: 'starting', label: 'Starting'}), {tone: 'neutral', label: 'Starting', dot: false, icon: null, plain: false});
});

// Rejects: an empty pill for a missing state or label.
test('queueStateChip says Unknown without a state or a label', () => {
    assert.deepEqual(queueStateChip(null), {tone: 'neutral', label: 'Unknown', dot: false, icon: null, plain: false});
    assert.deepEqual(queueStateChip({key: 'running', label: ''}), {tone: 'success', label: 'Unknown', dot: true, icon: null, plain: true});
});
