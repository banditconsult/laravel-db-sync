@extends(config('db-sync.ui.layout') ?? 'db-sync::layouts.app')

@section('title', 'DB Sync — Docs')

@section('content')
<div>

    {{-- Header --}}
    <div class="flex items-center justify-between mb-8">
        <div>
            <a href="{{ route('db-sync.index') }}"
               class="text-gray-500 hover:text-gray-300 text-sm mb-2 inline-flex items-center gap-1 transition">
                ← Back
            </a>
            <h1 class="text-2xl font-bold text-white mt-1">Documentation</h1>
            <p class="text-gray-400 text-sm mt-1">banditconsult/laravel-db-sync</p>
        </div>
    </div>

    {{-- Rendered markdown --}}
    <div id="docs-content" class="prose-content bg-gray-900 border border-gray-800 rounded-xl p-8 text-sm leading-relaxed">
        <div id="md-render"></div>
    </div>

</div>

{{-- marked.js for markdown rendering --}}
<script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>

<script>
    const raw = @json($markdown);
    document.getElementById('md-render').innerHTML = marked.parse(raw);
</script>

<style>
    .prose-content { color: #d1d5db; }

    .prose-content h1,
    .prose-content h2,
    .prose-content h3,
    .prose-content h4 {
        color: #f9fafb;
        font-weight: 700;
        line-height: 1.3;
    }
    .prose-content h1 { font-size: 1.6rem; margin: 0 0 1rem; }
    .prose-content h2 { font-size: 1.25rem; margin: 2.2rem 0 0.75rem; padding-bottom: 0.4rem; border-bottom: 1px solid #374151; }
    .prose-content h3 { font-size: 1rem; margin: 1.5rem 0 0.5rem; color: #e5e7eb; }
    .prose-content h4 { font-size: 0.875rem; margin: 1rem 0 0.4rem; color: #d1d5db; }

    .prose-content p  { margin: 0.65rem 0; }
    .prose-content ul,
    .prose-content ol { padding-left: 1.4rem; margin: 0.5rem 0; }
    .prose-content li { margin: 0.25rem 0; }

    .prose-content a  { color: #818cf8; text-decoration: underline; }
    .prose-content a:hover { color: #a5b4fc; }

    .prose-content strong { color: #f3f4f6; font-weight: 600; }
    .prose-content em    { color: #9ca3af; font-style: italic; }
    .prose-content hr    { border-color: #374151; margin: 2rem 0; }

    .prose-content code {
        background: #111827;
        color: #a5b4fc;
        padding: 0.1rem 0.35rem;
        border-radius: 0.25rem;
        font-family: ui-monospace, monospace;
        font-size: 0.8rem;
    }

    .prose-content pre {
        background: #111827;
        border: 1px solid #374151;
        border-radius: 0.5rem;
        padding: 1rem 1.25rem;
        overflow-x: auto;
        margin: 0.75rem 0;
    }
    .prose-content pre code {
        background: transparent;
        color: #e5e7eb;
        padding: 0;
        font-size: 0.78rem;
    }

    .prose-content table {
        width: 100%;
        border-collapse: collapse;
        margin: 0.75rem 0;
        font-size: 0.8rem;
    }
    .prose-content th {
        background: #1f2937;
        color: #9ca3af;
        text-align: left;
        padding: 0.5rem 0.75rem;
        border: 1px solid #374151;
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.7rem;
        letter-spacing: 0.05em;
    }
    .prose-content td {
        padding: 0.5rem 0.75rem;
        border: 1px solid #374151;
        color: #d1d5db;
        vertical-align: top;
    }
    .prose-content tr:nth-child(even) td { background: #111827; }
    .prose-content tr:hover td { background: #1f2937; }

    .prose-content blockquote {
        border-left: 3px solid #4f46e5;
        padding: 0.4rem 0 0.4rem 1rem;
        margin: 0.75rem 0;
        color: #9ca3af;
        background: #111827;
        border-radius: 0 0.375rem 0.375rem 0;
    }
</style>
@endsection
