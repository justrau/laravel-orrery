/**
 * The rules of PayloadTree (components/ui/PayloadTree.vue): the tree of
 * one value of the data-only projection (the command, the payload envelope
 * or the context of a job), the words of a value that is not shown, and
 * the paging of a long container. Pure, so Node can test them
 * (tests/js/payload-tree.test.js).
 */

import {formatCount} from './time.js';

function isNumber(value) {
    return typeof value === 'number' && Number.isFinite(value);
}

function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function plural(count, one, many) {
    return count === 1 ? `1 ${one}` : `${formatCount(count)} ${many}`;
}

/** A byte count: "512 B", "18.2 KB", "1.4 MB"; unknown is "—". */
export function formatBytes(bytes) {
    if (!isNumber(bytes) || bytes < 0) return '—';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1048576) return `${(bytes / 1024).toFixed(1)} KB`;

    return `${(bytes / 1048576).toFixed(1)} MB`;
}

/** An integer beyond ±(2^53 − 1), which the server sends as its decimal digits: {"integer": "1234567890123456789"}. */
function isExactInteger(value) {
    return isObject(value) && keysAre(value, ['integer']) && typeof value.integer === 'string' && /^-?\d+$/.test(value.integer);
}

function keysAre(value, keys) {
    const own = Object.keys(value).sort();

    return own.length === keys.length && keys.slice().sort().every((key, index) => own[index] === key);
}

function keysWithin(value, required, optional) {
    const own = Object.keys(value);

    return required.every(key => own.includes(key)) && own.every(key => required.includes(key) || optional.includes(key));
}

const OMITTED = {
    too_large: 'Too large to show',
    string_too_large: 'Omitted · string too large',
    nested_serialized: 'Omitted · a nested serialized value that could not be read',
    hidden_context: 'Hidden context · not shown',
    response_budget: 'Omitted · over the 2 MB response budget',
};

const UNAVAILABLE = {
    unsupported: 'Not shown · a value Orrery does not read',
    unknown_format: 'Not shown · an unknown format',
    invalid_json: 'Not shown · not valid JSON',
    error: 'Not shown · it could not be read',
};

/**
 * The words of a marker that stands for a value that is not shown: omitted
 * (with its reason and size), unavailable (with its reason or limit), a
 * closure, an encrypted command, a reference, binary data, or a custom
 * serialization. Null when the value is not a marker. A marker has exactly
 * its keys, so a natural object that only looks partly like one stays data.
 */
export function markerText(value) {
    if (!isObject(value)) return null;

    if (keysWithin(value, ['omitted'], ['bytes']) && typeof value.omitted === 'string') {
        const text = OMITTED[value.omitted] || `Omitted · ${value.omitted}`;

        return isNumber(value.bytes) ? `${text} · ${formatBytes(value.bytes)}` : text;
    }

    if (keysWithin(value, ['unavailable'], ['limit']) && typeof value.unavailable === 'string') {
        if (value.unavailable === 'limit') return `Not shown · the ${typeof value.limit === 'string' ? value.limit : 'size'} limit was reached`;

        return UNAVAILABLE[value.unavailable] || `Not shown · ${value.unavailable}`;
    }

    if (keysAre(value, ['closure']) && value.closure === true) return 'Closure · not shown';
    if (keysAre(value, ['encrypted']) && value.encrypted === true) return 'Encrypted · not shown';
    if (keysAre(value, ['ref']) && isNumber(value.ref)) return `Reference to value #${value.ref} · not expanded`;
    if (keysAre(value, ['binary']) && isNumber(value.binary)) return `Binary data · ${formatBytes(value.binary)}`;

    if (keysAre(value, ['bytes', 'class', 'custom']) && value.custom === true && typeof value.class === 'string') {
        return `${visibleText(value.class)} · custom serialization · ${formatBytes(value.bytes)}, not parsed`;
    }

    return null;
}

function isEntryList(list, keyName) {
    return Array.isArray(list) && list.every(entry => isObject(entry) && keyName in entry && 'value' in entry);
}

/**
 * One value of the projection as a tree node:
 * - `scalar` (null, a bool, a number; also `{"integer": "<digits>"}`, an
 *   integer beyond ±(2^53 − 1) that the server sends as text so it stays
 *   exact), `string`, `redacted`
 *   ("[redacted]"), `redaction_failed` ("[redaction failed]"), `enum`,
 *   `marker` (markerText());
 * - `container` with `shape`: `array` (the parser's {"array": [{key,
 *   value}]}), `object` ({"class", "properties": [{name, visibility,
 *   declared_in?, value}]}), `list` (a JSON array) or `map` (a JSON object);
 *   each child `{key, visibility?, declaredIn?, value}`; a natural object
 *   with only the keys of these shapes comes wrapped as `{"map": {...}}` and
 *   is drawn as the map it wraps;
 * - `serialized: true` on the node of a string that held a serialized value.
 */
export function treeNode(value) {
    if (value === null || value === undefined) return {kind: 'scalar', text: 'null', type: 'null'};
    if (typeof value === 'boolean') return {kind: 'scalar', text: String(value), type: 'boolean'};
    if (typeof value === 'number') return {kind: 'scalar', text: String(value), type: 'number'};

    if (typeof value === 'string') {
        if (value === '[redacted]') return {kind: 'redacted', text: value};
        if (value === '[redaction failed]') return {kind: 'redaction_failed', text: value};

        return {kind: 'string', text: visibleText(value)};
    }

    if (Array.isArray(value)) {
        return {kind: 'container', shape: 'list', className: null, serialized: false, children: value.map((item, index) => ({key: String(index), visibility: null, declaredIn: null, value: item}))};
    }

    if (!isObject(value)) return {kind: 'string', text: String(value)};

    // A natural JSON object with only the keys of a projection shape, wrapped by the server (JobProjection::natural()).
    if (keysAre(value, ['map']) && isObject(value.map)) {
        return {
            kind: 'container', shape: 'map', className: null, serialized: false,
            children: Object.keys(value.map).map(key => ({key: visibleText(key), visibility: null, declaredIn: null, value: value.map[key]})),
        };
    }

    const marker = markerText(value);

    if (marker !== null) return {kind: 'marker', text: marker};

    if (isExactInteger(value)) return {kind: 'scalar', text: value.integer, type: 'number'};

    if (keysAre(value, ['enum']) && typeof value.enum === 'string') return {kind: 'enum', text: visibleText(value.enum)};

    if (keysAre(value, ['serialized'])) return {...treeNode(value.serialized), serialized: true};

    if (keysAre(value, ['array']) && isEntryList(value.array, 'key')) {
        return {
            kind: 'container', shape: 'array', className: null, serialized: false,
            children: value.array.map(entry => ({key: keyText(entry.key), visibility: null, declaredIn: null, value: entry.value})),
        };
    }

    if (keysAre(value, ['class', 'properties']) && typeof value.class === 'string' && isEntryList(value.properties, 'name')) {
        return {
            kind: 'container', shape: 'object', className: visibleText(value.class), serialized: false,
            children: value.properties.map(property => ({
                key: keyText(property.name),
                visibility: typeof property.visibility === 'string' ? property.visibility : null,
                declaredIn: typeof property.declared_in === 'string' ? visibleText(property.declared_in) : null,
                value: property.value,
            })),
        };
    }

    return {
        kind: 'container', shape: 'map', className: null, serialized: false,
        children: Object.keys(value).map(key => ({key: visibleText(key), visibility: null, declaredIn: null, value: value[key]})),
    };
}

const FORMAT_CONTROLS = /[\u061C\u200E\u200F\u202A-\u202E\u2066-\u2069]/g;

/**
 * A text of job data with its bidi and format control characters (U+061C,
 * U+200E, U+200F, U+202A–U+202E, U+2066–U+2069) shown escaped as `\u202E`: drawn
 * as they are, they can reorder or hide the text around them.
 */
export function visibleText(text) {
    if (typeof text !== 'string') return text;

    return text.replace(FORMAT_CONTROLS, character => `\\u${character.charCodeAt(0).toString(16).toUpperCase().padStart(4, '0')}`);
}

/** An array key or a property name as text; a key marker in words. */
export function keyText(key) {
    if (typeof key === 'string') return visibleText(key);
    if (isNumber(key)) return String(key);
    if (isExactInteger(key)) return key.integer;
    if (isObject(key) && keysAre(key, ['binary']) && isNumber(key.binary)) return `(binary key · ${formatBytes(key.binary)})`;
    if (isObject(key) && 'omitted' in key) return '(key not shown)';

    return '(key)';
}

/** The one-line summary of a container; a ModelIdentifier names its model and id. */
export function treeSummary(node) {
    if (!node || node.kind !== 'container') return null;

    const count = node.children.length;

    if (node.shape === 'object') {
        if (/(^|\\)ModelIdentifier$/.test(node.className)) {
            const field = name => {
                const child = node.children.find(entry => entry.key === name);

                return child ? child.value : undefined;
            };
            const model = field('class');
            const rawId = field('id');
            const id = isExactInteger(rawId) ? rawId.integer : rawId;

            if (typeof model === 'string' && (typeof id === 'string' || isNumber(id))) return `${visibleText(model)} #${visibleText(String(id))}`;
        }

        return `object · ${plural(count, 'property', 'properties')}`;
    }

    if (node.shape === 'array') return `array · ${plural(count, 'item', 'items')}`;
    if (node.shape === 'list') return `list · ${plural(count, 'item', 'items')}`;

    return plural(count, 'key', 'keys');
}

/** How many children of a long container are drawn now, and how many wait behind "Show more". */
export function visibleChildren(total, shown) {
    const all = Math.max(0, isNumber(total) ? total : 0);
    const count = Math.min(all, Math.max(0, shown));

    return {count, more: all - count};
}
