<script>
    import Icon from './Icon.vue';
    import Sparkline from './Sparkline.vue';
    import {groupCountText, groupLineText, groupQueueNames, groupQueuesText, groupShortName, groupSubText, groupTimesTitle} from '../../support/group-row.js';
    import {formatLocal, relativeTime} from '../../support/time.js';

    /**
     * A failure group row (support/group-row.js holds its text rules).
     *
     * - `variant` `full`: a row of the Failure groups table: a `check` slot,
     *   exception and message, job, queues, count, last seen and a
     *   sparkline. The row is a button (role="button", tabindex 0): a click
     *   or Enter on it emits `open`. `selected` marks the open group.
     * - `variant` `compact` with `columns` (the Overview list): dot,
     *   exception and message, "job · queues", sparkline, count, last seen
     *   and a chevron. The whole row is a link to `to`.
     * - `variant` `compact` without `columns` (the Queues screen's recent
     *   failures): dot, "Exception ×27 · last 1 min ago", a `meta` slot
     *   after it (the marker chip), the line "message · job · `queues`"
     *   (a null `queues` leaves the queue part out), sparkline, an `action`
     *   slot (the Retry button) and a chevron link to `to`.
     * - `head` renders the column headings instead of a group, for `full`
     *   and for `compact` with columns only (`sparkLabel` names the
     *   sparkline column); the `check` slot holds the "select all" control
     *   of the full table.
     * - `attention` colours the dot (and, with columns, the count) red.
     * - `spark`: {from, to, bucketSeconds, retentionFrom, label, buckets?}
     *   (buckets default to the group's), or null for no sparkline.
     *
     * A count is "≥ N" when it is a lower bound and "—" when unknown, never 0.
     */
    export default {
        components: {Icon, Sparkline},

        props: {
            group: {type: Object, default: null},
            variant: {type: String, default: 'full', validator: value => ['full', 'compact'].includes(value)},
            columns: {type: Boolean, default: true},
            head: {type: Boolean, default: false},
            sparkLabel: {type: String, default: 'Past hour'},
            now: {type: Number, default: null},
            selected: {type: Boolean, default: false},
            attention: {type: Boolean, default: false},
            to: {type: [String, Object], default: '/failed'},
            queues: {type: String, default: null},
            spark: {type: Object, default: null},
        },

        emits: ['open'],

        computed: {
            name() {
                return groupShortName(this.group && this.group.exception_class);
            },

            full() {
                return this.variant === 'full';
            },

            /** The Queues form: compact without columns. */
            list() {
                return !this.full && !this.columns;
            },

            /** A full row (not the head) is a button that opens the group. */
            button() {
                return this.full && !this.head;
            },

            /** A compact row with columns (not the head) is a link. */
            link() {
                return !this.full && this.columns && !this.head;
            },

            /** The Sparkline props of a row: the group's buckets unless `spark` gives its own. */
            sparkProps() {
                const spark = this.spark || {};

                return {
                    from: spark.from,
                    to: spark.to,
                    bucketSeconds: spark.bucketSeconds,
                    buckets: spark.buckets || (this.group && this.group.buckets),
                    valueKey: 'count',
                    retentionFrom: spark.retentionFrom,
                    width: 88,
                    height: 22,
                    label: spark.label,
                };
            },

            rootClass() {
                return {
                    'o-group-row--full': this.full,
                    'o-group-row--compact': !this.full,
                    'o-group-row--head': this.head && !this.list,
                    'o-group-row--link': this.link,
                    'o-group-row--list': this.list,
                    'o-group-row--selected': this.button && this.selected,
                };
            },
        },

        methods: {
            formatLocal,
            groupCountText,
            groupLineText,
            groupQueueNames,
            groupQueuesText,
            groupShortName,
            groupSubText,
            groupTimesTitle,
            relativeTime,

            /** Enter on the row itself (not on its check) opens the group. */
            onKeydown(event) {
                if (event.key !== 'Enter' || event.target !== event.currentTarget) return;

                event.preventDefault();
                this.$emit('open');
            },
        },
    };
</script>

<template>
    <component :is="link ? 'router-link' : 'div'" :to="link ? to : null" class="o-group-row" :class="rootClass"
               :role="button ? 'button' : null" :tabindex="button ? 0 : null"
               v-on="button ? {click: () => $emit('open'), keydown: onKeydown} : {}">
        <span v-if="full" class="o-group-row__check"><slot name="check"></slot></span>

        <template v-if="full && head">
            <span class="o-group-row__exception o-group-row__head-cell">Exception</span>
            <span class="o-group-row__job o-group-row__head-cell">Job</span>
            <span class="o-group-row__queue o-group-row__head-cell">Queue</span>
        </template>
        <template v-else-if="full">
            <span class="o-group-row__exception">
                <span class="o-group-row__class" :title="group.exception_class">{{ name }}</span>
                <span class="o-group-row__message" :title="group.message">{{ group.message || 'No message' }}</span>
            </span>
            <span class="o-group-row__job" :title="group.job">{{ groupShortName(group.job) }}</span>
            <span class="o-group-row__queue" :title="groupQueuesText(group)" data-queues>{{ groupQueueNames(group) }}</span>
        </template>
        <div v-else-if="list" class="o-group-row__main">
            <div class="o-group-row__title-row">
                <span class="o-group-row__dot" :class="{'o-group-row__dot--on': attention}"></span>
                <span class="o-group-row__title" :title="group.exception_class" data-failure-title>{{ groupTimesTitle(group) }}</span>
                <span class="o-group-row__last" :title="formatLocal(group.last_failed_at)">· last {{ relativeTime(group.last_failed_at, now) }}</span>
                <slot name="meta"></slot>
            </div>
            <div class="o-group-row__line" :title="group.message" data-failure-line>{{ groupLineText(group, queues) }}</div>
        </div>
        <span v-else-if="head" class="o-group-row__name">Exception · job · queue</span>
        <span v-else class="o-group-row__name">
            <span class="o-group-row__line">
                <span class="o-group-row__dot" :class="{'o-group-row__dot--on': attention}" data-group-dot></span>
                <span class="o-group-row__class" :title="group.exception_class">{{ name }}</span>
                <span class="o-group-row__message" :title="group.message">{{ group.message || 'No message' }}</span>
            </span>
            <span class="o-group-row__sub" :title="group.job">{{ groupSubText(group) }}</span>
        </span>

        <span v-if="!full" class="o-group-row__spark">
            <template v-if="head">{{ sparkLabel }}</template>
            <sparkline v-else-if="spark" v-bind="sparkProps" />
        </span>
        <template v-if="head">
            <span class="o-group-row__count" :class="{'o-group-row__head-cell': full}">Count</span>
            <span class="o-group-row__last" :class="{'o-group-row__head-cell': full}">Last seen</span>
        </template>
        <template v-else-if="!list">
            <span class="o-group-row__count" :class="{'o-group-row__count--attention': attention && !full}" data-count>{{ groupCountText(group) }}</span>
            <span class="o-group-row__last" :title="formatLocal(group.last_failed_at)">{{ relativeTime(group.last_failed_at, now) }}</span>
        </template>
        <span v-if="full" class="o-group-row__spark" :class="{'o-group-row__head-cell': head}">
            <template v-if="head">{{ sparkLabel }}</template>
            <sparkline v-else-if="spark" v-bind="sparkProps" />
        </span>

        <slot v-if="list" name="action"></slot>
        <router-link v-if="list" :to="to" class="o-group-row__chevron" :aria-label="`${name} in Failed jobs`">›</router-link>
        <span v-else-if="!full" class="o-group-row__chevron"><icon v-if="link" name="chevron" :size="12" /></span>
    </component>
</template>

<style scoped>
    /* full: a row of the Failure groups table */

    .o-group-row--full {
        align-items: center;
        box-sizing: border-box;
        display: flex;
        padding-inline: 14px;
    }

    .o-group-row--full.o-group-row--head {
        border-bottom: 1px solid var(--color-separator);
        color: var(--color-text-secondary);
        font-size: var(--text-caption);
        font-weight: var(--font-weight-semibold);
        height: 30px;
        line-height: 16px;
    }

    .o-group-row--full:not(.o-group-row--head) {
        border-bottom: 1px solid var(--color-separator);
        color: var(--color-text);
        cursor: pointer;
        font-size: var(--text-table);
        height: 52px;
        line-height: 18px;
    }

    .o-group-row--full:not(.o-group-row--head):last-of-type {
        border-bottom: none;
    }

    .o-group-row--full:not(.o-group-row--head):hover {
        background-color: var(--color-subtle);
    }

    .o-group-row--full.o-group-row--selected,
    .o-group-row--full.o-group-row--selected:hover {
        background-color: var(--color-accent-tint);
        box-shadow: var(--color-accent) 3px 0 0 inset;
    }

    .o-group-row--full:focus-visible {
        outline: 2px solid color-mix(in srgb, var(--color-accent) 55%, transparent);
        outline-offset: -2px;
    }

    /* A header cell never runs into the next one. */
    .o-group-row__head-cell {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .o-group-row--full .o-group-row__check { align-items: center; display: flex; flex-shrink: 0; width: 30px; }
    .o-group-row--full .o-group-row__exception { display: flex; flex: 1 1 0%; flex-direction: column; min-width: 0; padding-right: 12px; }
    .o-group-row--full.o-group-row--head .o-group-row__exception { display: block; }
    .o-group-row--full .o-group-row__job { flex-shrink: 0; overflow: hidden; padding-right: 8px; text-overflow: ellipsis; white-space: nowrap; width: 168px; }
    .o-group-row--full .o-group-row__queue { flex-shrink: 0; overflow: hidden; padding-right: 8px; text-overflow: ellipsis; white-space: nowrap; width: 90px; }
    .o-group-row--full .o-group-row__count { flex-shrink: 0; font-variant-numeric: tabular-nums; text-align: right; width: 64px; }
    .o-group-row--full .o-group-row__last { color: var(--color-text-secondary); flex-shrink: 0; text-align: right; width: 96px; }
    .o-group-row--full .o-group-row__spark { align-items: center; display: flex; flex-shrink: 0; padding-left: 16px; width: 104px; }

    .o-group-row--full:not(.o-group-row--head) .o-group-row__count {
        font-size: var(--text-body);
        font-weight: var(--font-weight-semibold);
    }

    .o-group-row--full .o-group-row__class {
        font-weight: var(--font-weight-semibold);
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .o-group-row--full .o-group-row__message {
        color: var(--color-text-secondary);
        font-size: var(--text-caption);
        line-height: 16px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    /* compact with columns: the Overview list */

    .o-group-row--head.o-group-row--compact,
    .o-group-row--link {
        align-items: center;
        box-sizing: border-box;
        display: flex;
        flex-shrink: 0;
        padding-inline: 14px;
    }

    .o-group-row--head.o-group-row--compact {
        background-color: var(--color-subtle);
        border-bottom: 1px solid var(--color-separator);
        color: var(--color-text-secondary);
        font-size: var(--text-caption);
        font-weight: var(--font-weight-semibold);
        height: 32px;
        line-height: 16px;
    }

    .o-group-row--link {
        border-bottom: 1px solid var(--color-separator);
        color: inherit;
        height: 56px;
        text-decoration: none;
    }

    .o-group-row--link:last-child {
        border-bottom: none;
    }

    .o-group-row--link:hover {
        background-color: var(--color-subtle);
    }

    .o-group-row__name {
        display: flex;
        flex: 1 1 0%;
        flex-direction: column;
        gap: 1px;
        min-width: 0;
        padding-right: 12px;
    }

    .o-group-row--link .o-group-row__line {
        align-items: center;
        display: flex;
        gap: 7px;
        min-width: 0;
    }

    .o-group-row--link .o-group-row__dot {
        border-radius: 50%;
        flex-shrink: 0;
        height: 7px;
        width: 7px;
    }

    .o-group-row--link .o-group-row__dot--on {
        background-color: var(--color-danger);
    }

    .o-group-row--link .o-group-row__class {
        color: var(--color-text);
        flex-shrink: 0;
        font-size: var(--text-body);
        font-weight: var(--font-weight-semibold);
        line-height: 18px;
        max-width: 60%;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .o-group-row--link .o-group-row__message {
        color: var(--color-text-secondary);
        font-size: var(--text-table);
        line-height: 18px;
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .o-group-row__sub {
        color: var(--color-text-secondary);
        font-size: var(--text-table);
        line-height: 18px;
        overflow: hidden;
        padding-left: 14px;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .o-group-row--compact .o-group-row__spark {
        display: flex;
        flex-shrink: 0;
        width: 100px;
    }

    .o-group-row--compact .o-group-row__count {
        color: var(--color-text);
        flex-shrink: 0;
        font-size: var(--text-body);
        font-variant-numeric: tabular-nums;
        font-weight: var(--font-weight-semibold);
        line-height: 18px;
        text-align: right;
        width: 60px;
    }

    .o-group-row--head.o-group-row--compact .o-group-row__count {
        font-size: var(--text-caption);
    }

    .o-group-row--compact .o-group-row__count--attention {
        color: var(--color-danger-text);
    }

    .o-group-row--head.o-group-row--compact .o-group-row__last,
    .o-group-row--link .o-group-row__last {
        color: var(--color-text-secondary);
        flex-shrink: 0;
        font-size: var(--text-table);
        line-height: 18px;
        text-align: right;
        width: 92px;
    }

    .o-group-row--head.o-group-row--compact .o-group-row__last {
        font-size: var(--text-caption);
    }

    .o-group-row--head.o-group-row--compact .o-group-row__chevron,
    .o-group-row--link .o-group-row__chevron {
        color: var(--color-text-tertiary);
        display: flex;
        flex-shrink: 0;
        justify-content: flex-end;
        width: 22px;
    }

    /* compact without columns: the Queues screen's recent failures */

    .o-group-row--list {
        align-items: center;
        border-bottom: 1px solid var(--color-separator);
        display: flex;
        gap: 16px;
        min-height: 60px;
    }

    .o-group-row__main {
        display: flex;
        flex: 1 1 0%;
        flex-direction: column;
        gap: 2px;
        min-width: 0;
    }

    .o-group-row__title-row {
        align-items: center;
        display: flex;
        gap: 7px;
        min-width: 0;
    }

    .o-group-row--list .o-group-row__dot {
        background-color: var(--color-paused);
        border-radius: 50%;
        flex-shrink: 0;
        height: 7px;
        width: 7px;
    }

    .o-group-row--list .o-group-row__dot--on { background-color: var(--color-danger); }

    .o-group-row__title {
        color: var(--color-text);
        font-size: var(--text-body);
        font-weight: var(--font-weight-semibold);
        line-height: 20px;
        white-space: nowrap;
    }

    .o-group-row--list .o-group-row__last {
        color: var(--color-text-secondary);
        font-size: var(--text-table);
        line-height: 18px;
        white-space: nowrap;
    }

    .o-group-row--list .o-group-row__line {
        color: var(--color-text-secondary);
        font-size: var(--text-table);
        line-height: 18px;
        overflow: hidden;
        padding-left: 14px;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .o-group-row--list .o-group-row__chevron {
        color: var(--color-text-tertiary);
        flex-shrink: 0;
        font-size: 18px;
        text-align: right;
        text-decoration: none;
        width: 16px;
    }
</style>
