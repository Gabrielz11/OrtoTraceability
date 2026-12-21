@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-text-primary">Centro de Achados de Auditoria</h1>
            <p class="text-sm text-text-secondary mt-1">
                Revisão humana de divergências determinísticas (AUD-001 a AUD-010) com segregação de funções (autor ≠ revisor).
            </p>
        </div>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white border border-border rounded-2xl p-5">
            <p class="text-xs font-semibold uppercase tracking-wider text-text-secondary">Abertos (FAIL)</p>
            <p class="text-2xl font-bold text-danger mt-2">{{ $summary['open_fail'] }}</p>
        </div>
        <div class="bg-white border border-border rounded-2xl p-5">
            <p class="text-xs font-semibold uppercase tracking-wider text-text-secondary">Dados Incompletos (UNKNOWN)</p>
            <p class="text-2xl font-bold text-warning mt-2">{{ $summary['open_unknown'] }}</p>
        </div>
        <div class="bg-white border border-border rounded-2xl p-5">
            <p class="text-xs font-semibold uppercase tracking-wider text-text-secondary">Aguardando Revisão</p>
            <p class="text-2xl font-bold text-primary mt-2">{{ $summary['awaiting_review'] }}</p>
        </div>
        <div class="bg-white border border-border rounded-2xl p-5">
            <p class="text-xs font-semibold uppercase tracking-wider text-text-secondary">Reabertos em Reauditoria</p>
            <p class="text-2xl font-bold text-text-primary mt-2">{{ $summary['reopened_total'] }}</p>
        </div>
    </div>

    <form method="GET" action="{{ route('findings.index') }}" class="bg-surface border border-border rounded-2xl p-4 grid grid-cols-1 sm:grid-cols-5 gap-3">
        <select name="status" class="rounded-xl border border-border px-3 py-2 text-sm bg-white">
            <option value="">Todos os status</option>
            @foreach(['open' => 'Aberto', 'investigating' => 'Em investigação', 'awaiting_review' => 'Aguardando revisão', 'resolved' => 'Resolvido', 'accepted_exception' => 'Exceção aceita', 'dismissed' => 'Descartado'] as $val => $label)
                <option value="{{ $val }}" @selected(request('status') === $val)>{{ $label }}</option>
            @endforeach
        </select>

        <select name="outcome" class="rounded-xl border border-border px-3 py-2 text-sm bg-white">
            <option value="">Todos os outcomes</option>
            @foreach(['FAIL', 'UNKNOWN', 'PASS', 'NOT_APPLICABLE'] as $out)
                <option value="{{ $out }}" @selected(request('outcome') === $out)>{{ $out }}</option>
            @endforeach
        </select>

        <select name="severity" class="rounded-xl border border-border px-3 py-2 text-sm bg-white">
            <option value="">Todas severidades</option>
            @foreach(['critical' => 'Crítica', 'high' => 'Alta', 'warning' => 'Alerta', 'info' => 'Info'] as $val => $label)
                <option value="{{ $val }}" @selected(request('severity') === $val)>{{ $label }}</option>
            @endforeach
        </select>

        <input type="text" name="rule_key" value="{{ request('rule_key') }}" placeholder="Regra (ex: AUD-003)"
               class="rounded-xl border border-border px-3 py-2 text-sm bg-white">

        <div class="flex gap-2">
            <button type="submit" class="flex-1 bg-primary text-white text-sm font-medium rounded-xl px-4 py-2 hover:bg-blue-700 transition">Filtrar</button>
            <a href="{{ route('findings.index') }}" class="px-3 py-2 text-sm text-text-secondary border border-border rounded-xl bg-white hover:bg-surface">Limpar</a>
        </div>
    </form>

    <div class="bg-white border border-border rounded-2xl overflow-hidden">
        <table class="min-w-full divide-y divide-border text-sm">
            <thead class="bg-surface text-xs uppercase tracking-wider text-text-secondary">
                <tr>
                    <th class="px-4 py-3 text-left">Regra / Alvo</th>
                    <th class="px-4 py-3 text-left">Cirurgia</th>
                    <th class="px-4 py-3 text-left">Outcome</th>
                    <th class="px-4 py-3 text-left">Severidade</th>
                    <th class="px-4 py-3 text-left">Status</th>
                    <th class="px-4 py-3 text-left">Reaberturas</th>
                    <th class="px-4 py-3 text-right">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse($findings as $finding)
                <tr class="hover:bg-surface/60">
                    <td class="px-4 py-3">
                        <div class="font-semibold text-text-primary">{{ $finding->rule_key }}</div>
                        <div class="text-xs text-text-secondary font-mono">{{ $finding->subject_key }}</div>
                    </td>
                    <td class="px-4 py-3">
                        <div class="font-medium text-text-primary">#{{ $finding->surgery_id }}</div>
                        <div class="text-xs text-text-secondary">{{ $finding->surgery->procedimento ?? $finding->surgery->hospital ?? '—' }}</div>
                    </td>
                    <td class="px-4 py-3">
                        <span class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold
                            {{ $finding->last_outcome === 'FAIL' ? 'bg-red-100 text-red-700' : ($finding->last_outcome === 'UNKNOWN' ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-700') }}">
                            {{ $finding->last_outcome }}
                        </span>
                    </td>
                    <td class="px-4 py-3 uppercase text-xs font-semibold text-text-secondary">{{ $finding->severity }}</td>
                    <td class="px-4 py-3">
                        <span class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-700">
                            {{ $finding->current_status }}
                        </span>
                    </td>
                    <td class="px-4 py-3 text-xs font-semibold {{ $finding->reopened_count > 0 ? 'text-danger' : 'text-text-secondary' }}">
                        {{ $finding->reopened_count }}
                    </td>
                    <td class="px-4 py-3 text-right">
                        <a href="{{ route('findings.show', $finding) }}" class="text-primary font-medium hover:underline">Abrir revisão</a>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="7" class="px-4 py-8 text-center text-text-secondary">
                        Nenhum achado encontrado para os filtros aplicados.
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $findings->links() }}</div>
</div>
@endsection
