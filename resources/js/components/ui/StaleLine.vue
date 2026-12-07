<script>
    /**
     * The line that says the shown data is stale: the last refresh failed and
     * the screen shows the data of the last good read. The screen gives the
     * words (with the time of that read) and dims its rows itself.
     *
     * - `text`: the sentence.
     * - `retryLabel`: when set, a link button after the text that emits
     *   `retry` ("Retry now").
     * - `variant`: `box` (a warning-tinted box with a dot, above a list),
     *   `compact` (the same box, smaller, in a pane) or `text` (warning text
     *   only, in a list section). The screen sets the margin.
     * - Pass `role="status"` as an attribute when the line is not inside
     *   another live region.
     */
    export default {
        props: {
            text: {type: String, required: true},
            retryLabel: {type: String, default: null},
            variant: {type: String, default: 'box', validator: value => ['box', 'compact', 'text'].includes(value)},
        },

        emits: ['retry'],
    };
</script>

<template>
    <div class="o-stale-line" :class="`o-stale-line--${variant}`">
        <span v-if="variant !== 'text'" class="o-stale-line__dot" aria-hidden="true"></span>
        <span class="o-stale-line__text">{{ text }}</span>
        <button v-if="retryLabel" type="button" class="o-stale-line__retry" @click="$emit('retry')">{{ retryLabel }}</button>
    </div>
</template>

<style scoped>
    .o-stale-line--box,
    .o-stale-line--compact {
        align-items: center;
        background-color: var(--color-warning-tint);
        border: 1px solid var(--color-separator);
        border-radius: 8px;
        display: flex;
        font-size: var(--text-table);
        gap: 10px;
        line-height: var(--leading-table);
        padding: 10px 14px;
    }

    .o-stale-line--compact {
        padding: 8px 12px;
    }

    .o-stale-line--text {
        color: var(--color-warning-text);
    }

    .o-stale-line__dot {
        background-color: var(--color-warning);
        border-radius: 50%;
        flex-shrink: 0;
        height: 7px;
        width: 7px;
    }

    .o-stale-line--box .o-stale-line__text,
    .o-stale-line--compact .o-stale-line__text {
        color: var(--color-text);
        flex-grow: 1;
    }

    .o-stale-line__retry {
        background: transparent;
        border: 0;
        color: var(--color-accent);
        cursor: pointer;
        flex-shrink: 0;
        font-family: var(--font-sans);
        font-size: var(--text-table);
        font-weight: var(--font-weight-medium);
        line-height: var(--leading-table);
        padding: 2px;
        white-space: nowrap;
    }

    .o-stale-line__retry:focus-visible {
        outline: 2px solid color-mix(in srgb, var(--color-accent) 55%, transparent);
        outline-offset: 1px;
    }
</style>
