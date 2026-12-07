// Tests of resources/js/support/queue-card.js. `pnpm test` runs in UTC.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {countOf, limitFooter, num, overLimitSinceText, queueState} from '../../resources/js/support/queue-card.js';

// 2026-09-28 09:00:00 UTC
const NOW = 1790586000;

const cause = (scope, source = 'orrery', extra = {}) => ({scope, source, issued_at: NOW, issued_by: 'cli', possible: false, ...extra});
const known = {pauses: [], paused_unknown: false};

// Rejects: Number(), which turns null into 0.
test('num reads numbers and numeric strings only', () => {
    assert.equal(num('12.5'), 12.5);
    assert.equal(num(3), 3);
    assert.equal(num(null), null);
    assert.equal(num('x'), null);
});

// Rejects: an unknown pause state shown as running (unknown is never "not paused").
test('queueState: a pause wins, then an unknown pause state', () => {
    assert.equal(queueState({pauses: [cause('queue')], paused_unknown: true, over_limit: true, processes: 2}).pill.key, 'paused');

    const unknown = queueState({pauses: [], paused_unknown: true, over_limit: false, processes: 2});
    assert.deepEqual(unknown.pill, {key: 'unknown', label: 'Pause state unknown'});
    assert.equal(unknown.pause.pausedUnknown, true);
    assert.equal(unknown.pause.paused, false);
});

// Rejects: "Running" for a queue over its limit, and "Running" with zero workers.
test('queueState: over limit before running, and running needs a live worker', () => {
    assert.deepEqual(queueState({...known, over_limit: true, processes: 2}).pill, {key: 'over', label: 'Over limit'});
    assert.deepEqual(queueState({...known, processes: '2'}).pill, {key: 'running', label: 'Running'});
    assert.deepEqual(queueState({...known, processes: 0}).pill, {key: 'idle', label: 'No workers'});
});

// Rejects: "Running" with a green dot for a queue whose every worker is quiet,
// and "Workers quiet" while one worker is live. It would still pass a pill
// that names the quiet count instead of the label.
test('queueState: a queue whose every worker is quiet is not running', () => {
    assert.deepEqual(queueState({...known, processes: 2, quiet_processes: 2}).pill, {key: 'quiet', label: 'Workers quiet'});
    assert.deepEqual(queueState({...known, processes: 2, quiet_processes: 1}).pill, {key: 'running', label: 'Running'});
    assert.deepEqual(queueState({...known, processes: 0, quiet_processes: 0}).pill, {key: 'idle', label: 'No workers'});
});

// Rejects: "Workers quiet" or "Running" for a queue whose workers are quiet
// or of unknown state, with at least one unknown (busy and dead look the
// same on an uninstrumented connection). It would still pass another label.
test('queueState: workers of unknown state are never quiet', () => {
    const unknown = {key: 'unknown', label: 'Worker state unknown'};

    assert.deepEqual(queueState({...known, processes: 2, quiet_processes: 1, unknown_state_processes: 1}).pill, unknown);
    assert.deepEqual(queueState({...known, processes: 2, quiet_processes: 0, unknown_state_processes: 2}).pill, unknown);
    assert.deepEqual(queueState({...known, processes: 3, quiet_processes: 1, unknown_state_processes: 1}).pill, {key: 'running', label: 'Running'});
});

// Rejects: a pauses field that is not a list (or an invalid cause) read as a pause, or as known off.
test('queueState reads only a list of causes as pauses', () => {
    assert.equal(queueState({pauses: true, processes: 1}).pause.paused, false);
    assert.equal(queueState({pauses: 'yes', processes: 1}).pill.key, 'unknown');
    assert.equal(queueState({pauses: [{scope: 'x', source: 'orrery'}], paused_unknown: false, processes: 1}).pill.key, 'running');
    assert.equal(queueState({...known, over_limit: 'true', processes: 1}).overLimit, false);
});

// Rejects: the state order broken for a card: over limit hidden behind an unknown pause, and an unknown backlog shown as running.
test('queueState follows the shared state order', () => {
    assert.deepEqual(queueState({...known, over_limit: true, paused_unknown: true, processes: 2}).pill, {key: 'over', label: 'Over limit'});
    assert.equal(queueState({...known, over_limit: true, paused_unknown: true, processes: 2}).pause.pausedUnknown, true);

    const backlog = queueState({...known, backlog_unknown: true, over_limit: null, length: null, processes: 2});
    assert.deepEqual(backlog.pill, {key: 'unknown', label: 'Backlog unknown'});
    assert.equal(backlog.backlogUnknown, true);
    assert.equal(backlog.overLimit, false);
});

// Rejects: Laravel's pause read as running, a label that hides a cause, and Laravel's global pause without its command.
test('every cause shows on the card', () => {
    const native = queueState({...known, connection: 'database', name: 'emails', pauses: [cause('queue', 'queue:pause')], over_limit: true, processes: 2});
    assert.deepEqual(native.pill, {key: 'paused', label: 'Paused (queue:pause)'});
    assert.equal(native.hint, null, 'Orrery\'s Continue lifts a queue:pause');

    const all = queueState({...known, pauses: [cause('global', 'queue:pause --all')], queue_cause_unknown: true, processes: 2});
    assert.deepEqual(all.pill, {key: 'paused', label: 'Paused (queue:pause --all)'});
    assert.equal(all.hint, "Resume with php artisan queue:continue --all · Own pause state unknown while Laravel's global pause is on");

    const both = queueState({...known, pauses: [cause('connection'), cause('queue')], processes: 2});
    // The queue's own pause is never dropped beside the connection's.
    assert.deepEqual(both.pill, {key: 'paused', label: 'Paused (connection, queue)'});
    assert.equal(both.hint, null);

    // A definite cause wins over an unknown part.
    assert.equal(queueState({pauses: [cause('queue')], paused_unknown: true, processes: 2}).pill.key, 'paused');
});

// Rejects: an unread or masked native state read as running, and a possible pause read as a pause.
test('an unknown native state is never Running, and a possible pause is not Paused', () => {
    const unread = queueState({...known, native_unknown: true, processes: 3});
    assert.deepEqual(unread.pill, {key: 'unknown', label: 'Pause state unknown'});
    assert.equal(unread.hint, "Laravel's pause state unknown; a queue:continue run from the command line is not seen");
    assert.equal(queueState({processes: 3}).pill.key, 'unknown', 'no pauses list');

    const possible = queueState({...known, native_unknown: true, pauses: [cause('queue', 'orrery', {possible: true})], processes: 3});
    assert.deepEqual(possible.pill, {key: 'unknown', label: 'Possibly paused'});
    assert.deepEqual(queueState({...known, native_unknown: true, pauses: [cause('queue', 'orrery', {possible: true})], over_limit: true, processes: 3}).pill, {key: 'over', label: 'Over limit'});
});

// A rollback-mode SQLite file reads neither the backlog nor the pause, as on the Queues screen. Rejects: "Backlog unknown"
// that hides the possible pause, a possible pause shown as "Paused", and a card that drops the unknown backlog (its gauge).
// It still passes a pill that names no actor of the possible pause.
test('a possible pause over an unknown backlog shows as Possibly paused', () => {
    const state = queueState({...known, native_unknown: true, pauses: [cause('queue', 'orrery', {possible: true})], backlog_unknown: true, over_limit: null, length: null, processes: 2});
    assert.deepEqual(state.pill, {key: 'unknown', label: 'Possibly paused'});
    assert.equal(state.backlogUnknown, true, 'the gauge still says the backlog could not be read');
    assert.equal(state.pause.paused, false);
    assert.deepEqual(queueState({...known, native_unknown: true, backlog_unknown: true, processes: 2}).pill, {key: 'unknown', label: 'Backlog unknown'});

    // Laravel's global pause masks the queue's own cause: the label names it, and the hint says why.
    const masked = queueState({...known, queue_cause_unknown: true, pauses: [cause('queue', 'orrery', {possible: true})], backlog_unknown: true, over_limit: null, length: null, processes: 2});
    assert.deepEqual(masked.pill, {key: 'unknown', label: 'Possibly paused (queue:pause)'});
    assert.equal(masked.hint, "Own pause state unknown while Laravel's global pause is on");
});

// Rejects: an unread pause state hidden behind "Backlog unknown" without a word (the Queues detail says it), and a
// hint that repeats it when the pill already names the pause. It still passes a hint that orders its notes differently.
test('an unknown pause state over an unknown backlog says so in the hint', () => {
    const unread = queueState({pauses: [], paused_unknown: true, backlog_unknown: true, over_limit: null, length: null, processes: 2});
    assert.deepEqual(unread.pill, {key: 'unknown', label: 'Backlog unknown'});
    assert.equal(unread.hint, 'pause state unknown');
    assert.equal(queueState({backlog_unknown: true, processes: 2}).hint, 'pause state unknown', 'no pauses list');
    assert.equal(queueState({...known, backlog_unknown: true, processes: 2}).hint, null);
    assert.equal(queueState({pauses: [], paused_unknown: true, processes: 2}).hint, null, 'the pill says "Pause state unknown"');
});

// Rejects: an over-limit card that never says the queue is possibly paused (the attention list does), and a hint that
// says it while the pause is known off. It still passes a hint that orders its notes differently.
test('over limit with a possible pause says possibly paused in the hint', () => {
    const over = queueState({...known, pauses: [cause('queue', 'orrery', {possible: true})], over_limit: true, processes: 2});
    assert.deepEqual(over.pill, {key: 'over', label: 'Over limit'});
    assert.equal(over.hint, 'possibly paused');
    assert.equal(queueState({...known, over_limit: true, processes: 2}).hint, null);
    assert.equal(queueState({pauses: [], paused_unknown: true, over_limit: true, processes: 2}).hint, 'pause state unknown');
});

// Rejects: "No workers" for an unknown worker count, and a throw (or "No workers") for a missing row.
test('queueState of unknown workers or a missing row is unknown', () => {
    assert.deepEqual(queueState({...known, processes: null}).pill, {key: 'unknown', label: 'Workers unknown'});
    assert.deepEqual(queueState({...known}).pill, {key: 'unknown', label: 'Workers unknown'});
    assert.deepEqual(queueState(null).pill, {key: 'unknown', label: 'Unknown'});
    assert.equal(queueState(null).pause.paused, false);
});

// Rejects: a censored start without "at least", and "Within limit" for a queue without a limit.
test('overLimitSinceText and limitFooter', () => {
    assert.equal(overLimitSinceText({over_limit_since: NOW + 17 * 60}, NOW + 3600), 'since 09:17 UTC');
    assert.equal(overLimitSinceText({over_limit_since: NOW, over_limit_since_censored: true}, NOW + 3600), 'at least since 09:00 UTC');
    // A start of an earlier day carries its date.
    assert.equal(overLimitSinceText({over_limit_since: NOW - 3 * 86400}, NOW + 3600), 'since 2026-09-25 09:00 UTC');
    assert.equal(overLimitSinceText({over_limit_since: null}, NOW), null);

    assert.deepEqual(limitFooter({over_limit: true, over_limit_since: NOW}, NOW), {tone: 'over', text: 'Over limit since 09:00 UTC'});
    assert.deepEqual(limitFooter({over_limit: true, over_limit_since: NOW}, NOW + 86400), {tone: 'over', text: 'Over limit since 2026-09-28 09:00 UTC'});
    assert.deepEqual(limitFooter({over_limit: true}), {tone: 'over', text: 'Over limit'});
    assert.deepEqual(limitFooter({over_limit: false, threshold: 60}), {tone: 'plain', text: 'Within limit'});
    assert.deepEqual(limitFooter({over_limit: false, threshold: 0}), {tone: 'plain', text: 'No limit'});
    assert.deepEqual(limitFooter(null), {tone: 'plain', text: 'Limit state unknown'});
    // An unknown backlog has an unknown limit state, never "Within limit".
    assert.deepEqual(limitFooter({backlog_unknown: true, over_limit: null, threshold: 60}), {tone: 'plain', text: 'Limit state unknown'});
    assert.deepEqual(limitFooter({over_limit: null, threshold: 60}), {tone: 'plain', text: 'Limit state unknown'});
});

// Rejects: 0 for an unknown count, and a count without thousands separators.
test('countOf', () => {
    assert.equal(countOf('1204'), '1,204');
    assert.equal(countOf(null), '—');
});
