/**
 * The rules of TopClasses (components/ui/TopClasses.vue): the job classes
 * of the past hour that fail most or run slowest, from the normalized
 * `/api/classes?minutes=60` answer (normalizeClasses() of
 * screens/classes/classes.js). Pure, so Node can test them
 * (tests/js/top-classes.test.js).
 *
 * Unknown is never zero: a class whose count is unknown is not ranked, and
 * an empty list never says "no failures" while a count is unknown.
 */

import {formatCount, formatRuntimeMs} from './time.js';

/** The rankings of the card, in the order of its switch. */
export const TOP_CLASSES_BY = Object.freeze(['failures', 'runtime']);

/** The rows of the card. */
export const TOP_CLASSES_LIMIT = 5;

function label(name) {
    const parts = name.split('\\');

    return parts[parts.length - 1] || name;
}

function byName(a, b) {
    if (a.name === b.name) return 0;

    return a.name < b.name ? -1 : 1;
}

function isCount(value) {
    return typeof value === 'number' && Number.isFinite(value);
}

const RANKINGS = {
    failures: {
        keep: entry => isCount(entry.failed) && entry.failed > 0,
        value: entry => entry.failed,
        text: entry => `${entry.complete ? '' : '≥ '}${formatCount(entry.failed)} failed`,
        title: entry => `${entry.complete ? '' : 'at least '}${formatCount(entry.failed)} failed in the past hour`,
    },
    runtime: {
        keep: entry => isCount(entry.runtimeAvgMs) && entry.runtimeAvgMs >= 0,
        value: entry => entry.runtimeAvgMs,
        text: entry => `${formatRuntimeMs(entry.runtimeAvgMs)} avg`,
        title: entry => `Average runtime ${formatRuntimeMs(entry.runtimeAvgMs)} in the past hour`,
    },
};

/**
 * The top rows of a ranking ('failures' or 'runtime'): the classes with a
 * known value, largest first, then by name in byte order; each with its
 * short label, its value text, a full title and the link to its Job
 * classes row. Empty without data or for another ranking.
 */
export function topClassRows(data, by, limit = TOP_CLASSES_LIMIT) {
    const ranking = Object.hasOwn(RANKINGS, by) ? RANKINGS[by] : null;

    if (!ranking || !data || !Array.isArray(data.classes)) return [];

    return data.classes
        .filter(entry => entry && typeof entry.name === 'string' && ranking.keep(entry))
        .sort((a, b) => ranking.value(b) - ranking.value(a) || byName(a, b))
        .slice(0, limit)
        .map(entry => ({
            name: entry.name,
            label: label(entry.name),
            value: ranking.text(entry),
            title: ranking.title(entry),
            to: {path: '/classes', query: {class: entry.name}},
        }));
}

/** The empty state of a ranking: none, none counted while minutes are unknown, or a count that is unknown. */
export function topClassesEmptyText(data, by) {
    const classes = data && Array.isArray(data.classes) ? data.classes : [];
    const unknownMinutes = !!(data && data.unknownMinutes);

    if (by === 'failures') {
        if (classes.some(entry => entry && !isCount(entry.failed))) return 'The failures of the past hour could not be counted.';
        if (unknownMinutes) return 'No failed job was counted in the past hour, and some minutes could not be counted.';

        return 'No failed jobs in the past hour.';
    }

    if (unknownMinutes) return 'No job run was counted in the past hour, and some minutes could not be counted.';

    return 'No job ran in the past hour.';
}

/** The note of a partial read: only the busiest classes were listed, or some minutes are unknown; else null. */
export function topClassesNote(data) {
    if (!data) return null;

    const parts = [];

    if (data.truncated === true) parts.push('Ranked among the busiest classes only.');
    if (data.unknownMinutes) parts.push('Some minutes could not be counted: the counts are lower bounds.');

    return parts.length ? parts.join(' ') : null;
}
