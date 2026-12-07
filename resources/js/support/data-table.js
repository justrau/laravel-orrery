/**
 * The rules of DataTable (components/ui/DataTable.vue): columns, cell text,
 * titles and tones, row keys. Pure, so Node can test them
 * (tests/js/data-table.test.js).
 *
 * A column is a key, or {key, label?, note?, flex?, align?, numeric?, clip?,
 * strong?, text?, title?, tone?}. `text`, `title` and `tone` are functions of
 * the row (`tone` can also be a fixed `muted`, `danger` or `unknown`).
 */

/** The classes of a column's cells: `end` (with `align: 'end'` or `numeric`), `numeric`, `clip`, `strong`. */
function cellClasses(column) {
    const names = ['o-table__cell'];

    if (column.align === 'end' || column.numeric === true) names.push('o-table__cell--end');

    for (const name of ['numeric', 'clip', 'strong']) {
        if (column[name] === true) names.push(`o-table__cell--${name}`);
    }

    return names.join(' ');
}

/**
 * The columns, normalized: {key, label, note, flex, classes, text, title,
 * tone}; a column without a key is left out.
 */
export function tableColumns(columns) {
    return (Array.isArray(columns) ? columns : [])
        .map(column => (typeof column === 'string' ? {key: column} : column))
        .filter(column => !!column && typeof column.key === 'string' && column.key !== '')
        .map(column => ({
            key: column.key,
            label: column.label || column.key,
            note: column.note || null,
            flex: column.flex || null,
            classes: cellClasses(column),
            text: typeof column.text === 'function' ? column.text : row => row[column.key],
            title: column.title,
            tone: column.tone,
        }));
}

function read(rule, row) {
    const value = typeof rule === 'function' ? rule(row) : rule;

    return value === undefined || value === '' ? null : value;
}

/**
 * The cells of a row: {column, text, title, tone}. An unknown value (null,
 * absent, empty or not a finite number) shows "—", never 0 or an empty cell.
 */
export function tableCells(columns, row) {
    return columns.map(column => {
        const value = column.text(row);
        const known = typeof value === 'number' ? Number.isFinite(value) : value !== null && value !== undefined && value !== '';

        return {column, text: known ? String(value) : '—', title: read(column.title, row), tone: read(column.tone, row)};
    });
}

/**
 * A row's key: its field `key`, or the result of the function `key`; else
 * `#` and its index, so a row without a key never takes another row's real
 * numeric key.
 */
export function tableRowKey(row, key, index) {
    const value = !row ? null : typeof key === 'function' ? key(row) : row[key];

    return value === undefined || value === null || value === '' ? `#${index}` : value;
}
