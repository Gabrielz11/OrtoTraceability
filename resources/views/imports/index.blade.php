@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-bold text-text-primary">Importação CSV em Staging</h1>
        <p class="text-sm text-text-secondary mt-1">
            Envie arquivos CSV para prévia e validação linha a linha antes do commit transacional idempotente (protegido contra binários, scripts e Formula Injection).
        </p>
    </div>

    @if(session('success'))
        <div class="p-4 rounded-xl bg-green-50 border border-green-200 text-green-800 text-sm">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="p-4 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm">{{ session('error') }}</div>
    @endif

    <div class="bg-white border border-border rounded-2xl p-6">
        <h2 class="text-base font-semibold text-text-primary mb-4">Novo Lote em Staging</h2>
        <form method="POST" action="{{ route('imports.stage') }}" enctype="multipart/form-data" class="grid grid-cols-1 sm:grid-cols-4 gap-4 items-end">
            @csrf
            <div>
                <label class="block text-xs font-medium text-text-secondary mb-1">Tipo de Importação</label>
                <select name="import_type" class="w-full rounded-xl border border-border px-3 py-2 text-sm bg-white">
                    <option value="products">Catálogo de Produtos (products)</option>
                    <option value="billing_observations">Cobrança Observada (billing_observations)</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-text-secondary mb-1">Sistema de Origem</label>
                <input type="text" name="source_system" value="csv_upload" maxlength="64"
                       class="w-full rounded-xl border border-border px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-xs font-medium text-text-secondary mb-1">Arquivo CSV (máx. 5 MB)</label>
                <input type="file" name="csv_file" accept=".csv,.txt" required
                       class="w-full text-sm text-text-secondary">
            </div>
            <button type="submit" class="bg-primary text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-blue-700 transition">
                Analisar em Staging
            </button>
        </form>
        <div class="mt-4 text-xs text-text-secondary space-y-1">
            <p><strong>products:</strong> <code>codigo,nome,fabricante,tipo,categoria,requer_lote,requer_numero_serie</code></p>
            <p><strong>billing_observations:</strong> <code>surgery_id,document_ref,business_line_key,product_code,quantity,unit_price,currency,line_type</code></p>
        </div>
    </div>

    <div class="bg-white border border-border rounded-2xl overflow-hidden">
        <table class="min-w-full divide-y divide-border text-sm">
            <thead class="bg-surface text-xs uppercase text-text-secondary">
                <tr>
                    <th class="px-4 py-3 text-left">Lote</th>
                    <th class="px-4 py-3 text-left">Tipo</th>
                    <th class="px-4 py-3 text-left">Arquivo</th>
                    <th class="px-4 py-3 text-left">Linhas (Válidas / Rejeitadas)</th>
                    <th class="px-4 py-3 text-left">Status</th>
                    <th class="px-4 py-3 text-right">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse($batches as $batch)
                <tr class="hover:bg-surface/60">
                    <td class="px-4 py-3 font-semibold">#{{ $batch->id }}</td>
                    <td class="px-4 py-3 font-mono text-xs">{{ $batch->import_type }}</td>
                    <td class="px-4 py-3">
                        <div class="font-medium text-text-primary">{{ $batch->original_filename }}</div>
                        <div class="font-mono text-[11px] text-text-secondary">SHA-256: {{ substr($batch->file_sha256, 0, 16) }}…</div>
                    </td>
                    <td class="px-4 py-3 text-xs">
                        Total: <strong>{{ $batch->total_rows }}</strong> ·
                        <span class="text-success font-semibold">{{ $batch->valid_rows }} válidas</span> ·
                        <span class="text-danger font-semibold">{{ $batch->rejected_rows }} rejeitadas</span>
                    </td>
                    <td class="px-4 py-3">
                        <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $batch->status === 'committed' ? 'bg-green-100 text-green-700' : 'bg-amber-100 text-amber-800' }}">
                            {{ $batch->status }}
                        </span>
                    </td>
                    <td class="px-4 py-3 text-right">
                        <a href="{{ route('imports.show', $batch) }}" class="text-primary font-semibold hover:underline">Abrir prévia</a>
                    </td>
                </tr>
                @empty
                <tr><td colspan="6" class="px-4 py-8 text-center text-text-secondary">Nenhum lote importado ainda.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div>{{ $batches->links() }}</div>
</div>
@endsection
