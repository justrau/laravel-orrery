/**
 * The rules of FactList (components/ui/FactList.vue): a list of label and
 * value pairs, in one or two columns, with links, a copy button, notes and
 * sources. Pure, so Node can test them (tests/js/facts.test.js).
 *
 * A fact is {key?, label, value, to?, copy?, copyLabel?, note?, caption?,
 * source?, mono?, title?, labelTitle?, hint?, attrs?}. The caller builds the
 * value text; an unknown value shows "—", never 0.
 */

function text(value) {
    return typeof value === 'string' && value !== '' ? value : null;
}

/** The value text: the caller's text, a number as written, or "—" when unknown. */
function valueText(value) {
    if (typeof value === 'number') return Number.isFinite(value) ? String(value) : '—';

    return text(value) || '—';
}

/**
 * The facts, normalized: `{key, label, value, to, copy, note, caption,
 * source, mono, title, labelTitle, hint, attrs}`. `key` is the fact's key or
 * its label. `copy` is the copy button's label (the caller's `copyLabel`, or
 * "Copy"), and only for a known value: a copy of "—" is never offered. Facts
 * without a label are left out.
 */
export function factItems(facts) {
    return (Array.isArray(facts) ? facts : []).filter(fact => !!fact && text(fact.label) !== null).map(fact => {
        const value = valueText(fact.value);

        return {
            key: fact.key === undefined || fact.key === null ? fact.label : fact.key,
            label: fact.label,
            value,
            to: fact.to || null,
            copy: fact.copy && value !== '—' ? (text(fact.copyLabel) || 'Copy') : null,
            note: text(fact.note),
            caption: text(fact.caption),
            source: text(fact.source),
            mono: fact.mono === true,
            title: text(fact.title),
            labelTitle: text(fact.labelTitle),
            hint: text(fact.hint),
            attrs: fact.attrs && typeof fact.attrs === 'object' ? fact.attrs : {},
        };
    });
}

/**
 * The columns: the facts before `split` and the rest (both columns even when
 * the second is empty), or one column when `split` is not a whole number
 * above 0.
 */
export function factColumns(facts, split) {
    const list = Array.isArray(facts) ? facts : [];

    if (!Number.isInteger(split) || split < 1) return [list];

    return [list.slice(0, split), list.slice(split)];
}

/**
 * The copy button of a fact: its label, and the status text after a copy
 * of this fact ("Copied", "Copy failed"); `copied` is `{what, ok}` with the
 * key of the copied fact, or null.
 */
export function copyState(fact, copied) {
    const label = fact && fact.copy ? fact.copy : 'Copy';

    if (!fact || !copied || copied.what !== fact.key) return {label, status: null};

    const status = copied.ok ? 'Copied' : 'Copy failed';

    return {label: status, status};
}
