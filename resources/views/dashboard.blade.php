@extends('layouts.app')

@section('content')
<div class="flex flex-col gap-6">
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-3xl font-bold text-text-primary">{{ __('Dashboard') }}</h1>
            <p class="text-text-secondary mt-1">{{ __('Welcome to the OPME traceability system.') }}</p>
        </div>
        <div class="flex gap-3">
            @if(in_array(auth()->user()->role ?? '', ['admin', 'auditor']))
                <a href="{{ route('reports.export.findings') }}" class="px-4 py-2.5 bg-white border border-border text-text-primary rounded-2xl text-xs font-bold shadow-sm hover:border-primary transition">
                    {{ __('Export Findings CSV') }}
                </a>
                <a href="{{ route('reports.export.balances') }}" class="px-4 py-2.5 bg-white border border-border text-text-primary rounded-2xl text-xs font-bold shadow-sm hover:border-primary transition">
                    {{ __('Export Balances CSV') }}
                </a>
            @endif
            @if(in_array(auth()->user()->role ?? '', ['admin', 'instrumentator']))
            <a href="{{ route('materials.create') }}" class="px-5 py-2.5 bg-primary text-white rounded-2xl font-bold shadow-sm hover:shadow-md transition">
                {{ __('New Material') }}
            </a>
            @endif
        </div>
    </div>

    <!-- Deterministic Audit Summary (P0-13 — FAIL vs UNKNOWN + Calculated At) -->
    @if(isset($auditMetrics))
    <div class="bg-white p-6 rounded-2xl border border-border shadow-sm space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h2 class="text-base font-bold text-text-primary">{{ __('Deterministic Audit Summary') }}</h2>
                <p class="text-xs text-text-secondary mt-0.5">
                    {{ __('Calculated at') }}: <span class="font-mono">{{ $auditMetrics['calculated_at'] }}</span>
                </p>
            </div>
            <div class="flex items-center gap-2 text-xs">
                @foreach(['30d' => __('Last 30 days'), '90d' => __('Last 90 days'), 'all' => __('All time')] as $pKey => $pLabel)
                    <a href="{{ route('dashboard', ['period' => $pKey]) }}"
                       class="px-3 py-1.5 rounded-xl border {{ ($auditMetrics['period'] ?? '30d') === $pKey ? 'bg-primary text-white border-primary font-semibold' : 'bg-surface border-border text-text-secondary hover:text-text-primary' }}">
                        {{ $pLabel }}
                    </a>
                @endforeach
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="p-4 rounded-xl bg-surface border border-border border-l-4 border-l-danger">
                <span class="text-[11px] font-bold uppercase text-text-secondary">{{ __('Open Findings (FAIL)') }}</span>
                <div class="text-2xl font-bold text-danger mt-1">{{ $auditMetrics['open_fail'] }}</div>
            </div>
            <div class="p-4 rounded-xl bg-surface border border-border border-l-4 border-l-warning">
                <span class="text-[11px] font-bold uppercase text-text-secondary">{{ __('Incomplete Data (UNKNOWN)') }}</span>
                <div class="text-2xl font-bold text-warning mt-1">{{ $auditMetrics['open_unknown'] }}</div>
            </div>
            <div class="p-4 rounded-xl bg-surface border border-border border-l-4 border-l-primary">
                <span class="text-[11px] font-bold uppercase text-text-secondary">{{ __('Awaiting Human Review') }}</span>
                <div class="text-2xl font-bold text-primary mt-1">{{ $auditMetrics['awaiting_review'] }}</div>
            </div>
            <div class="p-4 rounded-xl bg-surface border border-border">
                <span class="text-[11px] font-bold uppercase text-text-secondary">{{ __('Reopened on Re-audit') }}</span>
                <div class="text-2xl font-bold text-text-primary mt-1">{{ $auditMetrics['reopened_count'] }}</div>
            </div>
        </div>

        @if(!empty($auditMetrics['potential_amount_by_currency']))
        <div class="pt-2 border-t border-border flex flex-wrap items-center gap-3 text-xs">
            <span class="font-semibold text-text-secondary">{{ __('Potential Impact by Currency') }}:</span>
            @foreach($auditMetrics['potential_amount_by_currency'] as $cur => $amount)
                <span class="px-3 py-1 rounded-full bg-red-50 text-danger font-mono font-bold border border-red-200">
                    {{ $cur }} {{ number_format((float) $amount, 2, ',', '.') }}
                </span>
            @endforeach
        </div>
        @endif
    </div>
    @endif

    <!-- KPI Cards -->
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-6 gap-6">
        <div class="bg-white p-6 rounded-2xl border border-border shadow-sm flex flex-col gap-2">
            <span class="text-xs font-bold text-text-secondary uppercase">Em Estoque</span>
            <div class="flex items-baseline gap-2">
                <span class="text-3xl font-bold text-text-primary">{{ $kpis['total_in_stock'] }}</span>
                <span class="text-xs text-text-secondary">itens</span>
            </div>
            <div class="w-full bg-surface-light h-1.5 rounded-full mt-2 overflow-hidden">
                <div class="bg-primary h-full" style="width: 80%"></div>
            </div>
        </div>
        <div class="bg-white p-6 rounded-2xl border border-border shadow-sm flex flex-col gap-2 border-l-4 border-l-blue-400">
            <span class="text-xs font-bold text-text-secondary uppercase">Reservados</span>
            <div class="flex items-baseline gap-2">
                <span class="text-3xl font-bold text-text-primary">{{ $kpis['total_reserved'] }}</span>
                <span class="text-xs text-text-secondary">itens</span>
            </div>
            <p class="text-[10px] text-text-secondary italic">Aguardando procedimento</p>
        </div>
        <div class="bg-white p-6 rounded-2xl border border-border shadow-sm flex flex-col gap-2 border-l-4 border-l-warning">
            <span class="text-xs font-bold text-text-secondary uppercase">Próximos ao Vencimento</span>
            <div class="flex items-baseline gap-2">
                <span class="text-3xl font-bold text-warning">{{ $kpis['near_expiry'] }}</span>
                <span class="text-xs text-text-secondary">itens</span>
            </div>
            <p class="text-[10px] text-warning font-semibold">Alerta de validade (30 dias)</p>
        </div>
        <div class="bg-white p-6 rounded-2xl border border-border shadow-sm flex flex-col gap-2 border-l-4 border-l-danger">
            <span class="text-xs font-bold text-text-secondary uppercase">Vencidos</span>
            <div class="flex items-baseline gap-2">
                <span class="text-3xl font-bold text-danger">{{ $kpis['expired'] }}</span>
                <span class="text-xs text-text-secondary">itens</span>
            </div>
            <p class="text-[10px] text-danger font-semibold">Ação imediata necessária</p>
        </div>
        <div class="bg-white p-6 rounded-2xl border border-border shadow-sm flex flex-col gap-2 border-l-4 border-l-orange-400">
            <span class="text-xs font-bold text-text-secondary uppercase">Divergências Abertas</span>
            <div class="flex items-baseline gap-2">
                <span class="text-3xl font-bold text-orange-600">{{ $kpis['open_divergences'] }}</span>
                <span class="text-xs text-text-secondary">alertas</span>
            </div>
            @if(in_array(auth()->user()->role ?? '', ['admin', 'auditor']))
            <a href="{{ route('divergences.index') }}" class="text-[10px] text-orange-600 font-semibold hover:underline">Ver divergências</a>
            @endif
        </div>
        <div class="bg-white p-6 rounded-2xl border border-border shadow-sm flex flex-col gap-2 border-l-4 border-l-red-600">
            <span class="text-xs font-bold text-text-secondary uppercase">Divergências Críticas</span>
            <div class="flex items-baseline gap-2">
                <span class="text-3xl font-bold text-danger">{{ $kpis['critical_divergences'] }}</span>
                <span class="text-xs text-text-secondary">críticas</span>
            </div>
            <p class="text-[10px] text-danger font-semibold">Requerem ação imediata</p>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Near Expiry Items Table (scroll interno) -->
        <div class="lg:col-span-2 bg-white rounded-2xl border border-border shadow-sm overflow-hidden flex flex-col max-h-[380px]">
            <div class="px-6 py-4 border-b border-border flex items-center justify-between bg-surface shrink-0">
                <h3 class="font-bold text-text-primary">{{ __('Materials at Risk') }}</h3>
                @if(in_array(auth()->user()->role ?? '', ['admin', 'instrumentator']))
                <a href="{{ route('materials.index') }}" class="text-xs text-primary font-bold hover:underline underline-offset-4">{{ __('View all') }}</a>
                @endif
            </div>
            <div class="overflow-y-auto flex-1">
            <table class="w-full text-left text-sm">
                <thead class="bg-surface-light border-b border-border text-text-secondary sticky top-0 z-10">
                    <tr>
                        <th class="px-6 py-3 font-semibold text-[10px] uppercase">Material</th>
                        <th class="px-6 py-3 font-semibold text-[10px] uppercase">Lote</th>
                        <th class="px-6 py-3 font-semibold text-[10px] uppercase">Validade</th>
                        <th class="px-6 py-3 font-semibold text-[10px] uppercase">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse($near_expiry_items as $item)
                    <tr class="hover:bg-surface-light transition">
                        <td class="px-6 py-4 font-bold text-text-primary">
                            @if(in_array(auth()->user()->role ?? '', ['admin', 'instrumentator']))
                                <a href="{{ route('materials.show', $item) }}" class="hover:underline">{{ $item->nome ?? 'Sem nome' }}</a>
                            @else
                                {{ $item->nome ?? 'Sem nome' }}
                            @endif
                        </td>
                        <td class="px-6 py-4 text-text-secondary">{{ $item->lote ?? 'Sem lote informado' }}</td>
                        <td class="px-6 py-4 {{ $item->isExpired() ? 'text-danger font-bold' : 'text-text-secondary' }}">
                            {{ $item->validade?->format('d/m/Y') ?? 'Sem validade informada' }}
                        </td>
                        <td class="px-6 py-4 text-center">
                            @if($item->isExpired())
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-red-100 text-danger border border-red-200 uppercase">Vencido</span>
                            @else
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-warning border border-amber-200 uppercase">Alerta</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="4" class="px-6 py-8 text-center text-text-secondary italic">Nenhum item em risco crítico no momento.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        </div>

        <!-- Recent Activity Feed (scroll interno) -->
        <div class="bg-white rounded-2xl border border-border shadow-sm flex flex-col max-h-[380px]">
            <div class="px-6 py-4 border-b border-border bg-surface shrink-0">
                <h3 class="font-bold text-text-primary">{{ __('Recent Activity') }}</h3>
            </div>
            <div class="p-6 flex flex-col gap-5 overflow-y-auto flex-1">
                @forelse($recent_audits as $audit)
                <div class="flex gap-4 relative">
                    @if(!$loop->last)
                    <div class="absolute left-3 top-6 bottom-0 w-px bg-border"></div>
                    @endif
                    <div class="w-6 h-6 rounded-full {{ $audit->action == 'create' ? 'bg-green-100 text-success' : ($audit->action == 'delete' ? 'bg-red-100 text-danger' : 'bg-blue-100 text-primary') }} flex items-center justify-center shrink-0 z-10 border border-white">
                        <span class="text-[10px] font-bold">{{ strtoupper(substr($audit->action, 0, 1)) }}</span>
                    </div>
                    <div class="flex flex-col gap-0.5">
                        <p class="text-xs font-bold text-text-primary">
                            {{ ucfirst(str_replace('.', ' ', $audit->action)) }} 
                            @if($audit->entity_type === 'material')
                                {{ $audit->entity?->nome ?? 'Material' }}
                            @elseif($audit->entity_type === 'surgery')
                                {{ $audit->entity?->paciente ?? 'Cirurgia' }}
                            @else
                                {{ class_basename($audit->entity_type) }}
                            @endif
                        </p>
                        <p class="text-[10px] text-text-secondary">{{ $audit->created_at->diffForHumans() }} • {{ $audit->user->name ?? 'Sistema' }}</p>
                    </div>
                </div>
                @empty
                <p class="text-center text-text-secondary italic text-xs py-4">Nenhuma atividade recente.</p>
                @endforelse
            </div>
            @if(in_array(auth()->user()->role ?? '', ['admin', 'auditor']))
            <a href="{{ route('audit.index') }}" class="mt-auto p-4 text-center text-xs font-bold text-primary hover:bg-surface-light border-t border-border transition">
                Ver auditoria completa
            </a>
            @endif
        </div>
    </div>

    {{-- Live divergence feed (Reverb) --}}
    @if(in_array(auth()->user()->role ?? '', ['admin', 'auditor', 'instrumentator']))
    <div
        id="divergence-feed"
        x-data="{
            alerts: [],
            init() {
                if (typeof Echo === 'undefined') return;
                Echo.private('tenant.{{ auth()->user()->tenant_id }}.{{ auth()->user()->role === 'instrumentator' ? 'operations' : 'audit' }}')
                    .listen('.divergence.detected', (e) => {
                        this.alerts.unshift(e);
                        if (this.alerts.length > 20) this.alerts.pop();
                    });
            }
        }"
        class="bg-white rounded-2xl border border-border shadow-sm p-6 max-h-[240px] overflow-y-auto"
    >
        <h3 class="font-bold text-text-primary mb-4">{{ __('Real-Time Alerts') }}</h3>

        <div x-show="alerts.length === 0" class="text-sm text-text-secondary italic">
            Nenhuma divergência detectada no momento.
        </div>

        <template x-for="alert in alerts" :key="alert.occurred_at">
            <div
                class="flex items-center gap-3 p-3 rounded-xl mb-2 border text-sm"
                :class="alert.has_critical
                    ? 'bg-red-50 border-red-200 text-danger'
                    : 'bg-amber-50 border-amber-200 text-warning'"
            >
                <span x-text="alert.has_critical ? '🔴' : '⚠️'"></span>
                <span>
                    <strong x-text="alert.divergence_count + ' divergência(s)'"></strong>
                    detectada(s)
                    <span x-show="alert.surgery_id">
                        — cirurgia <span x-text="'#' + alert.surgery_id"></span>
                    </span>
                </span>
                <span class="ml-auto text-xs opacity-60" x-text="alert.occurred_at"></span>
            </div>
        </template>
    </div>
    @endif
</div>
@endsection
