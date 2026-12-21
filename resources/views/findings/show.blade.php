@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <a href="{{ route('findings.index') }}" class="text-xs font-medium text-primary hover:underline">&larr; Voltar ao Centro de Achados</a>
            <h1 class="text-2xl font-bold text-text-primary mt-1">
                Achado #{{ $finding->id }} — {{ $finding->rule_key }}
            </h1>
            <p class="text-sm text-text-secondary font-mono">{{ $finding->subject_key }}</p>
        </div>
        <div class="flex items-center gap-2">
            <span class="px-3 py-1 rounded-full text-xs font-semibold {{ $finding->last_outcome === 'FAIL' ? 'bg-red-100 text-red-700' : ($finding->last_outcome === 'UNKNOWN' ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-700') }}">
                {{ $finding->last_outcome }}
            </span>
            <span class="px-3 py-1 rounded-full text-xs font-semibold bg-slate-100 text-slate-700">
                Status: {{ $finding->current_status }}
            </span>
            @if($finding->reopened_count > 0)
                <span class="px-3 py-1 rounded-full text-xs font-semibold bg-red-50 text-danger">
                    Reaberto {{ $finding->reopened_count }}x
                </span>
            @endif
        </div>
    </div>

    @if(session('success'))
        <div class="p-4 rounded-xl bg-green-50 border border-green-200 text-green-800 text-sm">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="p-4 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm">{{ session('error') }}</div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 space-y-6">
            <div class="bg-white border border-border rounded-2xl p-6">
                <h2 class="text-lg font-semibold text-text-primary mb-4">Histórico de Ocorrências (Reauditorias)</h2>
                <div class="space-y-3">
                    @foreach($finding->occurrences as $occ)
                    <div class="border border-border rounded-xl p-4 bg-surface/40">
                        <div class="flex items-center justify-between text-xs text-text-secondary mb-2">
                            <span>Run #{{ $occ->audit_run_id }} ({{ $occ->rule_version }})</span>
                            <span class="font-semibold">{{ $occ->outcome }} · {{ strtoupper($occ->severity) }}</span>
                        </div>
                        <p class="text-sm text-text-primary">{{ $occ->explanation }}</p>
                        @if($occ->expected_value !== null || $occ->observed_value !== null)
                            <div class="mt-2 text-xs text-text-secondary flex flex-wrap gap-4">
                                <span>Esperado: <strong>{{ $occ->expected_value ?? '—' }}</strong></span>
                                <span>Observado: <strong>{{ $occ->observed_value ?? '—' }}</strong></span>
                                <span>Delta: <strong>{{ $occ->delta_value ?? '—' }}</strong> {{ $occ->unit }}</span>
                                @if($occ->potential_amount !== null)
                                    <span>Impacto potencial: <strong>{{ $occ->currency }} {{ $occ->potential_amount }}</strong></span>
                                @endif
                            </div>
                        @endif
                    </div>
                    @endforeach
                </div>
            </div>

            <div class="bg-white border border-border rounded-2xl p-6">
                <h2 class="text-lg font-semibold text-text-primary mb-4">Trilha de Decisões de Revisão (Append-Only)</h2>
                <div class="space-y-3">
                    @forelse($finding->reviewDecisions as $dec)
                    <div class="border border-border rounded-xl p-4">
                        <div class="flex items-center justify-between text-xs text-text-secondary">
                            <span class="font-semibold uppercase">{{ $dec->decision }}</span>
                            <span>{{ $dec->decided_at?->format('d/m/Y H:i') }}</span>
                        </div>
                        <p class="text-sm text-text-primary mt-1">{{ $dec->notes }}</p>
                        <p class="text-xs text-text-secondary mt-1">
                            Revisor: {{ $dec->reviewer?->name ?? 'Motor de Reauditoria Automática' }}
                        </p>
                    </div>
                    @empty
                    <p class="text-sm text-text-secondary">Nenhuma decisão registrada ainda.</p>
                    @endforelse
                </div>
            </div>
        </div>

        <div class="space-y-6">
            @if($finding->current_status === 'open')
            <div class="bg-white border border-border rounded-2xl p-6">
                <h3 class="text-base font-semibold text-text-primary mb-3">Iniciar Investigação</h3>
                <form method="POST" action="{{ route('findings.investigate', $finding) }}">
                    @csrf
                    <button type="submit" class="w-full bg-slate-800 text-white text-sm font-medium rounded-xl px-4 py-2.5 hover:bg-slate-900 transition">
                        Marcar como Em Investigação
                    </button>
                </form>
            </div>
            @endif

            @php
                $pendingResolution = $finding->resolutions->firstWhere('status', 'pending_review');
            @endphp

            @if($pendingResolution)
            <div class="bg-white border border-amber-300 rounded-2xl p-6 space-y-4">
                <h3 class="text-base font-semibold text-text-primary">Proposta Aguardando Revisão</h3>
                <div class="text-xs text-text-secondary space-y-1">
                    <p>Tipo: <strong class="text-text-primary">{{ $pendingResolution->resolution_type }}</strong></p>
                    <p>Autor: <strong class="text-text-primary">{{ $pendingResolution->proposer?->name ?? '#'.$pendingResolution->proposed_by }}</strong></p>
                    <p>Justificativa: {{ $pendingResolution->justification }}</p>
                    @if($pendingResolution->evidence)
                        <p>Evidência:
                            <a href="{{ route('evidence.download', $pendingResolution->evidence) }}" class="text-primary underline">
                                {{ $pendingResolution->evidence->original_filename }}
                            </a>
                        </p>
                    @endif
                </div>

                @if((int) $pendingResolution->proposed_by === (int) auth()->id())
                    <div class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-900">
                        Segregação de funções (BR-019): você é o autor desta proposta e não pode revisá-la. Outro auditor ou administrador do tenant deve realizar a revisão.
                    </div>
                @else
                    <form method="POST" action="{{ route('findings.resolutions.review', $pendingResolution) }}" class="space-y-3">
                        @csrf
                        <select name="decision" class="w-full rounded-xl border border-border px-3 py-2 text-sm">
                            <option value="approved">Aprovar proposta</option>
                            <option value="rejected">Rejeitar e devolver para investigação</option>
                        </select>
                        <textarea name="notes" rows="3" required minlength="5" placeholder="Notas obrigatórias da revisão independente..."
                                  class="w-full rounded-xl border border-border px-3 py-2 text-sm"></textarea>
                        <button type="submit" class="w-full bg-primary text-white text-sm font-medium rounded-xl px-4 py-2.5 hover:bg-blue-700 transition">
                            Registrar Decisão de Revisão
                        </button>
                    </form>
                @endif
            </div>
            @elseif(in_array($finding->current_status, ['open', 'investigating'], true))
            <div class="bg-white border border-border rounded-2xl p-6 space-y-4">
                <h3 class="text-base font-semibold text-text-primary">Propor Resolução / Exceção</h3>
                <form method="POST" action="{{ route('findings.resolutions.store', $finding) }}" class="space-y-3">
                    @csrf
                    <div>
                        <label class="block text-xs font-medium text-text-secondary mb-1">Tipo de Resolução</label>
                        <select name="resolution_type" class="w-full rounded-xl border border-border px-3 py-2 text-sm">
                            <option value="corrected_fact">Fato corrigido (aguardando confirmação)</option>
                            <option value="accepted_exception">Exceção aceita (exige evidência)</option>
                            <option value="dismissed_false_positive">Falso positivo documentado</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-text-secondary mb-1">Evidência Documental</label>
                        <select name="evidence_object_id" class="w-full rounded-xl border border-border px-3 py-2 text-sm">
                            <option value="">Sem evidência vinculada</option>
                            @foreach($availableEvidence as $ev)
                                <option value="{{ $ev->id }}">#{{ $ev->id }} — {{ $ev->original_filename }} (v{{ $ev->version }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-text-secondary mb-1">Justificativa Técnica (mín. 10 caracteres)</label>
                        <textarea name="justification" rows="4" required minlength="10" placeholder="Explique objetivamente a correção ou o motivo da exceção..."
                                  class="w-full rounded-xl border border-border px-3 py-2 text-sm">{{ old('justification') }}</textarea>
                    </div>
                    <button type="submit" class="w-full bg-primary text-white text-sm font-medium rounded-xl px-4 py-2.5 hover:bg-blue-700 transition">
                        Enviar para Revisão Independente
                    </button>
                </form>
            </div>
            @endif
        </div>
    </div>
</div>
@endsection
