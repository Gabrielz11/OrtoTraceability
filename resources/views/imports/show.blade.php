@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <a href="{{ route('imports.index') }}" class="text-xs font-medium text-primary hover:underline">&larr; Voltar às Importações</a>
            <h1 class="text-2xl font-bold text-text-primary mt-1">
                Prévia de Staging — Lote #{{ $batch->id }} ({{ $batch->import_type }})
            </h1>
            <p class="text-xs text-text-secondary font-mono">{{ $batch->original_filename }} · SHA-256: {{ $batch->file_sha256 }}</p>
        </div>

        @if($batch->status === 'staged' && $batch->valid_rows > 0 && !$replacements)
        <form method="POST" action="{{ route('imports.commit', $batch) }}">
            @csrf
            <button type="submit" class="bg-success text-white text-sm font-semibold rounded-xl px-5 py-2.5 hover:bg-green-700 transition">
                Confirmar Commit ({{ $batch->valid_rows }} válidas)
            </button>
        </form>
        @endif
    </div>

    @if(session('success'))
        <div class="p-4 rounded-xl bg-green-50 border border-green-200 text-green-800 text-sm">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="p-4 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm">{{ session('error') }}</div>
    @endif

    @if($batch->status === 'staged' && $replacements)
    <form method="POST" action="{{ route('imports.commit', $batch) }}" class="bg-white border border-amber-300 rounded-2xl p-5 flex flex-col gap-4">
        @csrf
        <div>
            <h2 class="text-base font-bold text-text-primary">{{ __('Faturas vigentes que serão substituídas') }}</h2>
            <p class="text-xs text-text-secondary mt-1">{{ __('Confira antes de confirmar. Sem a autorização abaixo, o lote inteiro é recusado.') }}</p>
        </div>

        @foreach($replacements as $replacement)
        <div class="border border-border rounded-xl p-3 space-y-2">
            <input type="hidden" name="replaces[]" value="{{ $replacement['current_id'] }}">
            <p class="text-sm font-bold text-text-primary">
                {{ $replacement['document_ref'] }} · {{ __('Cirurgia') }} #{{ $replacement['surgery_id'] }}
                <span class="font-normal text-text-secondary">· {{ __('Revisão') }} {{ $replacement['revision'] }} · {{ __('Origem') }}: {{ $replacement['source_system'] }}</span>
            </p>
            @if($replacement['changes'])
            <div class="overflow-x-auto">
                <table class="min-w-full text-xs">
                    <thead class="text-text-secondary text-left">
                        <tr>
                            <th class="py-1 pr-4">{{ __('Linha') }}</th>
                            <th class="py-1 pr-4">{{ __('Quantidade') }}</th>
                            <th class="py-1">{{ __('Valor total') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border font-mono text-text-primary">
                        @foreach($replacement['changes'] as $change)
                        <tr>
                            <td class="py-1 pr-4">{{ $change['line'] }}</td>
                            <td class="py-1 pr-4 whitespace-nowrap">{{ $change['quantity_from'] ?? '—' }} → {{ $change['quantity_to'] ?? '—' }}</td>
                            <td class="py-1 whitespace-nowrap">{{ $change['total_from'] ?? '—' }} → {{ $change['total_to'] ?? '—' }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @else
                <p class="text-xs text-text-secondary">{{ __('Quantidade e valor não mudam; mudam outros campos das linhas.') }}</p>
            @endif
        </div>
        @endforeach

        <label class="flex items-center gap-2 text-sm text-text-primary">
            <input type="checkbox" name="authorize_replacement" value="1" @checked(old('authorize_replacement'))>
            {{ __('Autorizo substituir as faturas listadas') }}
        </label>
        <label class="block">
            <span class="block text-xs font-semibold text-text-secondary mb-1">{{ __('Motivo da substituição') }}</span>
            <input type="text" name="replacement_reason" maxlength="200" value="{{ old('replacement_reason') }}" placeholder="{{ __('Não informe dados do paciente.') }}" class="w-full rounded-xl border border-border px-3 py-2 text-sm bg-white">
        </label>
        <button type="submit" class="bg-success text-white text-sm font-semibold rounded-xl px-5 py-2.5 hover:bg-green-700 transition self-start">
            Confirmar Commit ({{ $batch->valid_rows }} válidas)
        </button>
    </form>
    @endif

    <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
        <div class="bg-white border border-border rounded-2xl p-4">
            <p class="text-xs font-semibold uppercase text-text-secondary">Status</p>
            <p class="text-lg font-bold text-text-primary mt-1">{{ $batch->status }}</p>
        </div>
        <div class="bg-white border border-border rounded-2xl p-4">
            <p class="text-xs font-semibold uppercase text-text-secondary">Válidas</p>
            <p class="text-lg font-bold text-success mt-1">{{ $batch->valid_rows }}</p>
        </div>
        <div class="bg-white border border-border rounded-2xl p-4">
            <p class="text-xs font-semibold uppercase text-text-secondary">Rejeitadas</p>
            <p class="text-lg font-bold text-danger mt-1">{{ $batch->rejected_rows }}</p>
        </div>
        <div class="bg-white border border-border rounded-2xl p-4">
            <p class="text-xs font-semibold uppercase text-text-secondary">Efetivadas</p>
            <p class="text-lg font-bold text-primary mt-1">{{ $batch->committed_rows }}</p>
        </div>
    </div>

    <div class="bg-white border border-border rounded-2xl overflow-hidden">
        <table class="min-w-full divide-y divide-border text-sm">
            <thead class="bg-surface text-xs uppercase text-text-secondary">
                <tr>
                    <th class="px-4 py-3 text-left">Linha</th>
                    <th class="px-4 py-3 text-left">Status</th>
                    <th class="px-4 py-3 text-left">Conteúdo Bruto</th>
                    <th class="px-4 py-3 text-left">Erros / Destino</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach($batch->records as $rec)
                <tr class="{{ $rec->status === 'rejected' ? 'bg-red-50/40' : '' }}">
                    <td class="px-4 py-3 font-mono text-xs">#{{ $rec->row_number }}</td>
                    <td class="px-4 py-3">
                        <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold
                            {{ $rec->status === 'committed' ? 'bg-green-100 text-green-700' : ($rec->status === 'valid' ? 'bg-blue-100 text-blue-700' : 'bg-red-100 text-red-700') }}">
                            {{ $rec->status }}
                        </span>
                    </td>
                    <td class="px-4 py-3 font-mono text-xs text-text-secondary">
                        {{ json_encode($rec->raw_payload, JSON_UNESCAPED_UNICODE) }}
                    </td>
                    <td class="px-4 py-3 text-xs">
                        @if(!empty($rec->error_messages))
                            <ul class="list-disc pl-4 text-danger space-y-0.5">
                                @foreach($rec->error_messages as $err)
                                    <li>{{ $err }}</li>
                                @endforeach
                            </ul>
                        @elseif($rec->target_entity_id)
                            <span class="text-success font-mono">{{ $rec->target_entity_type }} #{{ $rec->target_entity_id }}</span>
                        @else
                            <span class="text-text-secondary">Pronta para commit</span>
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
