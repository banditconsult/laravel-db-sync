@extends(config('db-sync.ui.layout') ?? 'db-sync::layouts.app')

@section('title', 'DB Sync Manager')

@section('content')
<div x-data="dbSyncQueue()" x-init="init()">

{{-- Queue status bar --}}
<div class="mb-6 bg-gray-900 border border-gray-800 rounded-xl text-sm overflow-hidden">

    {{-- Top row: status + controls --}}
    <div class="px-5 py-3.5 flex items-center justify-between gap-4">
        <div class="flex items-center gap-5">
            {{-- Worker dot + label --}}
            <div class="flex items-center gap-2">
                <span
                    :class="running ? 'bg-emerald-400 shadow-[0_0_6px_1px_rgba(52,211,153,0.6)] animate-pulse' : 'bg-gray-600'"
                    class="inline-block w-2.5 h-2.5 rounded-full transition-all duration-500">
                </span>
                <span class="text-gray-300 font-medium" x-text="running ? 'Worker running' : 'Worker stopped'"></span>
            </div>

            {{-- Pending count (clickable to expand job list) --}}
            <button x-show="pending > 0" @click="showJobs = !showJobs"
                class="flex items-center gap-1.5 text-indigo-300 hover:text-indigo-200 transition">
                <svg class="w-3.5 h-3.5 animate-spin" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/>
                </svg>
                <span x-text="pending + (pending === 1 ? ' job queued' : ' jobs queued')"></span>
                <svg :class="showJobs ? 'rotate-180' : ''" class="w-3 h-3 transition-transform" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                </svg>
            </button>
            <span x-show="pending === 0 && !running && activity.length === 0" class="text-gray-600">No jobs queued</span>
            <span x-show="pending === 0 && running" class="text-gray-600 text-xs">Waiting for jobs…</span>

            {{-- Failed warning --}}
            <div x-show="failed.length > 0" class="relative" x-data="{ errOpen: false }">
                <button @click="errOpen = !errOpen"
                    class="flex items-center gap-1.5 text-red-400 hover:text-red-300 transition">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <span x-text="failed.length + ' failed — click to view'"></span>
                </button>
                <div x-show="errOpen" @click.outside="errOpen = false" x-cloak
                    class="absolute left-0 top-7 z-50 w-96 bg-gray-900 border border-red-900 rounded-xl shadow-2xl p-4 space-y-3">
                    <h4 class="text-xs font-semibold text-red-400 uppercase tracking-wide">Recent failures</h4>
                    <template x-for="f in failed" :key="f.uuid">
                        <div class="text-xs border-t border-gray-800 pt-2 first:border-0 first:pt-0">
                            <div class="font-semibold text-gray-200" x-text="f.job"></div>
                            <div class="text-red-300 mt-0.5 font-mono" x-text="f.error"></div>
                            <div class="text-gray-600 mt-0.5" x-text="f.failed_at"></div>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-2">
            <button x-show="!running" @click="start()" :disabled="starting"
                class="px-3 py-1.5 bg-emerald-700 hover:bg-emerald-600 disabled:opacity-50 rounded text-xs font-medium transition"
                x-text="starting ? 'Starting…' : 'Start Worker'">
            </button>
            <button x-show="running" @click="stop()"
                class="px-3 py-1.5 bg-gray-700 hover:bg-gray-600 rounded text-xs font-medium transition">
                Stop Worker
            </button>
        </div>
    </div>

    {{-- Pending jobs list --}}
    <div x-show="showJobs && pendingJobs.length > 0"
        class="border-t border-gray-800 px-5 py-3 space-y-1.5">
        <p class="text-xs text-gray-500 uppercase tracking-wide font-semibold mb-2">Queued jobs</p>
        <template x-for="j in pendingJobs" :key="j.id">
            <div class="flex items-center gap-3 text-xs">
                <span :class="j.status === 'processing'
                        ? 'bg-indigo-900/60 text-indigo-300 border-indigo-700'
                        : 'bg-gray-800 text-gray-400 border-gray-700'"
                    class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded border font-mono">
                    <span x-show="j.status === 'processing'" class="inline-block w-1.5 h-1.5 bg-indigo-400 rounded-full animate-pulse"></span>
                    <span x-show="j.status === 'waiting'" class="inline-block w-1.5 h-1.5 bg-gray-500 rounded-full"></span>
                    <span x-text="j.job"></span>
                </span>
                <span class="text-gray-600" x-text="j.status === 'processing' ? 'Processing…' : 'Waiting'"></span>
                <span class="text-gray-700 ml-auto" x-text="j.created_at"></span>
            </div>
        </template>
    </div>

    {{-- Activity log row --}}
    <div x-show="activity.length > 0"
        class="border-t border-gray-800 px-5 py-2.5 flex items-center gap-3 overflow-x-auto">
        <div class="flex items-center gap-3 shrink-0">
            <span class="text-gray-600 text-xs">Recent:</span>
            <span class="hidden sm:flex items-center gap-2 text-gray-700 text-xs">
                <span class="flex items-center gap-1"><span class="text-emerald-400">✓</span> done</span>
                <span class="flex items-center gap-1"><span class="inline-block w-1.5 h-1.5 bg-indigo-400 rounded-full"></span> running</span>
                <span class="flex items-center gap-1"><span class="text-red-400">✗</span> failed</span>
            </span>
            <button @click="clearLog()" class="text-gray-700 hover:text-gray-400 transition text-xs underline underline-offset-2">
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
</div>

<script>
function dbSyncQueue() {
    return {
        // queue state
        running:     false,
        pending:     0,
        processing:  0,
        pendingJobs: [],
        failed:      [],
        activity:    [],
        starting:    false,
        showJobs:    false,
        _timer:      null,
        // modal state (merged from inner x-data)
        confirm:          null,
        confirmType:      null,
        confirmDelete:    null,
        confirmRollback:  null,
        rollbackDirection: null,

        init() {
            this.poll().then(() => {
                // If jobs are already pending when the page loads (e.g. after a sync form submit),
                // start watching immediately so the page reloads when they finish.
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
            // Poll quickly so the UI reacts fast
            setTimeout(() => this.poll(), 500);
            setTimeout(() => this.poll(), 1200);
            setTimeout(() => this.poll(), 2500);
            // Safety: clear starting state after 7 s regardless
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

        async dispatch(env) {
            const form = new FormData();
            form.append('environment', env);
            form.append('_token', '{{ csrf_token() }}');
            await fetch('{{ route('db-sync.backup') }}', { method: 'POST', body: form });

            // Optimistic: show it in the pending list immediately
            this.pendingJobs = [...this.pendingJobs, { id: Date.now(), job: 'BackupJob (' + env + ')', status: 'waiting', created_at: new Date().toLocaleTimeString() }];
            this.pending = this.pendingJobs.length;
            this.showJobs = true;

            // Rapid-poll, then reload when done so the new file appears
            this._pollUntilDone();
        },

        _pollUntilDone() {
            const started = Date.now();
            const check = async () => {
                const before = this.pending;
                await this.poll();
                // Done when: jobs cleared AND we've been watching at least 1 s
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
    <div class="flex items-center justify-between mb-8">
        <div>
            <h1 class="text-2xl font-bold text-white">DB Sync Manager</h1>
            <p class="text-gray-400 text-sm mt-1">
                Backup, restore, and sync your database &nbsp;·&nbsp;
                <a href="{{ route('db-sync.docs') }}" class="text-indigo-400 hover:text-indigo-300 transition">Docs</a>
            </p>
        </div>
        <div class="flex gap-3">
            <button @click="dispatch('local')"
                class="px-4 py-2 bg-indigo-600 hover:bg-indigo-500 rounded-lg text-sm font-medium transition">
                Backup Local
            </button>
            <button @click="dispatch('production')"
                class="px-4 py-2 bg-violet-600 hover:bg-violet-500 rounded-lg text-sm font-medium transition">
                Backup Production
            </button>
            <a href="{{ route('db-sync.sync.preview') }}"
               class="px-4 py-2 bg-emerald-600 hover:bg-emerald-500 rounded-lg text-sm font-medium transition inline-block">
                Sync from Production
            </a>
            <a href="{{ route('db-sync.sync.preview-to-production') }}"
               class="px-4 py-2 bg-orange-600 hover:bg-orange-500 rounded-lg text-sm font-medium transition inline-block">
                Sync to Production
            </a>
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
    <div class="bg-gray-900 rounded-xl border border-gray-800 overflow-hidden">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-gray-800 text-gray-400 text-left">
                    <th class="px-5 py-3 font-medium">File</th>
                    <th class="px-5 py-3 font-medium">Environment</th>
                    <th class="px-5 py-3 font-medium">Size</th>
                    <th class="px-5 py-3 font-medium">Created</th>
                    <th class="px-5 py-3 font-medium text-right">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-800">
                @forelse ($backups as $backup)
                    @php
                        $env = $backup['environment'];
                        $isRollbackLocal = $env === 'pre-sync-from-production';
                        $isRollbackProd  = $env === 'pre-push-to-production';
                        $isRollback      = $isRollbackLocal || $isRollbackProd;
                    @endphp
                    <tr class="hover:bg-gray-800/40 transition">
                        <td class="px-5 py-3 font-mono text-xs text-gray-300">{{ $backup['filename'] }}</td>
                        <td class="px-5 py-3">
                            <span @class([
                                'inline-flex items-center px-2 py-0.5 rounded text-xs font-medium',
                                'bg-violet-900/60 text-violet-300'  => $env === 'production',
                                'bg-indigo-900/60 text-indigo-300'  => $env === 'local',
                                'bg-teal-900/60 text-teal-300'      => $isRollbackLocal,
                                'bg-amber-900/60 text-amber-300'    => $isRollbackProd,
                                'bg-orange-900/60 text-orange-300'  => $env === 'pre-sync-to-production',
                                'bg-gray-700 text-gray-400'         => !in_array($env, ['production', 'local', 'pre-sync-from-production', 'pre-push-to-production', 'pre-sync-to-production']),
                            ])>
                                @switch($env)
                                    @case('production')             Production @break
                                    @case('local')                  Local @break
                                    @case('pre-sync-from-production') ↺ Rollback local @break
                                    @case('pre-push-to-production') ↺ Rollback prod @break
                                    @case('pre-sync-to-production') Pre-sync ↑ prod @break
                                    @default {{ $env }}
                                @endswitch
                            </span>
                        </td>
                        <td class="px-5 py-3 text-gray-400">{{ $backup['size'] }}</td>
                        <td class="px-5 py-3 text-gray-400">{{ $backup['created_at'] }}</td>
                        <td class="px-5 py-3 text-right">
                            <div class="flex gap-2 justify-end">
                                @if ($isRollback)
                                    {{-- Rollback button for pre-sync snapshots --}}
                                    <button
                                        @click="confirmRollback = '{{ $backup['filename'] }}'; rollbackDirection = '{{ $isRollbackProd ? 'production' : 'local' }}'"
                                        class="px-3 py-1.5 {{ $isRollbackProd ? 'bg-amber-700/60 hover:bg-amber-600' : 'bg-teal-700/60 hover:bg-teal-600' }} rounded text-xs font-medium transition">
                                        ↺ Rollback
                                    </button>
                                @else
                                    {{-- Standard restore for regular backups --}}
                                    <button
                                        @click="confirm = '{{ $backup['filename'] }}'; confirmType = 'restore'"
                                        class="px-3 py-1.5 bg-rose-700/60 hover:bg-rose-600 rounded text-xs font-medium transition">
                                        Restore
                                    </button>
                                @endif
                                <button
                                    @click="confirmDelete = '{{ $backup['filename'] }}'"
                                    class="px-3 py-1.5 bg-gray-700 hover:bg-gray-600 rounded text-xs font-medium transition">
                                    Delete
                                </button>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-5 py-10 text-center text-gray-500">
                            No backups found. Create one using the buttons above.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- Rollback confirmation modal --}}
    <div
        x-show="confirmRollback !== null"
        x-cloak
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/70"
        @keydown.escape.window="confirmRollback = null; rollbackDirection = null">

        <div class="bg-gray-900 border border-gray-700 rounded-xl p-6 w-full max-w-md shadow-2xl">
            <h3 class="text-lg font-semibold text-white mb-2">Confirm Rollback</h3>
            <p class="text-gray-400 text-sm mb-1">
                This will reverse your last sync by restoring
                <span class="text-white font-semibold" x-text="rollbackDirection === 'production' ? 'production' : 'local'"></span>
                to the state captured in:
            </p>
            <p class="text-white font-mono text-xs mb-4 bg-gray-800 rounded px-3 py-2 break-all" x-text="confirmRollback"></p>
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
                    <button type="button" @click="confirmRollback = null; rollbackDirection = null"
                        class="px-4 py-2 bg-gray-700 hover:bg-gray-600 rounded-lg text-sm transition">
                        Cancel
                    </button>
                    <button type="submit"
                        :class="rollbackDirection === 'production'
                            ? 'bg-amber-600 hover:bg-amber-500'
                            : 'bg-teal-600 hover:bg-teal-500'"
                        class="px-4 py-2 rounded-lg text-sm font-medium transition">
                        Yes, Rollback
                    </button>
                </div>
            </form>
        </div>
    </div>

    {{-- Delete confirmation modal --}}
    <div
        x-show="confirmDelete !== null"
        x-cloak
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/70"
        @keydown.escape.window="confirmDelete = null">

        <div class="bg-gray-900 border border-gray-700 rounded-xl p-6 w-full max-w-sm shadow-2xl">
            <h3 class="text-lg font-semibold text-white mb-2">Delete Backup</h3>
            <p class="text-gray-400 text-sm mb-5">
                Permanently delete
                <span class="text-white font-mono" x-text="confirmDelete"></span>?
                This cannot be undone.
            </p>
            <form method="POST" action="{{ route('db-sync.delete') }}">
                @csrf
                @method('DELETE')
                <input type="hidden" name="filename" :value="confirmDelete">
                <div class="flex gap-3 justify-end">
                    <button type="button" @click="confirmDelete = null"
                        class="px-4 py-2 bg-gray-700 hover:bg-gray-600 rounded-lg text-sm transition">
                        Cancel
                    </button>
                    <button type="submit"
                        class="px-4 py-2 bg-red-700 hover:bg-red-600 rounded-lg text-sm font-medium transition">
                        Delete
                    </button>
                </div>
            </form>
        </div>
    </div>

    {{-- Restore confirmation modal --}}
    <div
        x-show="confirm !== null"
        x-cloak
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/70"
        @keydown.escape.window="confirm = null; confirmType = null">

        <div class="bg-gray-900 border border-gray-700 rounded-xl p-6 w-full max-w-sm shadow-2xl">
            <template x-if="confirmType === 'restore'">
                <div>
                    <h3 class="text-lg font-semibold text-white mb-2">Confirm Restore</h3>
                    <p class="text-gray-400 text-sm mb-5">
                        This will overwrite your current database with
                        <span class="text-white font-mono" x-text="confirm"></span>.
                        This action cannot be undone.
                    </p>
                    <form method="POST" action="{{ route('db-sync.restore') }}">
                        @csrf
                        <input type="hidden" name="filename" :value="confirm">
                        <div class="flex gap-3 justify-end">
                            <button type="button" @click="confirm = null; confirmType = null"
                                class="px-4 py-2 bg-gray-700 hover:bg-gray-600 rounded-lg text-sm transition">
                                Cancel
                            </button>
                            <button type="submit"
                                class="px-4 py-2 bg-rose-600 hover:bg-rose-500 rounded-lg text-sm font-medium transition">
                                Yes, Restore
                            </button>
                        </div>
                    </form>
                </div>
            </template>
        </div>
    </div>

</div>
@endsection
