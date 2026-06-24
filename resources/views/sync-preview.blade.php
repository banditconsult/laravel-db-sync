@extends(config('db-sync.ui.layout') ?? 'db-sync::layouts.app')

@section('title', 'Sync Preview')

@section('content')
<div>

    {{-- Header --}}
    <div class="flex items-center justify-between mb-8">
        <div>
            <a href="{{ route('db-sync.index') }}"
               class="text-gray-500 hover:text-gray-300 text-sm mb-2 inline-flex items-center gap-1 transition">
                ← Back
            </a>
            <h1 class="text-2xl font-bold text-white mt-1">
                {{ isset($direction) && $direction === 'to-production' ? 'Sync to Production — Preview' : 'Sync from Production — Preview' }}
            </h1>
            <p class="text-gray-400 text-sm mt-1">
                {{ isset($direction) && $direction === 'to-production' ? 'What your local changes will push to production' : 'What production will apply to your local database' }}
                &nbsp;·&nbsp; backup: <span class="font-mono text-gray-300">{{ $filename }}</span>
            </p>
        </div>
    </div>

    {{-- Summary cards --}}
    <div class="grid grid-cols-3 gap-4 mb-8">
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-5">
            <div class="text-gray-400 text-xs font-medium uppercase tracking-wide mb-1">Tables affected</div>
            <div class="text-3xl font-bold text-white">{{ count($diff) }}</div>
        </div>
        <div class="bg-gray-900 border border-emerald-900/50 rounded-xl p-5">
            <div class="text-gray-400 text-xs font-medium uppercase tracking-wide mb-1">Records to insert</div>
            <div class="text-3xl font-bold text-emerald-400">{{ number_format($totalInsert) }}</div>
        </div>
        <div class="bg-gray-900 border border-amber-900/50 rounded-xl p-5">
            <div class="text-gray-400 text-xs font-medium uppercase tracking-wide mb-1">Records to update</div>
            <div class="text-3xl font-bold text-amber-400">{{ number_format($totalUpdate) }}</div>
        </div>
    </div>

    @if (count($diff) === 0)
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-10 text-center text-gray-500">
            No changes detected. Your local database is already up to date with this backup.
        </div>
    @else

        {{-- Diff table --}}
        <div class="space-y-2 mb-8">
            @foreach ($diff as $row)
            <div x-data="{ open: false }" class="bg-gray-900 border border-gray-800 rounded-xl overflow-hidden">

                {{-- Row header (clickable) --}}
                <button type="button" @click="open = !open"
                    class="w-full flex items-center justify-between px-5 py-4 text-left hover:bg-gray-800/50 transition">
                    <div class="flex items-center gap-4">
                        <svg x-bind:class="open ? 'rotate-90' : ''"
                             class="w-4 h-4 text-gray-500 transition-transform shrink-0"
                             fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                        </svg>
                        <span class="font-mono text-gray-200 font-medium">{{ $row['table'] }}</span>
                    </div>
                    <div class="flex items-center gap-6 text-sm">
                        <span class="text-gray-500">
                            {{ number_format($row['local_count']) }} local
                            → {{ number_format($row['backup_count']) }} in backup
                        </span>
                        @if ($row['to_insert'] > 0)
                            <span class="inline-flex items-center gap-1 text-emerald-400 font-medium">
                                <span>+{{ number_format($row['to_insert']) }}</span>
                                <span class="text-xs text-emerald-600">insert</span>
                            </span>
                        @endif
                        @if ($row['to_update'] > 0)
                            <span class="inline-flex items-center gap-1 text-amber-400 font-medium">
                                <span>~{{ number_format($row['to_update']) }}</span>
                                <span class="text-xs text-amber-600">update</span>
                            </span>
                        @endif
                    </div>
                </button>

                {{-- Expanded detail --}}
                <div x-show="open" x-cloak class="border-t border-gray-800">

                    {{-- Inserts --}}
                    @if (!empty($row['sample_inserts']))
                        <div class="p-5">
                            <h4 class="text-xs font-semibold text-emerald-400 uppercase tracking-wide mb-3">
                                New records
                                @if ($row['to_insert'] > $row['limit'])
                                    <span class="text-gray-500 font-normal normal-case">
                                        — showing {{ $row['limit'] }} of {{ number_format($row['to_insert']) }}
                                    </span>
                                @endif
                            </h4>
                            <div class="overflow-x-auto rounded-lg border border-gray-800">
                                <table class="text-xs w-full">
                                    <thead>
                                        <tr class="border-b border-gray-800 bg-gray-800/50">
                                            @foreach (array_keys($row['sample_inserts'][0]) as $col)
                                                <th class="px-3 py-2 text-left text-gray-400 font-medium whitespace-nowrap">
                                                    {{ $col }}
                                                </th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-800">
                                        @foreach ($row['sample_inserts'] as $record)
                                            <tr class="hover:bg-gray-800/30">
                                                @foreach ($record as $val)
                                                    <td class="px-3 py-2 text-gray-300 font-mono max-w-[200px] truncate"
                                                        title="{{ $val }}">
                                                        {{ is_null($val) ? 'NULL' : (strlen((string)$val) > 40 ? substr($val, 0, 40).'…' : $val) }}
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif

                    {{-- Updates --}}
                    @if (!empty($row['sample_updates']))
                        <div class="p-5 {{ !empty($row['sample_inserts']) ? 'border-t border-gray-800' : '' }}">
                            <h4 class="text-xs font-semibold text-amber-400 uppercase tracking-wide mb-3">
                                Changed records
                                @if ($row['to_update'] > $row['limit'])
                                    <span class="text-gray-500 font-normal normal-case">
                                        — showing {{ $row['limit'] }} of {{ number_format($row['to_update']) }}
                                    </span>
                                @endif
                            </h4>
                            <div class="space-y-3">
                                @foreach ($row['sample_updates'] as $update)
                                    <div class="rounded-lg border border-gray-700 overflow-hidden">
                                        <div class="px-3 py-1.5 bg-gray-800 text-xs text-gray-400 font-mono">
                                            id: {{ $update['pk_value'] }}
                                        </div>
                                        <table class="text-xs w-full">
                                            <thead>
                                                <tr class="border-b border-gray-800 bg-gray-800/30">
                                                    <th class="px-3 py-2 text-left text-gray-500 font-medium w-1/4">Field</th>
                                                    <th class="px-3 py-2 text-left text-gray-500 font-medium w-[37.5%]">Current (local)</th>
                                                    <th class="px-3 py-2 text-left text-gray-500 font-medium w-[37.5%]">Incoming (backup)</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-gray-800">
                                                @foreach ($update['changes'] as $field => $change)
                                                    <tr>
                                                        <td class="px-3 py-2 text-gray-400 font-mono">{{ $field }}</td>
                                                        <td class="px-3 py-2 text-rose-300 font-mono max-w-0 truncate"
                                                            title="{{ $change['old'] }}">
                                                            {{ is_null($change['old']) ? 'NULL' : (strlen((string)$change['old']) > 50 ? substr($change['old'], 0, 50).'…' : $change['old']) }}
                                                        </td>
                                                        <td class="px-3 py-2 text-emerald-300 font-mono max-w-0 truncate"
                                                            title="{{ $change['new'] }}">
                                                            {{ is_null($change['new']) ? 'NULL' : (strlen((string)$change['new']) > 50 ? substr($change['new'], 0, 50).'…' : $change['new']) }}
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                </div>
            </div>
            @endforeach
        </div>

        {{-- Note --}}
        <p class="text-gray-600 text-xs mb-6">
            Updates shown where backup <code class="text-gray-500">updated_at</code> is newer than local.
            No records will be deleted. This is a merge.
        </p>

        {{-- Actions --}}
        <div class="flex items-center gap-4">
            <form method="POST" action="{{ route('db-sync.sync') }}">
                @csrf
                @if (isset($direction) && $direction === 'to-production')
                    <input type="hidden" name="environment" value="local">
                    <input type="hidden" name="target" value="production">
                    <button type="submit"
                        class="px-6 py-2.5 bg-orange-600 hover:bg-orange-500 rounded-lg text-sm font-semibold transition">
                        Push to Production
                    </button>
                @else
                    <input type="hidden" name="environment" value="production">
                    <button type="submit"
                        class="px-6 py-2.5 bg-emerald-600 hover:bg-emerald-500 rounded-lg text-sm font-semibold transition">
                        Apply Sync
                    </button>
                @endif
            </form>
            <a href="{{ route('db-sync.index') }}"
               class="px-6 py-2.5 bg-gray-700 hover:bg-gray-600 rounded-lg text-sm font-medium transition">
                Cancel
            </a>
        </div>

    @endif

</div>
@endsection
