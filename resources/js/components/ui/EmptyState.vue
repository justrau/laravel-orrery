<script>
    /**
     * The state of a list or a pane that has no rows to show: empty, not
     * loaded, failed, or loading. The screen decides which state applies and
     * its words; say "empty" only after a complete read (a partial read says
     * it could not be read).
     *
     * - `title`: the bold line, or null.
     * - `text`: the line under it, or null; the `text` slot replaces it (a
     *   line with code in it).
     * - `icon`: `ok` (a green check: nothing is wrong) or `error` (a red
     *   mark: the read failed), or null.
     * - `variant`: `card` (centred in a bordered card, a list's main state),
     *   `plain` (centred, no border, inside a pane), `dashed` (left-aligned in
     *   a dashed box) or `inline` (left-aligned text in a list section).
     * - The default slot renders after the text: a Try again or Clear
     *   filters button, a hint.
     * - `role="alert"` (an attribute on the component) marks a failure; in
     *   the `inline` variant its text is in the text colour.
     */
    export default {
        props: {
            title: {type: String, default: null},
            text: {type: String, default: null},
            icon: {type: String, default: null, validator: value => value === null || ['ok', 'error'].includes(value)},
            variant: {type: String, default: 'card', validator: value => ['card', 'plain', 'dashed', 'inline'].includes(value)},
        },
    };
</script>

<template>
    <div class="o-empty-state" :class="[`o-empty-state--${variant}`, {'o-empty-state--alert': $attrs.role === 'alert'}]">
        <svg v-if="icon === 'ok'" width="28" height="28" viewBox="0 0 16 16" aria-hidden="true" class="o-empty-state__ok">
            <circle cx="8" cy="8" r="5.8" /><path d="M5.4 8.2l1.8 1.8 3.4-3.6" />
        </svg>
        <svg v-else-if="icon === 'error'" width="26" height="26" viewBox="0 0 20 20" aria-hidden="true" class="o-empty-state__error">
            <circle cx="10" cy="10" r="8" /><path d="M10 6v5" /><circle cx="10" cy="14" r="1" class="o-empty-state__error-dot" />
        </svg>
        <div v-if="title" class="o-empty-state__title">{{ title }}</div>
        <div v-if="$slots.text || text" class="o-empty-state__text">
            <slot name="text">{{ text }}</slot>
        </div>
        <slot></slot>
    </div>
</template>

<style scoped>
    .o-empty-state {
        display: flex;
        flex-direction: column;
        font-size: var(--text-table);
        gap: 8px;
        line-height: var(--leading-table);
    }

    .o-empty-state__title {
        color: var(--color-text);
        font-size: var(--text-body);
        font-weight: var(--font-weight-semibold);
    }

    .o-empty-state__text {
        color: var(--color-text-secondary);
    }

    /* card and plain: centred. */
    .o-empty-state--card,
    .o-empty-state--plain {
        align-items: center;
        padding: 28px 20px;
    }

    .o-empty-state--card {
        background-color: var(--color-bg);
        border: 1px solid var(--color-separator);
        border-radius: var(--radius-card);
    }

    .o-empty-state--card .o-empty-state__title,
    .o-empty-state--plain .o-empty-state__title,
    .o-empty-state--dashed .o-empty-state__title {
        line-height: var(--leading-body);
    }

    .o-empty-state--card .o-empty-state__title,
    .o-empty-state--card .o-empty-state__text,
    .o-empty-state--plain .o-empty-state__title,
    .o-empty-state--plain .o-empty-state__text {
        text-align: center;
    }

    /* dashed: a left-aligned box. */
    .o-empty-state--dashed {
        border: 1px dashed var(--color-separator);
        border-radius: var(--radius-card);
        font-family: var(--font-sans);
        gap: 4px;
        padding: 20px;
    }

    /* inline: left-aligned text in a list section; a button keeps its width. */
    .o-empty-state--inline {
        color: var(--color-text-secondary);
        padding: 12px 0;
    }

    .o-empty-state--inline > :deep(.o-button) {
        align-self: flex-start;
    }

    .o-empty-state--inline.o-empty-state--alert,
    .o-empty-state--inline.o-empty-state--alert .o-empty-state__text {
        color: var(--color-text);
    }

    .o-empty-state__error circle:first-child {
        fill: var(--color-danger-tint);
        stroke: var(--color-danger);
        stroke-width: 1.4;
    }

    .o-empty-state__error path {
        stroke: var(--color-danger);
        stroke-linecap: round;
        stroke-width: 1.6;
    }

    .o-empty-state__error .o-empty-state__error-dot {
        fill: var(--color-danger);
    }

    .o-empty-state__ok circle,
    .o-empty-state__ok path {
        fill: none;
        stroke: var(--color-success);
        stroke-linecap: round;
        stroke-linejoin: round;
        stroke-width: 1.2;
    }
</style>
