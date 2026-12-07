/**
 * The history reads of the queue charts (the Queues screen's backlog cards
 * and the Overview's Queue depth chart): how many run at once, the delay
 * before a changed queue set is read, and the parsers of a
 * `GET /api/queues/history` answer. Pure, so Node can test them
 * (tests/js/history.test.js).
 */

import {toSeconds} from './time.js';

/** At most this many history requests are in flight at once. */
export const HISTORY_CONCURRENCY = 4;

/** A change of the queue set loads the new cards after this delay (ms), so a row that drops for one poll costs nothing. */
export const HISTORY_DEBOUNCE_MS = 1500;

/**
 * Run the task functions with at most `limit` in flight, and resolve with
 * their settled results in order (as Promise.allSettled). A task that
 * `stop()` rejects before it starts is skipped as rejected.
 */
export function runLimited(tasks, limit, stop = () => false) {
    const results = new Array(tasks.length);
    let next = 0;

    const worker = () => {
        if (next >= tasks.length) return Promise.resolve();

        const index = next++;

        if (stop()) {
            results[index] = {status: 'rejected', reason: new Error('stopped')};

            return worker();
        }

        return Promise.resolve()
            .then(tasks[index])
            .then(value => { results[index] = {status: 'fulfilled', value}; }, reason => { results[index] = {status: 'rejected', reason}; })
            .then(worker);
    };

    return Promise.all(Array.from({length: Math.min(limit, tasks.length)}, worker)).then(() => results);
}

/**
 * The buckets of a history response with numbers coerced: { at, ready,
 * partial }. A null or non-numeric `ready` stays null (a gap), and a
 * bucket without a valid `at` is dropped (absent, so unknown).
 */
export function historyBuckets(data) {
    return (data && Array.isArray(data.buckets) ? data.buckets : [])
        .map(bucket => ({at: toSeconds(bucket && bucket.at), ready: toSeconds(bucket && bucket.ready), partial: !!(bucket && bucket.partial)}))
        .filter(bucket => bucket.at !== null);
}

/**
 * The history window of a response, { from, to, retentionFrom }, or null.
 */
export function historyWindow(data) {
    const from = toSeconds(data && data.from);
    const to = toSeconds(data && data.to);

    if (from === null || to === null || to <= from) return null;

    return {from, to, retentionFrom: toSeconds(data.retention_from)};
}
