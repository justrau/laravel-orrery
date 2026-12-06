<script>
    import {tileText} from '../../support/tiles.js';

    /**
     * A row of count tiles: a label over a big value.
     *
     * - `tiles`: [{key, label, value, atLeast?, unknown?, tone?, wide?}].
     *   `value` is a count or a text; an unknown value shows "—", never 0,
     *   and `atLeast` shows "≥" (support/tiles.js). `tone` "danger" colours
     *   the value; `wide` gives the tile more room and, below 1024 px, a row
     *   of its own (for the first tile only: the separators assume it).
     * - `stale` dims the row while its data is stale.
     * - A slot named after a tile's key renders beside its value (the
     *   Batches progress bar).
     */
    export default {
        props: {
            tiles: {type: Array, required: true},
            stale: {type: Boolean, default: false},
        },

        methods: {
            tileText,
        },
    };
</script>

<template>
    <div class="o-stat-tiles" :class="{'o-stat-tiles--stale': stale}">
        <div v-for="tile in tiles" :key="tile.key" class="o-stat-tiles__tile" :class="{'o-stat-tiles__tile--wide': tile.wide}">
            <span class="o-stat-tiles__label">{{ tile.label }}</span>
            <span v-if="$slots[tile.key]" class="o-stat-tiles__line">
                <span class="o-stat-tiles__value" :class="tile.tone ? `o-stat-tiles__value--${tile.tone}` : null">{{ tileText(tile) }}</span>
                <slot :name="tile.key" :tile="tile"></slot>
            </span>
            <span v-else class="o-stat-tiles__value" :class="tile.tone ? `o-stat-tiles__value--${tile.tone}` : null">{{ tileText(tile) }}</span>
        </div>
    </div>
</template>

<style scoped>
    .o-stat-tiles {
        border: 1px solid var(--color-separator);
        border-radius: var(--radius-card);
        display: flex;
        overflow: hidden;
    }

    .o-stat-tiles--stale {
        opacity: 0.7;
    }

    .o-stat-tiles__tile {
        border-right: 1px solid var(--color-separator);
        display: flex;
        flex: 1 1 0%;
        flex-direction: column;
        gap: 6px;
        min-width: 0;
        padding: 12px 14px;
    }

    .o-stat-tiles__tile:last-child {
        border-right: 0;
    }

    .o-stat-tiles__tile--wide {
        flex-grow: 1.4;
    }

    .o-stat-tiles__label {
        color: var(--color-text-secondary);
        font-size: var(--text-caption);
        line-height: 16px;
    }

    .o-stat-tiles__value {
        color: var(--color-text);
        font-size: var(--text-stat);
        font-weight: var(--font-weight-semibold);
        letter-spacing: var(--tracking-tight);
        line-height: 32px;
    }

    .o-stat-tiles__value--danger {
        color: var(--color-danger-text);
    }

    .o-stat-tiles__line {
        align-items: center;
        display: flex;
        gap: 10px;
    }

    @media (max-width: 1023px) {
        .o-stat-tiles {
            flex-wrap: wrap;
        }

        .o-stat-tiles__tile--wide {
            border-bottom: 1px solid var(--color-separator);
            border-right: 0;
            flex-basis: 100%;
        }
    }
</style>
