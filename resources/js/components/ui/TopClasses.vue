<script>
    import {TOP_CLASSES_BY, TOP_CLASSES_LIMIT, topClassRows, topClassesEmptyText, topClassesNote} from '../../support/top-classes.js';

    const LABELS = {failures: 'By failures', runtime: 'By runtime'};

    /** The height of a row (`.o-top-classes__row`), in px. */
    const ROW_HEIGHT = 40;

    /**
     * The job classes of the past hour that fail most or run slowest (the
     * rules are in support/top-classes.js). `data` is the normalized
     * `/api/classes?minutes=60` answer, null before the first good read;
     * `error` names a failed read ("HTTP 500"), and the last rows stay.
     * Each row links to its Job classes row.
     */
    export default {
        props: {
            data: {type: Object, default: null},
            loaded: {type: Boolean, default: false},
            error: {type: String, default: null},
        },

        data() {
            return {by: TOP_CLASSES_BY[0], rankings: TOP_CLASSES_BY.map(key => ({key, label: LABELS[key]}))};
        },

        computed: {
            rows() {
                return topClassRows(this.data, this.by);
            },

            emptyText() {
                return topClassesEmptyText(this.data, this.by);
            },

            note() {
                return topClassesNote(this.data, this.by);
            },

            /** Room for TOP_CLASSES_LIMIT rows of ROW_HEIGHT and the separators between them. */
            bodyStyle() {
                return {minHeight: `${TOP_CLASSES_LIMIT * ROW_HEIGHT + (TOP_CLASSES_LIMIT - 1)}px`};
            },
        },
    };
</script>

<template>
    <div class="o-top-classes" data-top-classes>
        <div class="o-top-classes__bar">
            <div class="o-top-classes__segmented" role="group" aria-label="Rank the job classes">
                <button v-for="ranking in rankings" :key="ranking.key" type="button" class="o-top-classes__segment"
                        :class="{'o-top-classes__segment--active': ranking.key === by}" :aria-pressed="ranking.key === by ? 'true' : 'false'"
                        :data-rank="ranking.key" @click="by = ranking.key">{{ ranking.label }}</button>
            </div>
            <span v-if="note" class="o-top-classes__note" data-top-classes-note>{{ note }}</span>
        </div>

        <div v-if="error" class="o-top-classes__message o-top-classes__message--error" data-section-error="classes">
            {{ data ? 'The job classes could not be refreshed' : 'The job classes could not be loaded' }} ({{ error }}).
        </div>
        <!-- Holds TOP_CLASSES_LIMIT rows, so a switch of the ranking or a short list never moves the page. -->
        <div class="o-top-classes__body" :style="bodyStyle">
            <div v-if="!loaded" class="o-top-classes__message" data-loading="classes">Loading…</div>
            <template v-else-if="data">
                <div v-if="!rows.length" class="o-top-classes__message" data-empty="classes">{{ emptyText }}</div>
                <ol v-else class="o-top-classes__list">
                    <li v-for="(row, index) in rows" :key="row.name" class="o-top-classes__item">
                        <router-link :to="row.to" class="o-top-classes__row" data-top-class :data-name="row.name">
                            <span class="o-top-classes__rank">{{ index + 1 }}</span>
                            <span class="o-top-classes__name" :title="row.name">{{ row.label }}</span>
                            <span class="o-top-classes__value" :title="row.title">{{ row.value }}</span>
                        </router-link>
                    </li>
                </ol>
            </template>
        </div>
    </div>
</template>

<style scoped>
    .o-top-classes {
        background-color: var(--color-bg);
        border: 1px solid var(--color-separator);
        border-radius: var(--radius-card);
        box-sizing: border-box;
        display: flex;
        flex-direction: column;
        min-width: 0;
        overflow: hidden;
    }

    .o-top-classes__bar {
        align-items: center;
        border-bottom: 1px solid var(--color-separator);
        display: flex;
        flex-wrap: wrap;
        gap: 8px 12px;
        padding: 10px 14px;
    }

    .o-top-classes__segmented {
        align-items: center;
        background-color: color-mix(in srgb, var(--color-text) 7%, transparent);
        border-radius: 7px;
        display: flex;
        padding: 2px;
    }

    .o-top-classes__segment {
        background: transparent;
        border: 0;
        border-radius: 5px;
        color: var(--color-text);
        cursor: pointer;
        font-family: var(--font-sans);
        font-size: var(--text-table);
        line-height: var(--leading-table);
        padding: 3px 12px;
        white-space: nowrap;
    }

    .o-top-classes__segment--active {
        background-color: var(--color-bg);
        box-shadow: var(--shadow-raised);
        font-weight: var(--font-weight-semibold);
    }

    .o-top-classes__segment:focus-visible,
    .o-top-classes__row:focus-visible {
        outline: 2px solid color-mix(in srgb, var(--color-accent) 55%, transparent);
        outline-offset: 1px;
    }

    .o-top-classes__note {
        color: var(--color-text-secondary);
        font-size: var(--text-caption);
        line-height: 16px;
    }

    .o-top-classes__message {
        color: var(--color-text-secondary);
        font-size: var(--text-table);
        line-height: 18px;
        padding: 14px;
    }

    .o-top-classes__message--error {
        color: var(--color-danger-text);
    }

    .o-top-classes__list {
        list-style: none;
        margin: 0;
        padding: 0;
    }

    .o-top-classes__item {
        border-bottom: 1px solid var(--color-separator);
    }

    .o-top-classes__item:last-child {
        border-bottom: none;
    }

    .o-top-classes__row {
        align-items: center;
        box-sizing: border-box;
        color: inherit;
        display: flex;
        gap: 12px;
        height: 40px;
        padding-inline: 14px;
        text-decoration: none;
    }

    .o-top-classes__row:hover {
        background-color: var(--color-subtle);
    }

    .o-top-classes__rank {
        color: var(--color-text-secondary);
        flex-shrink: 0;
        font-size: var(--text-table);
        font-variant-numeric: tabular-nums;
        line-height: 18px;
        width: 14px;
    }

    .o-top-classes__name {
        color: var(--color-text);
        flex: 1 1 0%;
        font-size: var(--text-body);
        font-weight: var(--font-weight-semibold);
        line-height: 18px;
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .o-top-classes__value {
        color: var(--color-text);
        flex-shrink: 0;
        font-size: var(--text-table);
        font-variant-numeric: tabular-nums;
        line-height: 18px;
    }
</style>
