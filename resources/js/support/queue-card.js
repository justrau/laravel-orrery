/**
 * The rules of QueueCard (components/ui/QueueCard.vue): the state of a
 * workload row, its limit footer and its counts. Pure, so Node can test
 * them (tests/js/queue-card.test.js).
 */

import {pauseCommands, pauseLabel, pauseNotes, pauseState} from './pause.js';
import {formatCount, formatDayMinuteZoned, nowSeconds, toSeconds} from './time.js';

/** A number from an API field (numbers can be strings on MySQL and Postgres), or null. */
export function num(value) {
    return toSeconds(value);
}

/**
 * The state of a workload row: { pause, backlogUnknown, overLimit, pill: {
 * key, label }, hint }.
 *
 * `pause` is the pauseState() of the row's causes
 * (support/pause.js). The pill follows the state order of the sidebar:
 *
 * 1. Paused, when a definite cause holds: "Paused", "Paused (connection)",
 *    "Paused (all queues)", "Paused (queue:pause)", "Paused (queue:pause
 *    --all)", or several causes in one label;
 * 2. Backlog unknown (`backlog_unknown`: the backlog read failed), or
 *    "Possibly paused" while a possible cause holds: a possible pause is
 *    never hidden behind the unknown backlog (the card's gauge still says
 *    the backlog could not be read), as on the Queues screen;
 * 3. Over limit (a possible pause never hides it);
 * 4. "Possibly paused" or "Pause state unknown" (the pause is not known off);
 * 5. Workers unknown (no worker count), Workers quiet (every listed
 *    worker is quiet: `quiet_processes` equals `processes`), Worker state
 *    unknown (every worker is quiet or of unknown state, and one is
 *    unknown: `unknown_state_processes`), Running (a live worker), or No
 *    workers.
 *
 * `hint` names what Orrery's actions cannot lift (Laravel's global pause:
 * "Resume with php artisan queue:continue --all"), "possibly paused" and
 * "pause state unknown" when the pill does not name the pause (Backlog
 * unknown, Over limit), and the notes of an unknown part, else null. Unknown is never "not paused", "Running" or "No
 * workers"; a missing row is "Unknown".
 */
export function queueState(row) {
    const pause = pauseState(row);
    const backlogUnknown = !!(row && row.backlog_unknown === true);
    const overLimit = !!(row && row.over_limit === true);
    const workers = num(row && row.processes);
    const quiet = num(row && row.quiet_processes);
    const unknownState = num(row && row.unknown_state_processes);
    let pill;

    if (!row) {
        pill = {key: 'unknown', label: 'Unknown'};
    } else if (pause.paused) {
        pill = {key: 'paused', label: pauseLabel(pause)};
    } else if (backlogUnknown) {
        // A possible pause is never hidden behind the unknown backlog (rollback-mode SQLite: neither is read).
        pill = {key: 'unknown', label: pause.possible.length ? pauseLabel(pause) : 'Backlog unknown'};
    } else if (overLimit) {
        pill = {key: 'over', label: 'Over limit'};
    } else if (!pause.knownOff) {
        pill = {key: 'unknown', label: pause.possible.length ? pauseLabel(pause) : 'Pause state unknown'};
    } else if (workers === null) {
        pill = {key: 'unknown', label: 'Workers unknown'};
    } else if (workers > 0 && quiet === workers) {
        pill = {key: 'quiet', label: 'Workers quiet'};
    } else if (workers > 0 && unknownState > 0 && (quiet ?? 0) + unknownState === workers) {
        pill = {key: 'unknown', label: 'Worker state unknown'};
    } else if (workers > 0) {
        pill = {key: 'running', label: 'Running'};
    } else {
        pill = {key: 'idle', label: 'No workers'};
    }

    // A pill that does not name the pause (Backlog unknown, Over limit) leaves it to the hint, as the Queues detail does.
    const pillHidesPause = row && !pause.knownOff && (pill.key === 'over' || pill.label === 'Backlog unknown');
    const hints = [
        ...pauseCommands(pause).map(command => `Resume with ${command}`),
        ...(pillHidesPause ? [pause.possible.length ? 'possibly paused' : null, pause.pausedUnknown ? 'pause state unknown' : null] : []).filter(Boolean),
        ...pauseNotes(pause).filter(note => note !== 'pause state unknown' && note !== 'possibly paused (queue:pause)'),
    ];
    const hint = row && hints.length ? hints.join(' · ') : null;

    return {pause, backlogUnknown, overLimit, pill, hint};
}

/**
 * "at least since 09:17 GMT+3" or "since 09:17 GMT+3" (with the date for a
 * start before `now`'s day), or null without a start.
 */
export function overLimitSinceText(row, now = nowSeconds()) {
    const since = num(row && row.over_limit_since);

    if (since === null) return null;

    return `${row.over_limit_since_censored === true ? 'at least since' : 'since'} ${formatDayMinuteZoned(since, now)}`;
}

/**
 * The card footer: "Over limit since 09:17 GMT+3" (amber), "Over limit" without a
 * start, "Within limit", "No limit" for a threshold of 0, or "Limit state
 * unknown" when the backlog or the limit state is unknown (`over_limit:
 * null`, `backlog_unknown`), never "Within limit".
 */
export function limitFooter(row, now = nowSeconds()) {
    if (row && row.over_limit === true) {
        const since = overLimitSinceText(row, now);

        return {tone: 'over', text: since ? `Over limit ${since}` : 'Over limit'};
    }

    const threshold = num(row && row.threshold);

    if (threshold !== null && threshold === 0) return {tone: 'plain', text: 'No limit'};

    if (!row || row.backlog_unknown === true || row.over_limit !== false || threshold === null) {
        return {tone: 'plain', text: 'Limit state unknown'};
    }

    return {tone: 'plain', text: 'Within limit'};
}

/** A count for a card or a notice: "1,204", or "—" when unknown. */
export function countOf(value) {
    const number = num(value);

    return number === null ? '—' : formatCount(number);
}
