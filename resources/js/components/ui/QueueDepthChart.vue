<script>
    import {depthAnnounce, depthChart, depthDescription, depthLegend, depthMoreText, depthTicks, depthTip} from '../../support/queue-depth.js';
    import {formatCompactCount, nowSeconds, zoneOffset} from '../../support/time.js';

    /** The drawing box; the SVG stretches to its container. */
    const WIDTH = 600;
    const HEIGHT = 140;

    /**
     * The ready jobs of several queues over the past hour, one line each on
     * one y scale (the rules are in support/queue-depth.js).
     *
     * - `series` is `[{key, label, history, error}]`: `history` from
     *   depthHistory(), null before the first good read; `error` names a
     *   failed read ("HTTP 500"). A minute without a known value breaks its
     *   line, never a 0.
     * - `more` counts the queues that are not drawn; the legend names them.
     * - Each queue takes its colour from its key (depthColors()), so it
     *   keeps its colour unless two queues share a hash.
     * - The pointer, or the focus with Left, Right, Home and End, shows the
     *   nearest minute in a tooltip with every queue's value; Escape hides
     *   it. A touch shows it and keeps it after the finger lifts; the next
     *   tap or the blur hides it. A keyboard move is read out in a live
     *   region.
     *
     * The positions of the HTML parts (labels, guide, tooltip) are `:style`
     * bindings (the CSSOM), which the Content Security Policy allows.
     */
    export default {
        props: {
            series: {type: Array, default: () => []},
            more: {type: Number, default: 0},
        },

        data() {
            return {width: WIDTH, height: HEIGHT, active: null, announce: ''};
        },

        computed: {
            chart() {
                return depthChart(this.series, {width: WIDTH, height: HEIGHT});
            },

            legend() {
                return depthLegend(this.chart, this.series, nowSeconds());
            },

            ticks() {
                return depthTicks(this.chart, zoneOffset);
            },

            moreText() {
                return depthMoreText(this.more);
            },

            description() {
                return depthDescription(this.chart, this.series, this.more, nowSeconds());
            },

            maxLabel() {
                return formatCompactCount(this.chart.max);
            },

            tip() {
                return depthTip(this.chart, this.active, nowSeconds());
            },

            guideStyle() {
                if (this.active === null || !this.chart.starts.length) return null;

                return {left: `${((this.active + 0.5) / this.chart.starts.length) * 100}%`};
            },

            tipSide() {
                return this.active !== null && this.active > this.chart.starts.length / 2 ? 'left' : 'right';
            },
        },

        methods: {
            point(event) {
                const count = this.chart.starts.length;
                const rect = this.$refs.frame.getBoundingClientRect();

                if (!count || !(rect.width > 0)) return;

                this.active = Math.min(count - 1, Math.max(0, Math.floor(((event.clientX - rect.left) / rect.width) * count)));
            },

            /** A touch shows the minute, or hides the tooltip that an earlier tap opened. */
            down(event) {
                if (event.pointerType === 'touch' && this.active !== null) {
                    this.active = null;

                    return;
                }

                this.point(event);
            },

            /** The pointer left: a lifted finger keeps the tooltip (the next tap or the blur hides it). */
            leave(event) {
                if (event && event.pointerType === 'touch') return;

                this.active = null;
            },

            blur() {
                this.active = null;
                this.announce = '';
            },

            key(event) {
                const count = this.chart.starts.length;

                if (!count) return;

                const last = count - 1;
                const current = this.active === null ? null : Math.min(last, this.active);
                const moves = {
                    ArrowLeft: current === null ? last : Math.max(0, current - 1),
                    ArrowRight: current === null ? last : Math.min(last, current + 1),
                    Home: 0,
                    End: last,
                };

                if (event.key === 'Escape') {
                    this.active = null;
                    this.announce = '';

                    return;
                }

                if (!Object.hasOwn(moves, event.key)) return;

                event.preventDefault();
                this.active = moves[event.key];
                this.announce = depthAnnounce(this.tip);
            },

            stroke(color) {
                return `var(--color-series-${color})`;
            },

            tickStyle(tick) {
                return {left: `${tick.fraction * 100}%`};
            },
        },
    };
</script>

<template>
    <div class="o-depth" data-queue-depth>
        <div v-if="chart.starts.length" ref="frame" class="o-depth__frame" tabindex="0" role="group" aria-roledescription="chart" :aria-label="description"
             data-depth-plot @pointerdown="down" @pointermove="point" @pointerleave="leave" @keydown="key" @blur="blur">
            <svg class="o-depth__svg" :viewBox="`0 0 ${width} ${height}`" :height="height" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <path :d="`M0 0.5H${width}`" fill="none" stroke="var(--color-separator)" stroke-dasharray="2 3" vector-effect="non-scaling-stroke" />
                <path :d="`M0 ${height - 0.5}H${width}`" fill="none" stroke="var(--color-separator)" vector-effect="non-scaling-stroke" />
                <g v-for="line in chart.lines" :key="line.key" :data-depth-line="line.key">
                    <path v-for="(d, index) in line.paths" :key="index" :d="d" fill="none" :stroke="stroke(line.color)" stroke-width="1.6"
                          stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
                </g>
            </svg>

            <span class="o-depth__y o-depth__y--max" aria-hidden="true">{{ maxLabel }}</span>
            <span class="o-depth__y o-depth__y--zero" aria-hidden="true">0</span>

            <span v-if="guideStyle" class="o-depth__guide" :style="guideStyle" aria-hidden="true"></span>
            <div v-if="tip" class="o-depth__tip" :class="`o-depth__tip--${tipSide}`" :style="guideStyle" aria-hidden="true" data-depth-tip>
                <span class="o-depth__tip-time">{{ tip.time }}</span>
                <span v-for="row in tip.rows" :key="row.key" class="o-depth__tip-row">
                    <span class="o-depth__swatch" :class="`o-depth__swatch--${row.color}`"></span>
                    <span class="o-depth__tip-label">{{ row.label }}</span>
                    <span class="o-depth__tip-value" :class="{'o-depth__muted': row.value === 'unknown'}">{{ row.value }}</span>
                </span>
            </div>
        </div>

        <div v-if="ticks.length" class="o-depth__ticks" aria-hidden="true">
            <span v-for="tick in ticks" :key="tick.at" class="o-depth__tick" :style="tickStyle(tick)">{{ tick.label }}</span>
        </div>

        <span class="o-depth__live" aria-live="polite">{{ announce }}</span>

        <ul class="o-depth__legend">
            <li v-for="item in legend" :key="item.key" class="o-depth__legend-item" :title="item.title" data-depth-legend>
                <span class="o-depth__swatch" :class="`o-depth__swatch--${item.color}`"></span>
                <span class="o-depth__legend-label">{{ item.label }}</span>
                <span class="o-depth__legend-value" :class="{'o-depth__muted': item.latest === '—'}">{{ item.latest }}</span>
            </li>
            <li v-if="moreText" class="o-depth__legend-item o-depth__muted" data-depth-more>
                <router-link to="/queues" class="o-depth__more">{{ moreText }}</router-link>
            </li>
        </ul>
    </div>
</template>

<style scoped>
    .o-depth {
        display: flex;
        flex-direction: column;
        gap: 6px;
        min-width: 0;
        position: relative;
    }

    .o-depth__frame {
        margin-left: 36px;
        position: relative;
    }

    .o-depth__frame:focus-visible,
    .o-depth__more:focus-visible {
        outline: 2px solid color-mix(in srgb, var(--color-accent) 55%, transparent);
        outline-offset: 2px;
    }

    .o-depth__svg {
        display: block;
        width: 100%;
    }

    .o-depth__y {
        color: var(--color-text-tertiary);
        font-size: var(--text-caption);
        line-height: 14px;
        position: absolute;
        right: calc(100% + 6px);
        white-space: nowrap;
    }

    .o-depth__y--max {
        top: -6px;
    }

    .o-depth__y--zero {
        bottom: -6px;
    }

    .o-depth__guide {
        border-left: 1px dashed var(--color-text-tertiary);
        bottom: 0;
        pointer-events: none;
        position: absolute;
        top: 0;
    }

    .o-depth__tip {
        background-color: var(--color-bg);
        border: 1px solid var(--color-separator);
        border-radius: 8px;
        box-shadow: var(--shadow-raised);
        display: flex;
        flex-direction: column;
        gap: 2px;
        min-width: 160px;
        padding: 6px 8px;
        pointer-events: none;
        position: absolute;
        top: 0;
        z-index: 2;
    }

    .o-depth__tip--right {
        transform: translateX(8px);
    }

    .o-depth__tip--left {
        transform: translateX(calc(-100% - 8px));
    }

    .o-depth__tip-time {
        color: var(--color-text-secondary);
        font-size: var(--text-caption);
        line-height: 16px;
    }

    .o-depth__tip-row {
        align-items: center;
        display: flex;
        font-size: var(--text-caption);
        gap: 6px;
        line-height: 16px;
    }

    .o-depth__tip-label {
        color: var(--color-text);
        flex: 1 1 auto;
        max-width: 160px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .o-depth__tip-value {
        color: var(--color-text);
        font-variant-numeric: tabular-nums;
        font-weight: var(--font-weight-semibold);
        white-space: nowrap;
    }

    .o-depth__ticks {
        height: 14px;
        margin-left: 36px;
        position: relative;
    }

    .o-depth__tick {
        color: var(--color-text-tertiary);
        font-size: var(--text-caption);
        line-height: 14px;
        position: absolute;
        transform: translateX(-50%);
        white-space: nowrap;
    }

    .o-depth__legend {
        display: flex;
        flex-wrap: wrap;
        gap: 4px 16px;
        list-style: none;
        margin: 4px 0 0;
        padding: 0;
    }

    .o-depth__legend-item {
        align-items: center;
        display: flex;
        font-size: var(--text-table);
        gap: 6px;
        line-height: 18px;
        min-width: 0;
    }

    .o-depth__legend-label {
        color: var(--color-text);
        max-width: 180px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .o-depth__legend-value {
        color: var(--color-text-secondary);
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }

    .o-depth__muted {
        color: var(--color-text-tertiary);
    }

    .o-depth__more {
        color: var(--color-accent);
        text-decoration: none;
    }

    .o-depth__live {
        clip-path: inset(50%);
        height: 1px;
        overflow: hidden;
        position: absolute;
        white-space: nowrap;
        width: 1px;
    }

    .o-depth__swatch {
        border-radius: 2px;
        flex-shrink: 0;
        height: 3px;
        width: 12px;
    }

    .o-depth__swatch--1 { background-color: var(--color-series-1); }
    .o-depth__swatch--2 { background-color: var(--color-series-2); }
    .o-depth__swatch--3 { background-color: var(--color-series-3); }
    .o-depth__swatch--4 { background-color: var(--color-series-4); }
    .o-depth__swatch--5 { background-color: var(--color-series-5); }
    .o-depth__swatch--6 { background-color: var(--color-series-6); }
    .o-depth__swatch--7 { background-color: var(--color-series-7); }
    .o-depth__swatch--8 { background-color: var(--color-series-8); }
</style>
