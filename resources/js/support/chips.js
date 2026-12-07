/**
 * The tone and label rules of StatusChip (components/ui/StatusChip.vue).
 * Pure, so Node can test them (tests/js/chips.test.js).
 *
 * Unknown is never running: a status, state or tone that is not known
 * shows neutral, without the running dot and never in a state colour.
 */

/** The tones a chip can have. */
const CHIP_TONES = ['neutral', 'accent', 'success', 'warning', 'danger'];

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
    const chip = Object.hasOwn(JOB_STATUS_CHIPS, status) ? JOB_STATUS_CHIPS[status] : null;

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
 * an icon; Unknown, No workers, every other key and a pill without a label
 * are neutral ("Unknown" without a label).
 */
export function queueStateChip(pill) {
    const labelled = pill && typeof pill.label === 'string' && pill.label !== '';
    const look = labelled && Object.hasOwn(QUEUE_STATE_CHIPS, pill.key) ? QUEUE_STATE_CHIPS[pill.key] : QUEUE_STATE_OTHER;
    const label = labelled ? pill.label : 'Unknown';

    return {tone: look.tone, label, dot: look.dot, icon: look.icon ? {...look.icon} : null, plain: look.plain};
}

const INSPECTOR_STATE_CHIPS = {
    running: {tone: 'success', filled: true},
    over: {tone: 'warning', filled: false},
    quiet: {tone: 'warning', filled: false},
};

/**
 * The chip of the queue inspector's state (`queueState()` of
 * screens/queues/queues.js, {kind, label}): {tone, label, filled}. Running
 * has the filled success look; Over limit and Workers quiet are warning;
 * Paused, No workers, Unknown, every other kind and a state without a
 * label are neutral ("Unknown" without a label).
 */
export function inspectorStateChip(state) {
    const labelled = state && typeof state.label === 'string' && state.label !== '';
    const look = labelled && Object.hasOwn(INSPECTOR_STATE_CHIPS, state.kind) ? INSPECTOR_STATE_CHIPS[state.kind] : {tone: 'neutral', filled: false};

    return {tone: look.tone, label: labelled ? state.label : 'Unknown', filled: look.filled};
}
