@extends(config('db-sync.ui.layout') ?? 'db-sync::layouts.app')

@section('title', 'DB Sync Manager')

@section('content')
<div x-data="{ confirm: null, confirmType: null, confirmDelete: null }">

    {{-- Header --}}
    <div class="flex items-center justify-between mb-8">
        <div>
            <h1 class="text-2xl font-bold text-white">DB Sync Manager</h1>
            <p class="text-gray-400 text-sm mt-1">Backup, restore, and sync your database</p>
        </div>
        <div class="flex gap-3">
            <form method="POST" action="{{ route('db-sync.backup') }}">
                @csrf
                <input type="hidden" name="environment" value="local">
                <button type="submit"
                    class="px-4 py-2 bg-indigo-600 hover:bg-indigo-500 rounded-lg text-sm font-medium transition">
                    Backup Local
                </button>
            </form>
            <form method="POST" action="{{ route('db-sync.backup') }}">
                @csrf
                <input type="hidden" name="environment" value="production">
                <button type="submit"
                    class="px-4 py-2 bg-violet-600 hover:bg-violet-500 rounded-lg text-sm font-medium transition">
                    Backup Production
                </button>
            </form>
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
                    <tr class="hover:bg-gray-800/40 transition">
                        <td class="px-5 py-3 font-mono text-xs text-gray-300">{{ $backup['filename'] }}</td>
                        <td class="px-5 py-3">
                            @php $env = $backup['environment']; @endphp
                            <span @class([
                                'inline-flex items-center px-2 py-0.5 rounded text-xs font-medium',
                                'bg-violet-900/60 text-violet-300' => $env === 'production',
                                'bg-indigo-900/60 text-indigo-300' => $env === 'local',
                                'bg-teal-900/60 text-teal-300'     => $env === 'pre-sync-from-production',
                                'bg-orange-900/60 text-orange-300' => $env === 'pre-sync-to-production',
                                'bg-gray-700 text-gray-400'        => !in_array($env, ['production', 'local', 'pre-sync-from-production', 'pre-sync-to-production']),
                            ])>
                                @switch($env)
                                    @case('production') Production @break
                                    @case('local') Local @break
                                    @case('pre-sync-from-production') Pre-sync ↓ prod @break
                                    @case('pre-sync-to-production') Pre-sync ↑ prod @break
                                    @default {{ $env }}
                                @endswitch
                            </span>
                        </td>
                        <td class="px-5 py-3 text-gray-400">{{ $backup['size'] }}</td>
                        <td class="px-5 py-3 text-gray-400">{{ $backup['created_at'] }}</td>
                        <td class="px-5 py-3 text-right">
                            <div class="flex gap-2 justify-end">
                                <button
                                    @click="confirm = '{{ $backup['filename'] }}'; confirmType = 'restore'"
                                    class="px-3 py-1.5 bg-rose-700/60 hover:bg-rose-600 rounded text-xs font-medium transition">
                                    Restore
                                </button>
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

    {{-- Confirmation modal --}}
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
