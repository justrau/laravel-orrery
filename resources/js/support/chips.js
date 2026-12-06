/**
 * The tone and label rules of StatusChip (components/ui/StatusChip.vue).
 * Pure, so Node can test them (tests/js/chips.test.js).
 *
 * Unknown is never running: a status, state or tone that is not known
 * shows neutral, without the running dot and never in a state colour.
 */

/** The tones a chip can have. */
export const CHIP_TONES = ['neutral', 'accent', 'success', 'warning', 'danger'];

/** A known tone, or neutral for every other value. */
export function chipTone(tone) {
    return CHIP_TONES.includes(tone) ? tone : 'neutral';
}

const JOB_STATUS_CHIPS = {
    pending: {label: 'Pending', tone: 'neutral'},
    reserved: {label: 'Running', tone: 'accent'},
    completed: {label: 'Completed', tone: 'success'},
    failed: {label: 'Failed', tone: 'danger'},
    retrying: {label: 'Retrying', tone: 'warning'},
    unknown: {label: 'Unknown', tone: 'neutral'},
};

/**
 * The chip of a job status: {label, tone}. A silenced completion says so;
 * a status that is not known is neutral with its raw text, or "Status
 * unknown" without one.
 */
export function jobStatusChip(status, silenced = false) {
    const chip = JOB_STATUS_CHIPS[status];

    if (!chip) return {label: typeof status === 'string' && status !== '' ? status : 'Status unknown', tone: 'neutral'};

    return status === 'completed' && silenced === true ? {label: 'Completed · silenced', tone: chip.tone} : {...chip};
}

const QUEUE_STATE_CHIPS = {
    running: {tone: 'success', dot: true, icon: null, plain: true},
    quiet: {tone: 'warning', dot: true, icon: null, plain: true},
    over: {tone: 'warning', dot: false, icon: {name: 'warning-small', size: 10}, plain: false},
    paused: {tone: 'neutral', dot: false, icon: {name: 'paused-small', size: 12}, plain: false},
};

const QUEUE_STATE_OTHER = {tone: 'neutral', dot: false, icon: null, plain: false};

/**
 * The chip of a queue card's state pill (`queueState().pill`, {key, label}
 * of screens/overview/overview.js): {tone, label, dot, icon, plain}. Running
 * and Workers quiet are plain text with a dot; Over limit and Paused carry
 * an icon; Unknown, No workers and every other key are neutral.
 */
export function queueStateChip(pill) {
    const look = (pill && QUEUE_STATE_CHIPS[pill.key]) || QUEUE_STATE_OTHER;
    const label = pill && typeof pill.label === 'string' && pill.label !== '' ? pill.label : 'Unknown';

    return {tone: look.tone, label, dot: look.dot, icon: look.icon ? {...look.icon} : null, plain: look.plain};
}
