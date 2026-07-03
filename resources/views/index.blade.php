@extends(config('db-sync.ui.layout') ?? 'db-sync::layouts.app')

@section('title', 'DB Sync Manager')

@section('content')
<div x-data="dbSyncQueue()" x-init="init()">

{{-- Queue status bar --}}
<flux:card class="!bg-zinc-900 !border-zinc-800 mb-6">
    {{-- Top row: status + controls --}}
    <div class="flex items-center justify-between gap-4">
        <div class="flex items-center gap-5 flex-wrap">
            {{-- Worker dot + label --}}
            <div class="flex items-center gap-2">
                <span
                    :class="running ? 'bg-emerald-400 shadow-[0_0_6px_1px_rgba(52,211,153,0.6)] animate-pulse' : 'bg-zinc-600'"
                    class="inline-block w-2.5 h-2.5 rounded-full transition-all duration-500">
                </span>
                <span class="text-zinc-300 text-sm font-medium" x-text="running ? 'Worker running' : 'Worker stopped'"></span>
            </div>

            {{-- Pending count --}}
            <button x-show="pending > 0" @click="showJobs = !showJobs"
                class="flex items-center gap-1.5 text-indigo-400 hover:text-indigo-300 transition text-sm">
                <svg class="w-3.5 h-3.5 animate-spin" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/>
                </svg>
                <span x-text="pending + (pending === 1 ? ' job queued' : ' jobs queued')"></span>
                <svg :class="showJobs ? 'rotate-180' : ''" class="w-3 h-3 transition-transform" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                </svg>
            </button>
            <span x-show="pending === 0 && !running && activity.length === 0" class="text-zinc-600 text-sm">No jobs queued</span>
            <span x-show="pending === 0 && running" class="text-zinc-500 text-xs">Waiting for jobs…</span>

            {{-- Failed warning --}}
            <div x-show="failed.length > 0" class="relative" x-data="{ errOpen: false }">
                <button @click="errOpen = !errOpen"
                    class="flex items-center gap-1.5 text-red-400 hover:text-red-300 transition text-sm">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <span x-text="failed.length + ' failed — click to view'"></span>
                </button>
                <div x-show="errOpen" @click.outside="errOpen = false" x-cloak
                    class="absolute left-0 top-8 z-50 w-96 bg-zinc-900 border border-red-900 rounded-xl shadow-2xl p-4 space-y-3">
                    <div class="flex items-center justify-between">
                        <h4 class="text-xs font-semibold text-red-400 uppercase tracking-wide">Recent failures</h4>
                        <button @click="clearFailed()" class="text-xs text-zinc-500 hover:text-zinc-300 transition">Clear all</button>
                    </div>
                    <template x-for="f in failed" :key="f.uuid">
                        <div class="text-xs border-t border-zinc-800 pt-2 first:border-0 first:pt-0">
                            <div class="font-semibold text-zinc-200" x-text="f.job"></div>
                            <div class="text-red-300 mt-0.5 font-mono" x-text="f.error"></div>
                            <div class="text-zinc-600 mt-0.5" x-text="f.failed_at"></div>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-2 shrink-0">
            <flux:button x-show="pending > 0" @click="clearQueue()" size="sm" variant="ghost" class="text-red-400 hover:text-red-300">
                Clear Queue
            </flux:button>
            <flux:button x-show="!running" @click="start()" x-bind:disabled="starting" size="sm" variant="filled">
                <span x-text="starting ? 'Starting…' : 'Start Worker'">Start Worker</span>
            </flux:button>
            <flux:button x-show="running" @click="stop()" size="sm" variant="ghost">
                Stop Worker
            </flux:button>
        </div>
    </div>

    {{-- Pending jobs list --}}
    <div x-show="showJobs && pendingJobs.length > 0" x-cloak
        class="border-t border-zinc-800 mt-4 pt-4 space-y-1.5">
        <p class="text-xs text-zinc-500 uppercase tracking-wide font-semibold mb-2">Queued jobs</p>
        <template x-for="j in pendingJobs" :key="j.id">
            <div class="flex items-center gap-3 text-xs">
                <span :class="j.status === 'processing'
                        ? 'bg-indigo-900/60 text-indigo-300 border-indigo-700'
                        : 'bg-zinc-800 text-zinc-400 border-zinc-700'"
                    class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded border font-mono">
                    <span x-show="j.status === 'processing'" class="inline-block w-1.5 h-1.5 bg-indigo-400 rounded-full animate-pulse"></span>
                    <span x-show="j.status === 'waiting'" class="inline-block w-1.5 h-1.5 bg-zinc-500 rounded-full"></span>
                    <span x-text="j.job"></span>
                </span>
                <span class="text-zinc-600" x-text="j.status === 'processing' ? 'Processing…' : 'Waiting'"></span>
                <span class="text-zinc-700 ml-auto" x-text="j.created_at"></span>
                <button x-show="j.status === 'waiting'"
                    @click="cancelJob(j.id)"
                    class="text-zinc-600 hover:text-red-400 transition-colors leading-none"
                    title="Cancel job">&times;</button>
            </div>
        </template>
    </div>

    {{-- Activity log row --}}
    <div x-show="activity.length > 0" x-cloak
        class="border-t border-zinc-800 mt-4 pt-3 flex items-center gap-3 overflow-x-auto">
        <div class="flex items-center gap-3 shrink-0">
            <span class="text-zinc-600 text-xs">Recent:</span>
            <span class="hidden sm:flex items-center gap-2 text-zinc-700 text-xs">
                <span class="flex items-center gap-1"><span class="text-emerald-400">✓</span> done</span>
                <span class="flex items-center gap-1"><span class="inline-block w-1.5 h-1.5 bg-indigo-400 rounded-full"></span> running</span>
                <span class="flex items-center gap-1"><span class="text-red-400">✗</span> failed</span>
            </span>
            <button @click="clearLog()" class="text-zinc-700 hover:text-zinc-400 transition text-xs underline underline-offset-2">
                Clear
            </button>
        </div>
        <div class="flex items-center gap-2 flex-wrap">
            <template x-for="(a, i) in activity" :key="i">
                <span :class="{
                        'bg-emerald-900/50 text-emerald-300 border-emerald-800': a.status === 'done',
                        'bg-indigo-900/50 text-indigo-300 border-indigo-800':   a.status === 'running',
                        'bg-red-900/50 text-red-300 border-red-800':             a.status === 'failed',
                    }"
                    class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded border text-xs font-mono shrink-0">
                    <span x-show="a.status === 'done'">✓</span>
                    <span x-show="a.status === 'running'" class="inline-block w-1.5 h-1.5 bg-indigo-400 rounded-full animate-pulse"></span>
                    <span x-show="a.status === 'failed'">✗</span>
                    <span x-text="a.job"></span>
                    <span class="opacity-50" x-text="a.time.slice(11, 19)"></span>
                </span>
            </template>
        </div>
    </div>
</flux:card>

<script>
function dbSyncQueue() {
    return {
        running:     false,
        pending:     0,
        processing:  0,
        pendingJobs: [],
        failed:      [],
        activity:    [],
        starting:    false,
        showJobs:    false,
        _timer:      null,
        confirm:          null,
        confirmType:      null,
        confirmDelete:    null,
        confirmRollback:  null,
        rollbackDirection: null,

        init() {
            this.poll().then(() => {
                if (this.pending > 0) this._pollUntilDone();
            });
            this._timer = setInterval(() => this.poll(), 3000);
        },

        async poll() {
            try {
                const r = await fetch('{{ route('db-sync.queue.status') }}');
                const d = await r.json();
                this.running     = d.running;
                this.pending     = d.pending;
                this.processing  = d.processing;
                this.pendingJobs = d.pendingJobs ?? [];
                this.failed      = d.failed;
                this.activity    = d.activity;
                if (this.running) this.starting = false;
                if (this.pending === 0) this.showJobs = false;
            } catch (_) {}
        },

        async start() {
            this.starting = true;
            await fetch('{{ route('db-sync.queue.start') }}', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json' },
            });
            setTimeout(() => this.poll(), 500);
            setTimeout(() => this.poll(), 1200);
            setTimeout(() => this.poll(), 2500);
            setTimeout(() => { this.starting = false; }, 7000);
        },

        async stop() {
            await fetch('{{ route('db-sync.queue.stop') }}', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json' },
            });
            setTimeout(() => this.poll(), 800);
        },

        async clearLog() {
            await fetch('{{ route('db-sync.queue.clear-log') }}', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json' },
            });
            this.activity = [];
        },

        async clearQueue() {
            await fetch('{{ route('db-sync.queue.clear') }}', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json' },
            });
            this.pending = 0;
            this.pendingJobs = [];
            this.showJobs = false;
            await this.poll();
        },

        async cancelJob(id) {
            await fetch(`{{ url(config('db-sync.ui.route_prefix', 'db-sync') . '/queue/job') }}/${id}`, {
                method: 'DELETE',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json' },
            });
            this.pendingJobs = this.pendingJobs.filter(j => j.id !== id);
            this.pending = this.pendingJobs.length;
            if (this.pending === 0) this.showJobs = false;
        },

        async clearFailed() {
            await fetch('{{ route('db-sync.queue.clear-failed') }}', {
                method: 'DELETE',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json' },
            });
            this.failed = [];
        },

        async dispatch(env) {
            const form = new FormData();
            form.append('environment', env);
            form.append('_token', '{{ csrf_token() }}');
            await fetch('{{ route('db-sync.backup') }}', { method: 'POST', body: form });
            this.pendingJobs = [...this.pendingJobs, { id: Date.now(), job: 'BackupJob (' + env + ')', status: 'waiting', created_at: new Date().toLocaleTimeString() }];
            this.pending = this.pendingJobs.length;
            this.showJobs = true;
            this._pollUntilDone();
        },

        _pollUntilDone() {
            const started = Date.now();
            const check = async () => {
                await this.poll();
                if (this.pending === 0 && Date.now() - started > 1000) {
                    setTimeout(() => window.location.reload(), 1000);
                    return;
                }
                setTimeout(check, 600);
            };
            setTimeout(check, 400);
        },
    };
}
</script>

{{-- Header --}}
<div class="flex items-center justify-between mb-6 flex-wrap gap-3">
    <div>
        <flux:heading size="xl" level="1">DB Sync Manager</flux:heading>
        <flux:subheading class="text-zinc-400 mt-1">
            Backup, restore, and sync your database &nbsp;·&nbsp;
            <a href="{{ route('db-sync.docs') }}" class="text-indigo-400 hover:text-indigo-300 transition">Docs ↗</a>
        </flux:subheading>
    </div>
    <div class="flex flex-wrap gap-2">
        <flux:button @click="dispatch('local')" variant="filled" size="sm" class="!bg-indigo-600 hover:!bg-indigo-500">
            Backup Local
        </flux:button>
        <flux:button @click="dispatch('production')" variant="filled" size="sm" class="!bg-violet-600 hover:!bg-violet-500">
            Backup Production
        </flux:button>
        <flux:button href="{{ route('db-sync.sync.preview') }}" variant="filled" size="sm" class="!bg-emerald-600 hover:!bg-emerald-500">
            Sync from Production
        </flux:button>
        <flux:button href="{{ route('db-sync.sync.preview-to-production') }}" variant="filled" size="sm" class="!bg-orange-600 hover:!bg-orange-500">
            Sync to Production
        </flux:button>
    </div>
</div>

{{-- Flash messages --}}
@if (session('success'))
    <div class="mb-6 p-4 bg-emerald-900/50 border border-emerald-700 rounded-lg text-emerald-300 text-sm">
        {{ session('success') }}
    </div>
@endif
@if (session('error'))
    <div class="mb-6 p-4 bg-red-900/50 border border-red-700 rounded-lg text-red-300 text-sm">
        {{ session('error') }}
    </div>
@endif

{{-- Backups table --}}
<flux:card class="!bg-zinc-900 !border-zinc-800 !p-0 overflow-hidden">
    <flux:table>
        <flux:table.columns>
            <flux:table.column>File</flux:table.column>
            <flux:table.column>Environment</flux:table.column>
            <flux:table.column>Size</flux:table.column>
            <flux:table.column>Created</flux:table.column>
            <flux:table.column align="end">Actions</flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($backups as $backup)
                @php
                    $env = $backup['environment'];
                    $isRollbackLocal = $env === 'pre-sync-from-production';
                    $isRollbackProd  = $env === 'pre-push-to-production';
                    $isRollback      = $isRollbackLocal || $isRollbackProd;
                @endphp
                <flux:table.row>
                    <flux:table.cell>
                        <span class="font-mono text-xs text-zinc-300">{{ $backup['filename'] }}</span>
                    </flux:table.cell>
                    <flux:table.cell>
                        @switch($env)
                            @case('production')
                                <flux:badge color="violet" size="sm">Production</flux:badge>
                                @break
                            @case('local')
                                <flux:badge color="indigo" size="sm">Local</flux:badge>
                                @break
                            @case('pre-sync-from-production')
                                <flux:badge color="teal" size="sm">↺ Rollback local</flux:badge>
                                @break
                            @case('pre-push-to-production')
                                <flux:badge color="orange" size="sm">↺ Rollback prod</flux:badge>
                                @break
                            @default
                                <flux:badge color="zinc" size="sm">{{ $env }}</flux:badge>
                        @endswitch
                    </flux:table.cell>
                    <flux:table.cell>{{ $backup['size'] }}</flux:table.cell>
                    <flux:table.cell>{{ $backup['created_at'] }}</flux:table.cell>
                    <flux:table.cell align="end">
                        <div class="flex gap-2 justify-end">
                            @if ($isRollback)
                                <flux:button size="sm" variant="ghost"
                                    @click="confirmRollback = '{{ $backup['filename'] }}'; rollbackDirection = '{{ $isRollbackProd ? 'production' : 'local' }}'">
                                    ↺ Rollback
                                </flux:button>
                            @else
                                <flux:button size="sm" variant="ghost"
                                    @click="confirm = '{{ $backup['filename'] }}'; confirmType = 'restore'">
                                    Restore
                                </flux:button>
                            @endif
                            <flux:button size="sm" variant="ghost"
                                @click="confirmDelete = '{{ $backup['filename'] }}'">
                                Delete
                            </flux:button>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5">
                        <div class="py-10 text-center text-zinc-500 text-sm">
                            No backups found. Create one using the buttons above.
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

{{-- Rollback modal --}}
<div x-show="confirmRollback !== null" x-cloak
    class="fixed inset-0 z-50 flex items-center justify-center bg-black/70"
    @keydown.escape.window="confirmRollback = null; rollbackDirection = null">
    <div class="bg-zinc-900 border border-zinc-700 rounded-xl p-6 w-full max-w-md shadow-2xl">
        <flux:heading level="2" class="mb-2">Confirm Rollback</flux:heading>
        <p class="text-zinc-400 text-sm mb-1">
            This will reverse your last sync by restoring
            <span class="text-white font-semibold" x-text="rollbackDirection === 'production' ? 'production' : 'local'"></span>
            to the state captured in:
        </p>
        <p class="text-white font-mono text-xs mb-4 bg-zinc-800 rounded px-3 py-2 break-all" x-text="confirmRollback"></p>
        <div x-show="rollbackDirection === 'production'" class="mb-4 p-3 bg-amber-900/30 border border-amber-800 rounded-lg text-amber-300 text-xs">
            This will overwrite the <strong>production database</strong> via SSH. This action cannot be undone.
        </div>
        <div x-show="rollbackDirection !== 'production'" class="mb-4 p-3 bg-teal-900/30 border border-teal-800 rounded-lg text-teal-300 text-xs">
            This will overwrite your <strong>local database</strong>. This action cannot be undone.
        </div>
        <form method="POST" action="{{ route('db-sync.rollback') }}">
            @csrf
            <input type="hidden" name="filename" :value="confirmRollback">
            <div class="flex gap-3 justify-end">
                <flux:button type="button" variant="ghost" @click="confirmRollback = null; rollbackDirection = null">Cancel</flux:button>
                <flux:button type="submit" variant="filled">Yes, Rollback</flux:button>
            </div>
        </form>
    </div>
</div>

{{-- Delete modal --}}
<div x-show="confirmDelete !== null" x-cloak
    class="fixed inset-0 z-50 flex items-center justify-center bg-black/70"
    @keydown.escape.window="confirmDelete = null">
    <div class="bg-zinc-900 border border-zinc-700 rounded-xl p-6 w-full max-w-sm shadow-2xl">
        <flux:heading level="2" class="mb-2">Delete Backup</flux:heading>
        <p class="text-zinc-400 text-sm mb-5">
            Permanently delete <span class="text-white font-mono" x-text="confirmDelete"></span>?
            This cannot be undone.
        </p>
        <form method="POST" action="{{ route('db-sync.delete') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="filename" :value="confirmDelete">
            <div class="flex gap-3 justify-end">
                <flux:button type="button" variant="ghost" @click="confirmDelete = null">Cancel</flux:button>
                <flux:button type="submit" variant="danger">Delete</flux:button>
            </div>
        </form>
    </div>
</div>

{{-- Restore modal --}}
<div x-show="confirm !== null" x-cloak
    class="fixed inset-0 z-50 flex items-center justify-center bg-black/70"
    @keydown.escape.window="confirm = null; confirmType = null">
    <div class="bg-zinc-900 border border-zinc-700 rounded-xl p-6 w-full max-w-sm shadow-2xl">
        <template x-if="confirmType === 'restore'">
            <div>
                <flux:heading level="2" class="mb-2">Confirm Restore</flux:heading>
                <p class="text-zinc-400 text-sm mb-5">
                    This will overwrite your current database with
                    <span class="text-white font-mono" x-text="confirm"></span>.
                    This action cannot be undone.
                </p>
                <form method="POST" action="{{ route('db-sync.restore') }}">
                    @csrf
                    <input type="hidden" name="filename" :value="confirm">
                    <div class="flex gap-3 justify-end">
                        <flux:button type="button" variant="ghost" @click="confirm = null; confirmType = null">Cancel</flux:button>
                        <flux:button type="submit" variant="danger">Yes, Restore</flux:button>
                    </div>
                </form>
            </div>
        </template>
    </div>
</div>

</div>
@endsection
