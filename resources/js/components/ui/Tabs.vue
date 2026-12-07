<script>
    import {tabItems, tabsKind} from '../../support/tabs.js';

    /**
     * A row of tabs in the segmented look (support/tabs.js):
     *
     * - `items`: [{key, label, count?, tone?, to?}]. `count` shows after the
     *   label in caption text, `tone` a status dot (danger, success, accent,
     *   neutral), `to` makes the item a link.
     * - `modelValue`: the key of the active item.
     * - `label`: the accessible name of the row.
     * - `kind`: `tabs` (a tablist of buttons with aria-selected) or `pressed`
     *   (a group of toggle buttons with aria-pressed, for a filter). A row
     *   with a link is a `nav` of links instead: the active item without a
     *   link is the current view (aria-current="page"), never a tab.
     * - `scroll`: one line that scrolls inside itself (many tabs), else the
     *   items wrap.
     *
     * A click on a button emits `update:modelValue` with its key, also for
     * the active one, so the screen decides what a second click does.
     */
    export default {
        props: {
            items: {type: Array, required: true},
            modelValue: {type: [String, Number], default: null},
            label: {type: String, required: true},
            kind: {type: String, default: 'tabs', validator: value => ['tabs', 'pressed'].includes(value)},
            scroll: {type: Boolean, default: false},
        },

        emits: ['update:modelValue'],

        computed: {
            rows() {
                return tabItems(this.items, this.modelValue);
            },

            mode() {
                return tabsKind(this.items, this.kind);
            },
        },
    };
</script>

<template>
    <nav v-if="mode === 'links'" class="o-tabs" :class="{'o-tabs--scroll': scroll}" :aria-label="label">
        <template v-for="item in rows" :key="item.key">
            <router-link v-if="item.to" :to="item.to" class="o-tabs__item" :class="{'o-tabs__item--active': item.active}"
                         :aria-current="item.active ? 'page' : null" :data-tab="item.key">
                <span>{{ item.label }}</span>
                <span v-if="item.count !== null" class="o-tabs__count">{{ item.count }}</span>
                <span v-if="item.tone" class="o-tabs__dot" :class="`o-tabs__dot--${item.tone}`"></span>
            </router-link>
            <span v-else class="o-tabs__item" :class="{'o-tabs__item--active': item.active}" :aria-current="item.active ? 'page' : null" :data-tab="item.key">
                <span>{{ item.label }}</span>
                <span v-if="item.count !== null" class="o-tabs__count">{{ item.count }}</span>
                <span v-if="item.tone" class="o-tabs__dot" :class="`o-tabs__dot--${item.tone}`"></span>
            </span>
        </template>
    </nav>
    <div v-else class="o-tabs" :class="{'o-tabs--scroll': scroll}" :role="mode === 'tabs' ? 'tablist' : 'group'" :aria-label="label">
        <button v-for="item in rows" :key="item.key" type="button" class="o-tabs__item o-tabs__item--button" :class="{'o-tabs__item--active': item.active}"
                :role="mode === 'tabs' ? 'tab' : null" :aria-selected="mode === 'tabs' ? (item.active ? 'true' : 'false') : null"
                :aria-pressed="mode === 'pressed' ? (item.active ? 'true' : 'false') : null" :data-tab="item.key"
                @click="$emit('update:modelValue', item.key)">
            <span>{{ item.label }}</span>
            <span v-if="item.count !== null" class="o-tabs__count">{{ item.count }}</span>
            <span v-if="item.tone" class="o-tabs__dot" :class="`o-tabs__dot--${item.tone}`"></span>
        </button>
    </div>
</template>

<style scoped>
    .o-tabs {
        align-items: center;
        background-color: var(--color-separator);
        border-radius: 7px;
        display: flex;
        flex-wrap: wrap;
        padding: 2px;
    }

    /* Up to 52 cycle tabs: the row scrolls inside itself, never the page. */
    .o-tabs--scroll {
        flex-shrink: 1;
        flex-wrap: nowrap;
        max-width: 100%;
        min-width: 0;
        overflow-x: auto;
        scrollbar-width: thin;
    }

    .o-tabs--scroll .o-tabs__item {
        flex-shrink: 0;
    }

    .o-tabs__item {
        align-items: baseline;
        border-radius: 5px;
        color: var(--color-text);
        display: inline-flex;
        font-family: var(--font-sans);
        font-size: var(--text-table);
        gap: 6px;
        line-height: 18px;
        padding: 3px 11px;
        text-decoration: none;
        white-space: nowrap;
    }

    .o-tabs__item:hover {
        color: var(--color-text);
        text-decoration: none;
    }

    .o-tabs__item--button,
    a.o-tabs__item {
        background: none;
        border: none;
        cursor: pointer;
    }

    .o-tabs__item--active {
        background-color: var(--color-bg);
        box-shadow: var(--shadow-raised);
        font-weight: var(--font-weight-semibold);
    }

    span.o-tabs__item--active {
        cursor: default;
    }

    .o-tabs__item:focus-visible {
        outline: 2px solid color-mix(in srgb, var(--color-accent) 55%, transparent);
        outline-offset: 1px;
    }

    .o-tabs__count {
        color: var(--color-text-secondary);
        font-size: var(--text-caption);
        font-weight: var(--font-weight-regular);
    }

    .o-tabs__dot { align-self: center; border-radius: 50%; flex-shrink: 0; height: 6px; width: 6px; }
    .o-tabs__dot--danger { background-color: var(--color-danger); }
    .o-tabs__dot--success { background-color: var(--color-success); }
    .o-tabs__dot--accent { background-color: var(--color-accent); }
    .o-tabs__dot--neutral { background-color: var(--color-text-tertiary); }
</style>
