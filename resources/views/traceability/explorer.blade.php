@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-bold text-text-primary">Traceability Explorer</h1>
        <p class="text-sm text-text-secondary mt-1">
            Busca direta e reversa por <strong>lote</strong>, <strong>número de série</strong> ou <strong>produto</strong> com saldos por local/estado, casos cirúrgicos impactados, linha do tempo do ledger e evidências.
        </p>
    </div>

    <form method="GET" action="{{ route('traceability.explorer') }}" class="bg-surface border border-border rounded-2xl p-4 flex flex-col sm:flex-row gap-3">
        <input type="text"
               name="q"
               value="{{ $result['query'] }}"
               placeholder="Digite lote (ex: S001), número de série (ex: SN-001) ou produto..."
               class="flex-1 rounded-xl border border-border px-4 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-primary">

        <select name="type" class="rounded-xl border border-border px-3 py-2.5 text-sm bg-white">
            <option value="auto" @selected($result['type'] === 'auto')>Automático</option>
            <option value="lot" @selected($result['type'] === 'lot')>Lote</option>
            <option value="serial" @selected($result['type'] === 'serial')>Número de Série</option>
            <option value="product" @selected($result['type'] === 'product')>Produto</option>
        </select>

        <button type="submit" class="bg-primary text-white text-sm font-semibold rounded-xl px-6 py-2.5 hover:bg-blue-700 transition">
            Rastrear
        </button>
    </form>

    @if($result['query'] !== '' && !$result['found'])
        <div class="bg-white border border-border rounded-2xl p-8 text-center text-text-secondary text-sm">
            Nenhum lote, unidade serializada ou produto encontrado para <strong class="text-text-primary">"{{ $result['query'] }}"</strong> no tenant atual.
        </div>
    @elseif($result['found'])
        {{-- Resumo por estado de custódia --}}
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
            <div class="bg-white border border-border rounded-2xl p-4">
                <p class="text-xs font-semibold uppercase tracking-wider text-text-secondary">Lotes / Séries</p>
                <p class="text-xl font-bold text-text-primary mt-1">{{ $result['lots']->count() }} lotes · {{ $result['serialized_units']->count() }} séries</p>
            </div>
            <div class="bg-white border border-border rounded-2xl p-4">
                <p class="text-xs font-semibold uppercase tracking-wider text-text-secondary">Cirurgias Impactadas</p>
                <p class="text-xl font-bold text-primary mt-1">{{ $result['impacted_surgeries']->count() }}</p>
            </div>
            <div class="bg-white border border-border rounded-2xl p-4">
                <p class="text-xs font-semibold uppercase tracking-wider text-text-secondary">Eventos no Ledger</p>
                <p class="text-xl font-bold text-text-primary mt-1">{{ $result['timeline']->count() }}</p>
            </div>
            <div class="bg-white border border-border rounded-2xl p-4">
                <p class="text-xs font-semibold uppercase tracking-wider text-text-secondary">Achados / Evidências</p>
                <p class="text-xl font-bold text-text-primary mt-1">{{ $result['findings']->count() }} achados · {{ $result['evidences']->count() }} docs</p>
            </div>
        </div>

        {{-- Saldos atuais por bucket --}}
        <div class="bg-white border border-border rounded-2xl overflow-hidden">
            <div class="px-6 py-4 border-b border-border flex items-center justify-between">
                <h2 class="text-base font-semibold text-text-primary">Saldos Atuais por Localização e Estado de Custódia</h2>
                <div class="flex flex-wrap gap-2 text-xs">
                    @foreach($result['state_totals'] as $state => $qty)
                        <span class="px-2.5 py-1 rounded-full bg-surface border border-border font-mono">
                            {{ $state }}: <strong>{{ rtrim(rtrim($qty, '0'), '.') ?: '0' }}</strong>
                        </span>
                    @endforeach
                </div>
            </div>
            <table class="min-w-full divide-y divide-border text-sm">
                <thead class="bg-surface text-xs uppercase text-text-secondary">
                    <tr>
                        <th class="px-4 py-3 text-left">Produto</th>
                        <th class="px-4 py-3 text-left">Lote / Série</th>
                        <th class="px-4 py-3 text-left">Localização</th>
                        <th class="px-4 py-3 text-left">Estado</th>
                        <th class="px-4 py-3 text-left">Cirurgia</th>
                        <th class="px-4 py-3 text-right">Quantidade</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse($result['balances'] as $b)
                    <tr>
                        <td class="px-4 py-3 font-medium text-text-primary">{{ $b->product?->codigo }} — {{ $b->product?->nome }}</td>
                        <td class="px-4 py-3 font-mono text-xs text-text-secondary">
                            Lote: {{ $b->lot?->lot_code ?? '—' }}
                            @if($b->serializedUnit)
                                · SN: {{ $b->serializedUnit->serial_number }}
                            @endif
                        </td>
                        <td class="px-4 py-3 text-text-secondary">{{ $b->location?->name ?? '—' }}</td>
                        <td class="px-4 py-3">
                            <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-slate-100 text-slate-700">{{ $b->custody_state }}</span>
                        </td>
                        <td class="px-4 py-3 text-text-secondary">
                            @if($b->surgery)
                                <a href="{{ route('surgeries.show', $b->surgery_id) }}" class="hover:underline">#{{ $b->surgery_id }} {{ $b->surgery->procedimento }}</a>
                            @else
                                —
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right font-mono font-semibold text-text-primary">{{ $b->quantity }}</td>
                    </tr>
                    @empty
                    <tr><td colspan="6" class="px-4 py-6 text-center text-text-secondary">Nenhum saldo ativo (> 0) para este filtro.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Cirurgias impactadas + Achados + Evidências --}}
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="bg-white border border-border rounded-2xl p-6">
                <h2 class="text-base font-semibold text-text-primary mb-4">Cirurgias Impactadas (Busca Reversa)</h2>
                <div class="space-y-3">
                    @forelse($result['impacted_surgeries'] as $surgery)
                    <div class="border border-border rounded-xl p-4 flex items-center justify-between">
                        <div>
                            <div class="font-semibold text-text-primary">#{{ $surgery->id }} — {{ $surgery->procedimento ?? $surgery->hospital }}</div>
                            <div class="text-xs text-text-secondary">Paciente: {{ $surgery->paciente }} · {{ $surgery->hospital }} · Status: {{ $surgery->status }}</div>
                        </div>
                        <a href="{{ route('surgeries.show', $surgery) }}" class="text-xs font-semibold text-primary hover:underline">Abrir caso</a>
                    </div>
                    @empty
                    <p class="text-sm text-text-secondary">Nenhuma cirurgia associada a este lote/série.</p>
                    @endforelse
                </div>
            </div>

            <div class="bg-white border border-border rounded-2xl p-6 space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-text-primary mb-3">Achados de Auditoria Vinculados</h2>
                    <div class="space-y-2">
                        @forelse($result['findings'] as $f)
                        <div class="border border-border rounded-xl p-3 flex items-center justify-between text-xs">
                            <div>
                                <span class="font-semibold text-text-primary">{{ $f->rule_key }}</span>
                                <span class="text-text-secondary ml-2 font-mono">{{ $f->subject_key }}</span>
                            </div>
                            <span class="px-2 py-0.5 rounded-full font-semibold {{ $f->last_outcome === 'FAIL' ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-800' }}">
                                {{ $f->last_outcome }} · {{ $f->current_status }}
                            </span>
                        </div>
                        @empty
                        <p class="text-sm text-text-secondary">Nenhum achado registrado nos casos impactados.</p>
                        @endforelse
                    </div>
                </div>

                <div>
                    <h2 class="text-base font-semibold text-text-primary mb-3">Evidências Documentais</h2>
                    <div class="space-y-2">
                        @forelse($result['evidences'] as $ev)
                        <div class="border border-border rounded-xl p-3 flex items-center justify-between text-xs">
                            <div>
                                <div class="font-medium text-text-primary">{{ $ev->original_filename }} (v{{ $ev->version }})</div>
                                <div class="font-mono text-[11px] text-text-secondary">SHA-256: {{ substr($ev->sha256, 0, 16) }}…</div>
                            </div>
                            <a href="{{ route('evidence.download', $ev) }}" class="text-primary font-semibold hover:underline">Download</a>
                        </div>
                        @empty
                        <p class="text-sm text-text-secondary">Nenhuma evidência vinculada.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>

        {{-- Linha do tempo cronológica --}}
        <div class="bg-white border border-border rounded-2xl p-6">
            <h2 class="text-base font-semibold text-text-primary mb-4">Linha do Tempo de Custódia (Ledger Append-Only)</h2>
            <div class="space-y-3">
                @foreach($result['timeline'] as $line)
                @php $ev = $line->custodyEvent; @endphp
                <div class="border border-border rounded-xl p-4 bg-surface/40 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                    <div>
                        <div class="text-xs font-semibold uppercase tracking-wider text-primary">
                            {{ $ev?->event_type }}
                            @if($ev?->reversed_event_id)
                                <span class="text-danger">(Reversão do evento #{{ $ev->reversed_event_id }})</span>
                            @endif
                        </div>
                        <div class="text-sm font-medium text-text-primary mt-0.5">
                            {{ $line->product?->codigo }} · Qtd: <span class="font-mono">{{ $line->quantity }}</span> {{ $line->uom }}
                            @if($line->lot) · Lote: <span class="font-mono">{{ $line->lot->lot_code }}</span> @endif
                            @if($line->serializedUnit) · SN: <span class="font-mono">{{ $line->serializedUnit->serial_number }}</span> @endif
                        </div>
                        <div class="text-xs text-text-secondary mt-0.5">
                            {{ $ev?->fromLocation?->name ?? 'Origem externa' }} &rarr; {{ $ev?->toLocation?->name ?? 'Destino final' }}
                            @if($ev?->surgery_id) · Cirurgia #{{ $ev->surgery_id }} @endif
                        </div>
                    </div>
                    <div class="text-xs text-text-secondary font-mono">
                        {{ $ev?->occurred_at?->format('d/m/Y H:i:s') }}
                    </div>
                </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
@endsection
