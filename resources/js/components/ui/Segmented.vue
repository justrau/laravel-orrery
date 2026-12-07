<script>
    import {segmentItems} from '../../support/segmented.js';

    /**
     * A switch of a few choices, one pressed (a range, a window, a scale).
     *
     * - `options`: [{key, label?}]; `key` is a text or a number.
     * - `modelValue`: the key of the pressed option. A value that matches no
     *   option presses none (support/segmented.js segmentItems()).
     * - `label`: the accessible name of the group ("Range").
     * - `size`: `md` (table text) or `sm` (caption text, for a section head).
     * - `dataKey`: when set, each button carries `data-<dataKey>="<key>"`.
     *
     * A click emits `update:modelValue` with the option's key, also for the
     * pressed option, so the screen decides what a second click does.
     */
    export default {
        props: {
            options: {type: Array, required: true},
            modelValue: {type: [String, Number], default: null},
            label: {type: String, required: true},
            size: {type: String, default: 'md', validator: value => ['md', 'sm'].includes(value)},
            dataKey: {type: String, default: null},
        },

        emits: ['update:modelValue'],

        computed: {
            items() {
                return segmentItems(this.options, this.modelValue);
            },
        },

        methods: {
            dataOf(item) {
                return this.dataKey ? {[`data-${this.dataKey}`]: item.key} : {};
            },
        },
    };
</script>

<template>
    <div class="o-segmented-switch" :class="`o-segmented-switch--${size}`" role="group" :aria-label="label">
        <button v-for="item in items" :key="item.key" type="button" class="o-segmented-switch__item"
                :class="{'o-segmented-switch__item--active': item.active}" :aria-pressed="item.active ? 'true' : 'false'"
                v-bind="dataOf(item)" @click="$emit('update:modelValue', item.key)">{{ item.label }}</button>
    </div>
</template>

<style scoped>
    .o-segmented-switch {
        align-items: center;
        background-color: var(--color-separator);
        border-radius: 7px;
        display: flex;
        padding: 2px;
    }

    .o-segmented-switch__item {
        background: none;
        border: 0;
        border-radius: 5px;
        color: var(--color-text);
        cursor: pointer;
        font-family: var(--font-sans);
        font-size: var(--text-table);
        line-height: var(--leading-table);
        padding: 3px 11px;
        white-space: nowrap;
    }

    .o-segmented-switch--sm .o-segmented-switch__item {
        font-size: var(--text-caption);
        line-height: 16px;
        padding: 3px 9px;
    }

    .o-segmented-switch__item--active {
        background-color: var(--color-bg);
        box-shadow: var(--shadow-raised);
        cursor: default;
        font-weight: var(--font-weight-semibold);
    }

    .o-segmented-switch__item:focus-visible {
        outline: 2px solid color-mix(in srgb, var(--color-accent) 55%, transparent);
        outline-offset: 1px;
    }
</style>
