/**
 * The text rules of GroupRow (components/ui/GroupRow.vue), the failure
 * group row of the Failure groups table, the Overview's group list and the
 * Queues screen's recent failures. Pure, so Node can test them
 * (tests/js/group-row.test.js).
 *
 * A group is a row of GET /api/failures/groups: {key, exception_class,
 * message, job, queues, queues_complete, count, count_capped, exact,
 * first_failed_at, last_failed_at, buckets}. Numbers can be strings on
 * MySQL and Postgres.
 */

import {toSeconds} from './time.js';

/** The part after the last backslash: "App\Jobs\Sync" → "Sync", or "—" (failures.js re-exports it as shortName()). */
export function groupShortName(name) {
    if (typeof name !== 'string' || name === '') return '—';

    const parts = name.split('\\');

    return parts[parts.length - 1] || name;
}

/** "database:default" → "default", or "—" (failures.js re-exports it as queueName()). */
export function groupQueueName(scoped) {
    if (typeof scoped !== 'string') return '—';

    const index = scoped.indexOf(':');

    return index === -1 ? scoped : scoped.slice(index + 1);
}

/**
 * Whether a group's count is a lower bound: the keyed
 * count passed the cap (`count_capped`), or the group holds rows of a
 * truncated fallback scan (`exact: false`).
 */
export function groupCountAtLeast(group) {
    return !!group && (group.count_capped === true || group.exact === false);
}

/**
 * The queues of a group as text: "emails, default", or "emails and more"
 * when the scanned members do not cover the whole group (`queues_complete:
 * false`). `name` maps each "connection:queue" entry (the full entry by
 * default). Repeated names are listed once.
 */
export function groupQueuesText(group, name = entry => entry) {
    const queues = group && Array.isArray(group.queues) ? group.queues.filter(entry => typeof entry === 'string') : [];
    const names = [...new Set(queues.map(name))];
    const more = !!group && group.queues_complete === false;

    if (!names.length) return more ? 'unknown queues' : '—';

    return `${names.join(', ')}${more ? ' and more' : ''}`;
}

/** The queue names of a group without their connection: "emails, default", "emails and more". */
export function groupQueueNames(group) {
    return groupQueuesText(group, groupQueueName);
}

/** The count column: "1,200", "≥ 5,000" for a lower bound (groupCountAtLeast()), or "—" when unknown, never 0. */
export function groupCountText(group) {
    const count = toSeconds(group && group.count);

    if (count === null) return '—';

    return groupCountAtLeast(group) ? `≥ ${count.toLocaleString()}` : count.toLocaleString();
}

/** "TransportException ×27", "E × ≥5,000" for a lower bound, or the bare name when the count is unknown. */
export function groupTimesTitle(group) {
    const count = toSeconds(group && group.count);
    const name = groupShortName(group && group.exception_class);

    if (count === null) return name;

    return `${name} ${groupCountAtLeast(group) ? `× ≥${count.toLocaleString()}` : `×${count.toLocaleString()}`}`;
}

/** The second line of a compact row with columns: "Sync · emails, default" (the short job and the queue names). */
export function groupSubText(group) {
    return `${groupShortName(group && group.job)} · ${groupQueueNames(group)}`;
}

/**
 * The second line of a compact row without columns: "Timed out · Sync ·
 * database:emails", the message (or "No message"), the short job and the
 * caller's queue text; a null `queues` leaves the queue part out.
 */
export function groupLineText(group, queues = null) {
    return [(group && group.message) || 'No message', groupShortName(group && group.job), queues].filter(Boolean).join(' · ');
}
