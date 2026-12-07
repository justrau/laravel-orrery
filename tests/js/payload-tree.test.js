// Tests of resources/js/support/payload-tree.js.

import {test} from 'node:test';
import assert from 'node:assert/strict';

import {
    formatBytes,
    keyText,
    markerText,
    treeNode,
    treeSummary,
    visibleChildren,
    visibleText,
} from '../../resources/js/support/payload-tree.js';

// Rejects: bytes shown without a unit, and an unknown size shown as 0.
test('formatBytes sizes a byte count', () => {
    assert.equal(formatBytes(512), '512 B');
    assert.equal(formatBytes(18637), '18.2 KB');
    assert.equal(formatBytes(1468006), '1.4 MB');
    assert.equal(formatBytes(null), '—');
});

// Rejects: a marker shown as raw JSON, a size in characters, and a reason without its words.
test('markerText words every omitted and unavailable marker', () => {
    assert.equal(markerText({omitted: 'too_large', bytes: 1677722}), 'Too large to show · 1.6 MB');
    assert.equal(markerText({omitted: 'string_too_large', bytes: 1468006}), 'Omitted · string too large · 1.4 MB');
    assert.equal(markerText({omitted: 'nested_serialized', bytes: 300}), 'Omitted · a nested serialized value that could not be read · 300 B');
    assert.equal(markerText({omitted: 'hidden_context'}), 'Hidden context · not shown');
    assert.equal(markerText({omitted: 'response_budget', bytes: 3000000}), 'Omitted · over the 2 MB response budget · 2.9 MB');
    assert.equal(markerText({omitted: 'new_reason'}), 'Omitted · new_reason');
    assert.equal(markerText({unavailable: 'limit', limit: 'work'}), 'Not shown · the work limit was reached');
    assert.equal(markerText({unavailable: 'unsupported'}), 'Not shown · a value Orrery does not read');
    assert.equal(markerText({unavailable: 'unknown_format'}), 'Not shown · an unknown format');
    assert.equal(markerText({unavailable: 'invalid_json'}), 'Not shown · not valid JSON');
    assert.equal(markerText({unavailable: 'error'}), 'Not shown · it could not be read');
    assert.equal(markerText({closure: true}), 'Closure · not shown');
    assert.equal(markerText({encrypted: true}), 'Encrypted · not shown');
    assert.equal(markerText({ref: 3}), 'Reference to value #3 · not expanded');
    assert.equal(markerText({binary: 2048}), 'Binary data · 2.0 KB');
    assert.equal(markerText({class: 'ArrayObject', custom: true, bytes: 212}), 'ArrayObject · custom serialization · 212 B, not parsed');
    assert.equal(markerText({class: 'Array\u202EObject', custom: true, bytes: 212}), 'Array\\u202EObject · custom serialization · 212 B, not parsed', 'a class name is job data');
    assert.equal(markerText({a: 1}), null);
});

// Rejects: a parser output node read as a plain map (the tree would show "array"/"properties" keys), a natural object that only looks partly like a marker read as one, a redacted value shown as a string, and a nested serialized value without its flag.
test('treeNode classifies the data-only projection', () => {
    assert.deepEqual(treeNode(null), {kind: 'scalar', text: 'null', type: 'null'});
    assert.deepEqual(treeNode(5), {kind: 'scalar', text: '5', type: 'number'});
    assert.deepEqual(treeNode(false), {kind: 'scalar', text: 'false', type: 'boolean'});
    assert.deepEqual(treeNode('INF'), {kind: 'string', text: 'INF'});
    assert.deepEqual(treeNode('[redacted]'), {kind: 'redacted', text: '[redacted]'});
    assert.deepEqual(treeNode('[redaction failed]'), {kind: 'redaction_failed', text: '[redaction failed]'});
    assert.deepEqual(treeNode({enum: 'App\\Enums\\Currency::EUR'}), {kind: 'enum', text: 'App\\Enums\\Currency::EUR'});
    assert.deepEqual(treeNode({closure: true}), {kind: 'marker', text: 'Closure · not shown'});
    assert.deepEqual(treeNode({ref: 2}), {kind: 'marker', text: 'Reference to value #2 · not expanded'});

    const array = treeNode({array: [{key: 0, value: 'a'}, {key: 'b', value: {array: []}}]});
    assert.equal(array.kind, 'container');
    assert.equal(array.shape, 'array');
    assert.deepEqual(array.children.map(child => child.key), ['0', 'b']);
    assert.equal(array.children[1].value.array.length, 0);

    const object = treeNode({class: 'App\\Jobs\\SendInvoice', properties: [
        {name: 'apiToken', visibility: 'private', declared_in: 'App\\Jobs\\SendInvoice', value: '[redacted]'},
        {name: 'tries', visibility: 'public', value: 5},
    ]});
    assert.equal(object.kind, 'container');
    assert.equal(object.shape, 'object');
    assert.equal(object.className, 'App\\Jobs\\SendInvoice');
    assert.deepEqual(object.children[0], {key: 'apiToken', visibility: 'private', declaredIn: 'App\\Jobs\\SendInvoice', value: '[redacted]'});
    assert.deepEqual(object.children[1], {key: 'tries', visibility: 'public', declaredIn: null, value: 5});

    const serialized = treeNode({serialized: {array: [{key: 0, value: 1}]}});
    assert.equal(serialized.kind, 'container');
    assert.equal(serialized.serialized, true);

    const list = treeNode([1, 2]);
    assert.equal(list.shape, 'list');
    assert.deepEqual(list.children.map(child => child.key), ['0', '1']);

    const map = treeNode({job: 'X', data: {command: 1}});
    assert.equal(map.shape, 'map');
    assert.deepEqual(map.children.map(child => child.key), ['job', 'data']);

    assert.equal(treeNode({closure: true, extra: 1}).shape, 'map', 'a marker needs its exact keys');
    assert.equal(treeNode({array: 'not a list'}).shape, 'map');
    assert.equal(treeNode({class: 'X', properties: [], more: 1}).shape, 'map');
});

// Rejects: an array key marker shown as JSON, and a numeric key shown as a number type.
test('keyText shows a key as text, a key marker in words', () => {
    assert.equal(keyText('name'), 'name');
    assert.equal(keyText(3), '3');
    assert.equal(keyText({binary: 4}), '(binary key · 4 B)');
    assert.equal(keyText({omitted: 'string_too_large', bytes: 70000}), '(key not shown)');
    assert.equal(keyText(null), '(key)');
});

// Rejects: a collapsed container without its size, a ModelIdentifier shown without its model and id, and an object summary without the class.
test('treeSummary sums up a container in one line', () => {
    assert.equal(treeSummary(treeNode({class: 'App\\X', properties: [{name: 'a', visibility: 'public', value: 1}]})), 'object · 1 property');
    assert.equal(treeSummary(treeNode({array: [{key: 0, value: 1}, {key: 1, value: 2}]})), 'array · 2 items');
    assert.equal(treeSummary(treeNode([])), 'list · 0 items');
    assert.equal(treeSummary(treeNode({a: 1, b: 2, c: 3})), '3 keys');
    assert.equal(treeSummary(treeNode({class: 'Illuminate\\Contracts\\Database\\ModelIdentifier', properties: [
        {name: 'class', visibility: 'public', value: 'App\\Models\\Invoice'},
        {name: 'id', visibility: 'public', value: 20412},
        {name: 'relations', visibility: 'public', value: {array: []}},
    ]})), 'App\\Models\\Invoice #20412');
    assert.equal(treeSummary(treeNode(1)), null);
});

// Rejects: an integer beyond 2^53 that the server sends as text ({integer}) drawn as a map or a string instead of the
// exact number, the same marker lost in an array key and in the ModelIdentifier summary, and a marker with other
// keys or a non-numeric text read as a number.
test('an exact integer marker draws as its digits', () => {
    assert.deepEqual(treeNode({integer: '1234567890123456789'}), {kind: 'scalar', text: '1234567890123456789', type: 'number'});
    assert.deepEqual(treeNode({integer: '-9223372036854775808'}), {kind: 'scalar', text: '-9223372036854775808', type: 'number'});
    assert.equal(treeNode({integer: '12a'}).kind, 'container');
    assert.equal(treeNode({integer: '1', extra: 1}).kind, 'container');
    assert.equal(keyText({integer: '9007199254740993'}), '9007199254740993');
    assert.equal(treeSummary(treeNode({class: 'Illuminate\\Contracts\\Database\\ModelIdentifier', properties: [
        {name: 'class', visibility: 'public', value: 'App\\Models\\Invoice'},
        {name: 'id', visibility: 'public', value: {integer: '1234567890123456789'}},
    ]})), 'App\\Models\\Invoice #1234567890123456789');
});

// Rejects: a long array rendered whole (thousands of rows at once), and a "show more" that skips or repeats children.
test('visibleChildren pages a long container', () => {
    assert.deepEqual(visibleChildren(10, 200), {count: 10, more: 0});
    assert.deepEqual(visibleChildren(1000, 200), {count: 200, more: 800});
    assert.deepEqual(visibleChildren(1000, 1200), {count: 1000, more: 0});
    assert.deepEqual(visibleChildren(-1, 200), {count: 0, more: 0});
});

// Rejects: a bidi override or another invisible format character drawn as it is (it can reorder or hide the text around it), and a text without one changed.
test('visibleText escapes bidi and format control characters', () => {
    assert.equal(visibleText('invoice\u202Efdp.exe'), 'invoice\\u202Efdp.exe');
    assert.equal(visibleText('a\u2066b\u2069c\u200E\u200F'), 'a\\u2066b\\u2069c\\u200E\\u200F');
    assert.equal(visibleText('\u202A\u202B\u202C\u202D'), '\\u202A\\u202B\\u202C\\u202D');
    assert.equal(visibleText('plain ąčę → ok'), 'plain ąčę → ok');
    assert.equal(treeNode('x\u202Ey').text, 'x\\u202Ey');
    assert.equal(treeNode({k: 1}).children[0].key, 'k');
    assert.equal(treeNode({['a\u202E']: 1}).children[0].key, 'a\\u202E');
    assert.equal(treeNode({array: [{key: 'b\u2067', value: 1}]}).children[0].key, 'b\\u2067');
    assert.equal(treeNode({class: 'X\u202E', properties: [{name: 'p\u202D', visibility: 'public', value: 1}]}).className, 'X\\u202E');
    assert.equal(treeNode({class: 'X', properties: [{name: 'p\u202D', visibility: 'public', value: 1}]}).children[0].key, 'p\\u202D');
    assert.equal(treeNode({enum: 'E::\u202EA'}).text, 'E::\\u202EA');
    assert.equal(visibleText('a\u061Cb'), 'a\\u061Cb', 'the Arabic letter mark is a bidi control too');
    assert.equal(treeNode({class: 'X', properties: [{name: 'p', visibility: 'private', declared_in: 'Y\u202E', value: 1}]}).children[0].declaredIn, 'Y\\u202E');
    assert.equal(treeSummary(treeNode({class: 'Illuminate\\Contracts\\Database\\ModelIdentifier', properties: [
        {name: 'class', visibility: 'public', value: 'App\\M\u202Eodel'},
        {name: 'id', visibility: 'public', value: 'a\u2066b'},
    ]})), 'App\\M\\u202Eodel #a\\u2066b');
    assert.equal(visibleText(null), null);
});

// Rejects: the server's wrapper of a natural object (JobProjection::natural()) drawn as a map with one key
// "map" instead of the object it wraps, real data {"ref": 48213} inside it drawn as a marker, and an
// object that has a "map" key next to another key read as a wrapper.
test('treeNode unwraps a natural object that the server wrapped', () => {
    const node = treeNode({map: {ref: 48213}});

    assert.equal(node.kind, 'container');
    assert.equal(node.shape, 'map');
    assert.deepEqual(node.children.map(child => [child.key, child.value]), [['ref', 48213]]);
    assert.equal(treeNode(node.children[0].value).kind, 'scalar');

    // The server's form of the natural {"map": {"ref": 1}}: both objects have only shape keys, so both are wrapped.
    const own = treeNode({map: {map: {map: {ref: 1}}}});

    assert.deepEqual(own.children.map(child => child.key), ['map']);
    assert.deepEqual(treeNode(own.children[0].value).children.map(child => [child.key, child.value]), [['ref', 1]]);
    assert.deepEqual(treeNode({map: 1, other: 2}).children.map(child => child.key), ['map', 'other']);
    assert.equal(treeNode({ref: 48213}).kind, 'marker');
});
