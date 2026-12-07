<script>
    import {tableCells, tableColumns, tableRowKey} from '../../support/data-table.js';

    /**
     * A list table of rows and columns (support/data-table.js):
     *
     * - `columns`: keys, or [{key, label?, note?, flex?, align?, numeric?,
     *   clip?, strong?, text?, title?, tone?}]. `flex` is the cell's CSS
     *   flex; `align: 'end'` aligns right, `numeric` too with tabular
     *   figures; `clip` cuts the text with an ellipsis; `strong` sets a body
     *   cell semibold; `note` follows the label in regular weight. `text`,
     *   `title` and `tone` (`muted`, `danger`, `unknown`) are functions of
     *   the row or fixed values. An unknown cell shows "—", never 0.
     * - A slot named after a column's key renders that column's cells
     *   (`{row}`); `extra` renders inside the row while `stacked`, `after`
     *   after each row.
     * - `rowKey`: a field name or a function of the row (else the index);
     *   `rowLabel`: a function that gives a row its `aria-label`.
     * - A read-only table is `role="table"` with rows and cells. A
     *   `selectable` one is a group of `role="button"` rows (its head
     *   hidden from screen readers): a click, Enter or Space emits `open`
     *   with the row; the row whose key is `selected` is pressed and marked.
     * - `dense`: 30 px head and 40 px rows; `minWidth` (px, not when stacked)
     *   keeps the rows that wide, the table scrolls; `stacked`: no head, each row
     *   shows its first cell and `extra`.
     */
    export default {
        props: {
            rows: Array,
            columns: Array,
            label: String,
            rowKey: [String, Function],
            rowLabel: Function,
            selectable: Boolean,
            selected: [String, Number],
            dense: Boolean,
            stacked: Boolean,
            minWidth: Number,
        },

        emits: ['open'],

        computed: {
            list() {
                return tableColumns(this.columns);
            },

            items() {
                return (this.rows || []).map((row, index) => ({row, key: tableRowKey(row, this.rowKey, index), cells: tableCells(this.list, row)}));
            },

            /** The roles of the table, head, header cell, row and cell. */
            roles() {
                return this.selectable ? ['group'] : ['table', 'row', 'columnheader', 'row', 'cell'];
            },

            width() {
                return this.minWidth && !this.stacked ? {minWidth: `${this.minWidth}px`} : null;
            },
        },

        methods: {
            /** Enter or Space on a selectable row opens it. */
            key(event, row) {
                if (event.target === event.currentTarget && (event.key === 'Enter' || event.key === ' ')) {
                    event.preventDefault();
                    this.open(row);
                }
            },

            open(row) {
                if (this.selectable) this.$emit('open', row);
            },
        },
    };
</script>

<template>
    <div class="o-table" :class="{'o-table--dense': dense, 'o-table--stacked': stacked}" :role="roles[0]" :aria-label="label">
        <div v-if="!stacked" class="o-table__head" :role="roles[1]" :aria-hidden="selectable || null" :style="width">
            <div v-for="column in list" :key="column.key" :class="column.classes" :style="{flex: column.flex}" :role="roles[2]">{{ column.note ? `${column.label} ` : column.label }}<span v-if="column.note" class="o-table__note">{{ column.note }}</span></div>
        </div>

        <template v-for="item in items" :key="item.key">
            <div class="o-table__row" :class="{'o-table__row--button': selectable, 'o-table__row--selected': selectable && item.key === selected}" :style="width"
                 :role="roles[3] || 'button'" :tabindex="selectable ? 0 : null" :aria-pressed="selectable ? item.key === selected : null"
                 :aria-label="rowLabel && rowLabel(item.row)" :data-key="item.key" @click="open(item.row)" @keydown="key($event, item.row)">
                <div v-for="cell in item.cells" :key="cell.column.key" :class="[cell.column.classes, cell.tone && `o-table__cell--${cell.tone}`]" :style="{flex: cell.column.flex}"
                     :role="roles[4]" :title="cell.title"><slot :name="cell.column.key" :row="item.row">{{ cell.text }}</slot></div>
                <slot v-if="stacked" name="extra" :row="item.row"></slot>
            </div>
            <slot name="after" :row="item.row"></slot>
        </template>
    </div>
</template>

<style scoped>
    /* No shrink: in a fixed-height pane the table keeps its rows and the pane scrolls. */
    .o-table {
        flex-shrink: 0;
        border: 1px solid var(--color-separator);
        border-radius: var(--radius-card);
        font-family: var(--font-sans);
        overflow-x: auto;
    }

    .o-table__head,
    .o-table__row {
        align-items: center;
        display: flex;
        gap: 16px;
        padding-inline: 14px;
    }

    .o-table__head {
        background-color: var(--color-subtle);
        border-bottom: 1px solid var(--color-separator);
        color: var(--color-text-secondary);
        font-size: var(--text-caption);
        font-weight: var(--font-weight-medium);
        height: 32px;
        line-height: 16px;
    }

    .o-table__row {
        color: var(--color-text);
        font-size: var(--text-table);
        line-height: var(--leading-table);
        min-height: 44px;
        padding-block: 10px;
    }

    .o-table__row ~ .o-table__row { border-top: 1px solid var(--color-separator); }

    .o-table__cell { min-width: 0; overflow-wrap: anywhere; }
    .o-table__cell--end { text-align: right; }
    .o-table__cell--numeric { font-variant-numeric: tabular-nums; }
    .o-table__cell--clip { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .o-table__row .o-table__cell--strong { font-weight: var(--font-weight-semibold); }
    .o-table__cell--muted { color: var(--color-text-secondary); }
    .o-table__cell--unknown { color: var(--color-text-tertiary); }
    .o-table__cell--danger { color: var(--color-danger-text); font-weight: var(--font-weight-semibold); }
    .o-table__note { font-weight: var(--font-weight-regular); }

    .o-table__row--button { cursor: pointer; }

    .o-table__row--button:focus-visible {
        outline: 2px solid color-mix(in srgb, var(--color-accent) 55%, transparent);
        outline-offset: -2px;
    }

    .o-table__row--selected {
        background-color: var(--color-accent-tint);
        box-shadow: inset 3px 0 0 var(--color-accent);
    }

    /* dense: a 30 px head and 40 px rows (41 with the line above). */
    .o-table--dense .o-table__head,
    .o-table--dense .o-table__row {
        box-sizing: border-box;
        gap: 0;
        padding-block: 0;
    }

    .o-table--dense .o-table__head { font-weight: var(--font-weight-semibold); height: auto; min-height: 30px; }
    .o-table--dense .o-table__row { min-height: 40px; }
    .o-table--dense .o-table__row ~ .o-table__row { min-height: 41px; }

    /* stacked: each row shows its first cell and the `extra` slot, one below the other. */
    .o-table--stacked .o-table__row {
        align-items: flex-start;
        flex-direction: column;
        gap: 4px;
        padding: 10px 14px;
    }

    .o-table--stacked .o-table__cell { width: 100%; }
    .o-table--stacked .o-table__cell + .o-table__cell { display: none; }
</style>
