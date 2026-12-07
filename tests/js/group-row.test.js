// Tests of resources/js/support/group-row.js.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {
    groupCountAtLeast,
    groupCountText,
    groupLineText,
    groupQueueName,
    groupQueueNames,
    groupQueuesText,
    groupShortName,
    groupSubText,
    groupTimesTitle,
} from '../../resources/js/support/group-row.js';

const short = scoped => scoped.slice(scoped.indexOf(':') + 1);

// Rejects: the list's `truncated` as the count qualifier (it now means only that groups may be missing).
test('groupCountAtLeast follows the capped count and the inexact group', () => {
    assert.equal(groupCountAtLeast({count: 5000, count_capped: true, exact: false}), true);
    assert.equal(groupCountAtLeast({count: 12, count_capped: false, exact: false}), true);
    assert.equal(groupCountAtLeast({count: 12, count_capped: false, exact: true}), false);
    assert.equal(groupCountAtLeast(null), false);
});

// Rejects: a queue list that hides the queues outside the scanned members, and a repeated name.
test('groupQueuesText says "and more" for an incomplete queue list', () => {
    const group = {queues: ['database:emails', 'other:emails', 'database:default'], queues_complete: true};

    assert.equal(groupQueuesText(group, short), 'emails, default');
    assert.equal(groupQueuesText({...group, queues_complete: false}, short), 'emails, default and more');
    assert.equal(groupQueuesText({...group, queues_complete: false}), 'database:emails, other:emails, database:default and more');
    assert.equal(groupQueuesText({queues: [], queues_complete: false}), 'unknown queues');
    assert.equal(groupQueuesText(null), '—');
});

// Rejects: 0 for an unknown count, an exact-looking count for a capped or inexact group,
// a number string (MySQL, Postgres) shown as unknown, and a count without grouping.
test('groupCountText shows an unknown count as a dash and a lower bound with ≥', () => {
    assert.equal(groupCountText({count: 1200, count_capped: false, exact: true}), '1,200');
    assert.equal(groupCountText({count: 0, exact: true}), '0');
    assert.equal(groupCountText({count: 5000, count_capped: true, exact: false}), '≥ 5,000');
    assert.equal(groupCountText({count: 12, count_capped: false, exact: false}), '≥ 12');
    assert.equal(groupCountText({count: '27', exact: true}), '27');
    assert.equal(groupCountText({count: null, count_capped: true}), '—');
    assert.equal(groupCountText({}), '—');
    assert.equal(groupCountText(null), '—');
});

// Rejects: a capped count without the mark, "null" for an unknown count, the run-together "×≥ 27",
// and the full class name in the title.
test('groupTimesTitle marks a lower-bound count after the short class name', () => {
    assert.equal(groupTimesTitle({exception_class: 'App\\TransportException', count: 27, exact: true}), 'TransportException ×27');
    assert.equal(groupTimesTitle({exception_class: 'E', count: 27, count_capped: true}), 'E × ≥27');
    assert.equal(groupTimesTitle({exception_class: 'E', count: 1027, exact: false}), 'E × ≥1,027');
    assert.equal(groupTimesTitle({exception_class: 'E', count: null}), 'E');
    assert.equal(groupTimesTitle({exception_class: null, count: 3, exact: true}), '— ×3');
});

// Rejects: the scoped queue names ("database:emails") in the sub line, a full job class, and a lost "and more".
test('groupSubText names the short job and the queue names', () => {
    assert.equal(groupSubText({job: 'App\\Jobs\\Sync', queues: ['database:emails', 'other:emails', 'database:default']}), 'Sync · emails, default');
    assert.equal(groupSubText({job: 'Sync', queues: ['database:emails'], queues_complete: false}), 'Sync · emails and more');
    assert.equal(groupSubText({job: null, queues: []}), '— · —');
});

// Rejects: an empty message left out (it says "No message"), a queue part when the caller passes none,
// and the full job class.
test('groupLineText joins the message, the short job and the given queues', () => {
    assert.equal(groupLineText({message: 'Timed out', job: 'App\\Jobs\\Sync'}, 'database:emails'), 'Timed out · Sync · database:emails');
    assert.equal(groupLineText({message: '', job: 'Sync'}, null), 'No message · Sync');
    assert.equal(groupLineText({message: null, job: 'Sync'}), 'No message · Sync');
});

// Rejects: the full class name, an empty text or "undefined" for a missing name, and a lost name without a namespace.
test('groupShortName keeps the part after the last backslash', () => {
    assert.equal(groupShortName('App\\Jobs\\Sync'), 'Sync');
    assert.equal(groupShortName('Sync'), 'Sync');
    assert.equal(groupShortName(''), '—');
    assert.equal(groupShortName(null), '—');
});

// Rejects: the connection left in the names ("database:emails"), a repeated name, and a lost "and more".
test('groupQueueNames drops the connection from every queue', () => {
    assert.equal(groupQueueNames({queues: ['database:emails', 'other:emails', 'plain']}), 'emails, plain');
    assert.equal(groupQueueNames({queues: ['database:emails'], queues_complete: false}), 'emails and more');
    assert.equal(groupQueueNames(null), '—');
});

// Rejects: the connection kept, a cut at the last colon instead of the first, and "undefined" for a missing name.
test('groupQueueName drops the connection before the first colon', () => {
    assert.equal(groupQueueName('database:default'), 'default');
    assert.equal(groupQueueName('database:emails:high'), 'emails:high');
    assert.equal(groupQueueName('plain'), 'plain');
    assert.equal(groupQueueName(null), '—');
});
