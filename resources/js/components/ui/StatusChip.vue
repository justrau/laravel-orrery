<script>
    import Icon from './Icon.vue';
    import {chipTone} from '../../support/chips.js';

    /**
     * A state label in a tinted chip.
     *
     * - `tone`: neutral, accent, success, warning or danger; any other value
     *   shows neutral (support/chips.js chipTone()). The rules that give a
     *   job status or a queue state its tone and label are in support/chips.js.
     * - `label`: the text.
     * - `dot`: a dot in the tone's colour before the text.
     * - `icon`: {name, size} of an Icon before the text, in the tone's colour.
     * - `size`: `md` (a list or header chip), `sm` (a small badge in a table
     *   row), `compact` (a queue card's state pill: small text that ellipsizes
     *   in a narrow card) or `count` (a sidebar count).
     * - `plain`: no fill, only the dot and the text (a healthy or quiet state
     *   on a card).
     * - `solid`: the tone's strong colour as the fill, with white text (the
     *   sidebar's failure count).
     * - `filled`: a light fill of the tone's strong colour, with the body
     *   text colour (the queue inspector's Running).
     */
    export default {
        components: {Icon},

        props: {
            tone: {type: String, default: 'neutral'},
            label: {type: String, required: true},
            dot: {type: Boolean, default: false},
            icon: {type: Object, default: null},
            size: {type: String, default: 'md', validator: value => ['md', 'sm', 'compact', 'count'].includes(value)},
            plain: {type: Boolean, default: false},
            solid: {type: Boolean, default: false},
            filled: {type: Boolean, default: false},
        },

        computed: {
            classes() {
                return [
                    `o-status-chip--${this.size}`,
                    `o-status-chip--${chipTone(this.tone)}`,
                    {
                        'o-status-chip--plain': this.plain,
                        'o-status-chip--solid': this.solid,
                        'o-status-chip--filled': this.filled,
                        'o-status-chip--has-icon': this.icon !== null,
                    },
                ];
            },
        },
    };
</script>

<template>
    <span class="o-status-chip" :class="classes">
        <span v-if="dot" class="o-status-chip__dot" aria-hidden="true"></span>
        <icon v-else-if="icon" :name="icon.name" :size="icon.size" class="o-status-chip__icon" />
        <span v-if="size === 'compact'" class="o-status-chip__label">{{ label }}</span>
        <template v-else>{{ label }}</template>
    </span>
</template>

<style scoped>
    .o-status-chip {
        font-weight: var(--font-weight-semibold);
    }

    /* md: a list or header chip. */
    .o-status-chip--md {
        align-items: center;
        border-radius: 10px;
        display: inline-flex;
        flex-shrink: 0;
        font-size: var(--text-table);
        gap: 5px;
        height: 22px;
        line-height: 18px;
        padding-inline: 9px;
    }

    /* sm: a small badge in a table row. */
    .o-status-chip--sm {
        border-radius: 4px;
        font-size: var(--text-caption);
        line-height: 16px;
        padding: 0 6px;
    }

    /* compact: a queue card's state pill; its text ellipsizes in a narrow card. */
    .o-status-chip--compact {
        align-items: center;
        border-radius: 11px;
        display: flex;
        flex-shrink: 1;
        font-size: var(--text-caption);
        gap: 4px;
        height: 22px;
        line-height: 16px;
        min-width: 0;
        padding-inline: 7px 8px;
        white-space: nowrap;
    }

    /* count: a sidebar count. */
    .o-status-chip--count {
        align-items: center;
        border-radius: 9px;
        display: flex;
        font-size: var(--text-caption);
        gap: 4px;
        height: 18px;
        justify-content: center;
        line-height: 16px;
        min-width: 20px;
        padding-inline: 6px;
        white-space: nowrap;
    }

    .o-status-chip__label {
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .o-status-chip__dot {
        border-radius: 50%;
        flex-shrink: 0;
        height: 7px;
        width: 7px;
    }

    .o-status-chip__icon {
        flex-shrink: 0;
    }

    /* The tint fills. */
    .o-status-chip--neutral { background-color: var(--color-sidebar); color: var(--color-text-secondary); }
    .o-status-chip--accent { background-color: var(--color-accent-tint); color: var(--color-accent); }
    .o-status-chip--success { background-color: var(--color-success-tint); color: var(--color-success-text); }
    .o-status-chip--warning { background-color: var(--color-warning-tint); color: var(--color-warning-text); }
    .o-status-chip--danger { background-color: var(--color-danger-tint); color: var(--color-danger-text); }

    /* The dot, and an icon, in the tone's strong colour; a neutral icon keeps the text colour. */
    .o-status-chip--neutral .o-status-chip__dot { background-color: var(--color-paused); }
    .o-status-chip--accent .o-status-chip__dot { background-color: var(--color-accent); }
    .o-status-chip--success .o-status-chip__dot { background-color: var(--color-success); }
    .o-status-chip--warning .o-status-chip__dot { background-color: var(--color-warning); }
    .o-status-chip--danger .o-status-chip__dot { background-color: var(--color-danger); }
    .o-status-chip--accent .o-status-chip__icon { color: var(--color-accent); }
    .o-status-chip--success .o-status-chip__icon { color: var(--color-success); }
    .o-status-chip--warning .o-status-chip__icon { color: var(--color-warning); }
    .o-status-chip--danger .o-status-chip__icon { color: var(--color-danger); }

    /* On a card, the neutral fill is the separator grey: the sidebar grey does not show on it. */
    .o-status-chip--compact.o-status-chip--neutral { background-color: var(--color-separator); padding-left: 8px; }
    .o-status-chip--compact.o-status-chip--neutral.o-status-chip--has-icon { padding-left: 6px; }

    .o-status-chip--count.o-status-chip--has-icon {
        padding-left: 6px;
        padding-right: 7px;
    }

    /* plain: no fill, only the dot and the text; a healthy state is quiet secondary text. */
    .o-status-chip--plain {
        background: none;
        padding-inline: 0;
    }

    .o-status-chip--plain.o-status-chip--success {
        color: var(--color-text-secondary);
        font-weight: var(--font-weight-regular, 400);
    }

    /* filled: a light fill of the strong colour, with the body text colour. */
    .o-status-chip--filled.o-status-chip--success {
        background-color: color-mix(in srgb, var(--color-success) 14%, transparent);
        color: var(--color-text);
    }

    /* solid: the strong colour as the fill. */
    .o-status-chip--solid.o-status-chip--danger {
        background-color: var(--color-danger);
        color: var(--color-on-accent);
        padding-inline: 7px;
    }
</style>
