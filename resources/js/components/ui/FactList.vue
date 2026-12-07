<script>
    import {copyState, factColumns, factItems} from '../../support/facts.js';

    /**
     * A list of label and value pairs (support/facts.js):
     *
     * - `facts`: [{key?, label, value, to?, copy?, copyLabel?, note?,
     *   caption?, source?, mono?, title?, labelTitle?, hint?, attrs?}].
     *   An unknown value shows "—", never 0. `to` makes the value a link,
     *   `copy` adds a copy button (its label `copyLabel`), `note` a line under
     *   the value, `caption` a line under the label, `source` a muted text
     *   after the value, `mono` a monospace value. `title` is the value's
     *   tooltip, `labelTitle` the label's, `hint` the row's; `attrs` are
     *   attributes of the row.
     * - `look`: `columns` (the Job detail facts: two columns at `split`,
     *   one below the other when `stacked`), `props` (an inspector's
     *   properties), `compact` (rows without lines, with a source) or
     *   `heading` (a heading row: label and caption left, value right).
     * - `tag`: `dl` (dt and dd) or `div` (spans).
     * - `copied`: `{what, ok}` after a copy, `what` the copied fact's key;
     *   a click on a copy button emits `copy` with the fact, and the screen
     *   writes the clipboard.
     * - A slot named after a fact's key renders after its value (a marker
     *   chip); the value then lays out as a wrapping row.
     */
    export default {
        props: {
            facts: {type: Array, required: true},
            look: {type: String, default: 'props', validator: value => ['columns', 'props', 'compact', 'heading'].includes(value)},
            tag: {type: String, default: 'dl', validator: value => ['dl', 'div'].includes(value)},
            split: {type: Number, default: null},
            stacked: {type: Boolean, default: false},
            copied: {type: Object, default: null},
        },

        emits: ['copy'],

        computed: {
            columns() {
                return factColumns(factItems(this.facts), this.split);
            },

            labelTag() {
                return this.tag === 'dl' ? 'dt' : 'span';
            },

            valueTag() {
                return this.tag === 'dl' ? 'dd' : 'span';
            },
        },

        methods: {
            copyState,
        },
    };
</script>

<template>
    <div class="o-facts" :class="[`o-facts--${look}`, {'o-facts--split': columns.length > 1, 'o-facts--stacked': stacked}]">
        <component :is="tag" v-for="(column, index) in columns" :key="index" class="o-facts__list">
            <div v-for="fact in column" :key="fact.key" class="o-facts__row" :title="fact.hint" :data-fact="fact.key" v-bind="fact.attrs">
                <component :is="labelTag" class="o-facts__label" :title="fact.labelTitle">{{ fact.label }}<span v-if="fact.caption" class="o-facts__caption">{{ fact.caption }}</span></component>
                <component :is="valueTag" class="o-facts__value" :class="{'o-facts__value--mono': fact.mono, 'o-facts__value--row': !!$slots[fact.key]}" :title="fact.title">
                    <router-link v-if="fact.to" class="o-facts__link" :to="fact.to">{{ fact.value }}</router-link>
                    <template v-else>{{ fact.value }}</template>
                    <slot :name="fact.key" :fact="fact"></slot>
                    <button v-if="fact.copy" type="button" class="o-facts__copy" :title="copyState(fact, copied).label" @click="$emit('copy', fact)">
                        <svg width="14" height="14" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><rect x="4.5" y="4.5" width="7" height="7" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.2" /><path d="M9.5 4.5V3.5A1 1 0 0 0 8.5 2.5h-5a1 1 0 0 0-1 1v5a1 1 0 0 0 1 1h1" fill="none" stroke="currentColor" stroke-width="1.2" /></svg>
                        <span class="o-facts__sr">{{ copyState(fact, copied).label }}</span>
                    </button>
                    <span v-if="fact.copy && copyState(fact, copied).status" class="o-facts__copied" role="status">{{ copyState(fact, copied).status }}</span>
                    <span v-if="fact.note" class="o-facts__note">{{ fact.note }}</span>
                </component>
                <span v-if="fact.source" class="o-facts__source">{{ fact.source }}</span>
            </div>
        </component>
    </div>
</template>

<style scoped>
    .o-facts__list { margin: 0; min-width: 0; }
    .o-facts__value { margin: 0; min-width: 0; }

    .o-facts__value--mono { font-family: var(--font-mono), ui-monospace, monospace; font-size: var(--text-caption); }

    .o-facts__value--row {
        align-items: center;
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    .o-facts__note { color: var(--color-text-secondary); display: block; font-size: var(--text-caption); line-height: 16px; }

    .o-facts__link {
        color: var(--color-accent);
        overflow-wrap: anywhere;
        text-decoration: none;
    }

    .o-facts__link:hover { text-decoration: underline; }

    .o-facts__link:focus-visible,
    .o-facts__copy:focus-visible {
        outline: 2px solid color-mix(in srgb, var(--color-accent) 55%, transparent);
        outline-offset: 1px;
    }

    .o-facts__copy {
        align-items: center;
        background: none;
        border: none;
        border-radius: var(--radius-control);
        color: var(--color-accent);
        cursor: pointer;
        display: inline-flex;
        flex-shrink: 0;
        height: 24px;
        justify-content: center;
        margin-left: 4px;
        padding: 0;
        vertical-align: middle;
        width: 24px;
    }

    .o-facts__copied { color: var(--color-text-secondary); font-size: var(--text-caption); margin-left: 4px; }

    .o-facts__sr {
        clip: rect(0 0 0 0);
        clip-path: inset(50%);
        height: 1px;
        overflow: hidden;
        position: absolute;
        white-space: nowrap;
        width: 1px;
    }

    /* columns: the Job detail facts, two columns or one below the other. */
    .o-facts--columns {
        border-bottom: 1px solid var(--color-separator);
        border-top: 1px solid var(--color-separator);
        display: grid;
        grid-template-columns: minmax(0, 1fr);
    }

    .o-facts--columns.o-facts--split { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
    .o-facts--columns .o-facts__list + .o-facts__list { border-left: 1px solid var(--color-separator); padding-left: 16px; }

    .o-facts--columns.o-facts--stacked { grid-template-columns: minmax(0, 1fr); }
    .o-facts--columns.o-facts--stacked .o-facts__list + .o-facts__list { border-left: none; border-top: 1px solid var(--color-separator); padding-left: 0; }

    .o-facts--columns .o-facts__row {
        align-items: center;
        border-bottom: 1px solid var(--color-separator);
        display: flex;
        min-height: 30px;
        padding-block: 6px;
    }

    .o-facts--columns .o-facts__row:last-child { border-bottom: none; }

    /* A dt is semibold in base.css; every look sets its own weight. */
    .o-facts__label { font-weight: var(--font-weight-regular); }

    .o-facts--columns .o-facts__label {
        color: var(--color-text-secondary);
        flex-shrink: 0;
        font-size: var(--text-caption);
        line-height: 16px;
        width: 96px;
    }

    .o-facts--columns .o-facts__value { overflow-wrap: anywhere; }

    /* props: an inspector's properties. */
    .o-facts--props .o-facts__list {
        border-top: 1px solid var(--color-separator);
        display: flex;
        flex-direction: column;
    }

    .o-facts--props .o-facts__row {
        align-items: center;
        border-bottom: 1px solid var(--color-separator);
        display: flex;
        min-height: 28px;
        padding-block: 4px;
    }

    .o-facts--props .o-facts__label {
        color: var(--color-text-secondary);
        flex-shrink: 0;
        font-size: var(--text-caption);
        line-height: 16px;
        width: 84px;
    }

    .o-facts--props .o-facts__value {
        color: var(--color-text);
        font-size: var(--text-table);
        line-height: 18px;
    }

    /* compact: rows without lines, a value and its source. */
    .o-facts--compact .o-facts__list {
        display: flex;
        flex-direction: column;
        gap: 2px;
    }

    .o-facts--compact .o-facts__row {
        align-items: baseline;
        display: flex;
        font-size: var(--text-table);
        gap: 8px;
        line-height: 18px;
    }

    .o-facts--compact .o-facts__label {
        color: var(--color-text-secondary);
        flex-shrink: 0;
        width: 84px;
    }

    .o-facts--compact .o-facts__value {
        color: var(--color-text);
        flex-shrink: 0;
        font-variant-numeric: tabular-nums;
        font-weight: var(--font-weight-medium);
    }

    .o-facts__source {
        color: var(--color-text-tertiary);
        font-size: var(--text-caption);
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    /* heading: a heading row, label and caption left, value right. */
    .o-facts--heading .o-facts__row {
        align-items: flex-start;
        border-top: 1px solid var(--color-separator);
        display: flex;
        gap: 12px;
        justify-content: space-between;
        padding-top: 10px;
    }

    .o-facts--heading .o-facts__label,
    .o-facts--heading .o-facts__value {
        color: var(--color-text);
        display: block;
        font-size: var(--text-body);
        font-weight: var(--font-weight-semibold);
        line-height: 20px;
    }

    .o-facts__caption {
        color: var(--color-text-secondary);
        display: block;
        font-size: var(--text-caption);
        font-weight: var(--font-weight-regular);
        line-height: 16px;
    }
</style>
