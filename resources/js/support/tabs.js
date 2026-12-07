/**
 * The rules of Tabs (components/ui/Tabs.vue): the items of a row of tabs,
 * of a pressed switch or of view links, with an optional count and status
 * dot. Pure, so Node can test them (tests/js/tabs.test.js).
 */

function hasKey(item) {
    return !!item && (typeof item.key === 'string' || typeof item.key === 'number');
}

/**
 * The items, normalized: `{key, label, count, tone, to, active}`. `count`
 * is text or null (0 stays "0"), `tone` names a status dot, `to` is a
 * router location for a link. The active item is the one whose key is
 * `active` exactly. Items without a key are left out.
 */
export function tabItems(items, active) {
    return (Array.isArray(items) ? items : []).filter(hasKey).map(item => ({
        key: item.key,
        label: typeof item.label === 'string' && item.label !== '' ? item.label : String(item.key),
        count: item.count === null || item.count === undefined || item.count === '' ? null : String(item.count),
        tone: typeof item.tone === 'string' && item.tone !== '' ? item.tone : null,
        to: item.to || null,
        active: item.key === active,
    }));
}

/**
 * The kind of the row: `links` when an item links to another page (a link
 * is never a tab: the current one carries aria-current), else `pressed`
 * (a group of toggle buttons) or `tabs` (a tablist), as asked; `tabs` for
 * any other request.
 */
export function tabsKind(items, kind) {
    if ((Array.isArray(items) ? items : []).some(item => item && item.to)) return 'links';

    return kind === 'pressed' ? 'pressed' : 'tabs';
}
