<script>
    import DataTable from '../../components/ui/DataTable.vue';
    import EmptyState from '../../components/ui/EmptyState.vue';
    import InspectorLayout from '../../shell/InspectorLayout.vue';
    import {heartbeatAge, workerState, workerStateNote} from '../../shell/data.js';
    import {live, setToolbar} from '../../shell/store';
    import {formatDuration, formatLocal, nowSeconds, relativeTime} from '../../support/time';

    /**
     * The live workers (`GET /api/workers`): the workers table that the old
     * dashboard held, on its own screen.
     *
     * `current_job` ({ name, started_at } or null) comes later.
     * The column shows only when the response has the field. Null means that
     * the current job is unknown (the connector swap is off, or no lease was
     * observed), never that the worker is idle.
     *
     * The rows come from the shell's `live.workers` (shell/store.js),
     * which the shell polls every 10 s: the screen does not fetch
     * them again, and a failed read keeps the last rows with an error line,
     * with no global alert on every poll.
     */
    export default {
        components: {DataTable, EmptyState, InspectorLayout},

        data() {
            return {
                live,
                now: nowSeconds(),
            };
        },

        computed: {
            workers() {
                return Array.isArray(this.live.workers) ? this.live.workers : [];
            },

            /** The workers loaded once; a later failed read keeps them. */
            ready() {
                return Array.isArray(this.live.workers);
            },

            error() {
                return this.live.workersError;
            },

            hasCurrentJob() {
                return this.workers.some(worker => worker && Object.prototype.hasOwnProperty.call(worker, 'current_job'));
            },

            columns() {
                return [
                    {key: 'worker', label: 'Worker', flex: '2 1 0%'},
                    {key: 'connection', label: 'Connection', flex: '1 1 0%', tone: 'muted'},
                    {key: 'queues', label: 'Queues', flex: '1.5 1 0%', text: worker => this.queues(worker)},
                    ...(this.hasCurrentJob ? [{key: 'job', label: 'Current job', flex: '2 1 0%'}] : []),
                    {key: 'started', label: 'Running for', flex: '0 0 96px', align: 'end', tone: 'muted', text: worker => this.started(worker), title: worker => this.startedTitle(worker)},
                    {key: 'seen', label: 'Last heartbeat', flex: '0 0 112px', align: 'end', tone: 'muted', text: worker => this.lastSeen(worker)},
                ];
            },

            hosts() {
                return new Set(this.workers.map(worker => worker.host)).size;
            },

            subtitle() {
                if (!this.ready) return this.error ? 'Workers unknown' : null;

                const workers = `${this.workers.length} ${this.workers.length === 1 ? 'worker' : 'workers'}`;
                const states = workerStateNote(this.workers, this.now);

                return this.workers.length
                    ? `${workers} on ${this.hosts} ${this.hosts === 1 ? 'host' : 'hosts'}${states} · a recent heartbeat or a live lease`
                    : 'No live workers';
            },
        },

        watch: {
            subtitle: {
                immediate: true,
                handler(subtitle) {
                    setToolbar({title: 'Workers', subtitle});
                },
            },
        },

        mounted() {
            this.clock = setInterval(() => {
                this.now = nowSeconds();
            }, 1000);
        },

        beforeUnmount() {
            clearInterval(this.clock);
        },

        methods: {
            state(worker) {
                return workerState(worker, this.now);
            },

            queues(worker) {
                return (worker.queue || '').split(',').filter(Boolean).join(', ');
            },

            currentJob(worker) {
                const job = worker.current_job;

                if (!job || typeof job.name !== 'string') return null;

                return {
                    name: this.jobBaseName(job.name),
                    fullName: job.name,
                    running: typeof job.started_at === 'number' ? formatDuration(Math.max(0, this.now - job.started_at)) : null,
                };
            },

            started(worker) {
                return typeof worker.started_at === 'number' ? relativeTime(worker.started_at, this.now).replace(' ago', '') : '—';
            },

            startedTitle(worker) {
                return typeof worker.started_at === 'number' ? `Started ${formatLocal(worker.started_at)}` : null;
            },

            lastSeen(worker) {
                const age = heartbeatAge(worker, this.now);

                return age === null ? '—' : `${formatDuration(age)} ago`;
            },
        },
    };
</script>

<template>
    <inspector-layout>
        <div v-if="error" class="o-error" data-workers-error>
            {{ ready ? 'The workers could not be refreshed. The table shows the last data read.' : 'The workers could not be loaded.' }}
        </div>

        <div v-if="!ready && !error" class="o-muted" data-loading>Loading…</div>

        <empty-state v-else-if="ready && !workers.length" class="o-workers-empty" title="No live workers" variant="dashed">
            <template #text>
                No worker heartbeat in the last 60 seconds, and no live lease. Start one with
                <code>php artisan queue:work</code>, or <code>queue:listen</code> for development.
            </template>
        </empty-state>

        <data-table v-else-if="ready" :rows="workers" :columns="columns" :row-key="worker => worker.worker_id || worker.name" label="Live workers">
            <template #worker="{row: worker}">
                <div class="o-worker">
                    <span v-if="state(worker).key === 'quiet'" class="o-dot o-dot--quiet" aria-hidden="true" data-worker-state></span>
                    <span v-else class="o-dot" :class="`o-dot--${state(worker).key}`" role="img"
                          :aria-label="state(worker).label" :title="state(worker).label" data-worker-state></span>
                    <span class="o-mono" :title="worker.worker_id">{{ worker.name }}</span>
                    <span v-if="state(worker).key === 'quiet'" class="o-quiet" data-worker-quiet>{{ state(worker).label }}</span>
                    <span v-if="worker.children && worker.children.length > 1" class="o-muted">{{ worker.children.length }} subprocesses seen</span>
                </div>
            </template>
            <template #job="{row: worker}">
                <template v-if="currentJob(worker)">
                    <span :title="currentJob(worker).fullName">{{ currentJob(worker).name }}</span>
                    <span v-if="currentJob(worker).running" class="o-muted"> · {{ currentJob(worker).running }}</span>
                </template>
                <span v-else class="o-muted" title="Unknown: the current job is known only with the connector swap on">—</span>
            </template>
        </data-table>
    </inspector-layout>
</template>

<style scoped>
    .o-worker { align-items: center; display: flex; flex-wrap: wrap; gap: 8px; }

    .o-mono {
        font-family: var(--font-mono);
        font-size: var(--text-caption);
    }

    .o-muted {
        color: var(--color-text-secondary);
    }

    .o-error {
        color: var(--color-danger);
        font-family: var(--font-sans);
        font-size: var(--text-table);
        line-height: 18px;
    }

    .o-dot {
        border-radius: 50%;
        flex-shrink: 0;
        height: 7px;
        width: 7px;
    }

    .o-dot--live { background-color: var(--color-success); }
    .o-dot--quiet { background-color: var(--color-warning); }
    .o-dot--unknown { background-color: var(--color-text-tertiary); }

    .o-quiet {
        color: var(--color-warning-text);
        font-size: var(--text-caption);
    }

    .o-workers-empty code {
        font-family: var(--font-mono);
        font-size: var(--text-caption);
    }
</style>
