/**
 * The value rule of StatTiles (components/ui/StatTiles.vue).
 * Pure, so Node can test it (tests/js/tiles.test.js).
 *
 * A tile is {key, label, value, atLeast?, unknown?, tone?, wide?}. `value`
 * is a count (a number, formatted with grouping) or a text the caller made.
 */

import {formatCount} from './time.js';

/**
 * The value text of a tile: "1,200", the caller's text, "≥ 1,000" for a
 * lower bound, or "—" when the value is unknown (null, absent, not finite,
 * or `unknown`). An unknown value is never 0.
 */
export function tileText(tile) {
    if (!tile || tile.unknown === true) return '—';

    const {value} = tile;
    let text = null;

    if (typeof value === 'number') text = Number.isFinite(value) ? formatCount(value) : null;
    else if (typeof value === 'string' && value !== '') text = value;

    if (text === null) return '—';

    return tile.atLeast === true ? `≥ ${text}` : text;
}
