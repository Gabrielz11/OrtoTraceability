@extends('layouts.app')

@section('content')
@php
    $stockPayload = $available_stock->map(fn ($s) => [
        'id'         => $s->id,
        'codigo'     => $s->productTemplate?->codigo ?? '',
        'nome'       => $s->productTemplate?->nome ?? ('Item #' . $s->id),
        'fabricante' => $s->productTemplate?->fabricante ?? '',
        'categoria'  => $s->productTemplate?->categoriaLabel() ?? '',
        'lote'       => $s->lote ?? 'S/L',
        'tamanho'    => $s->tamanho ?? '',
        'quantidade' => $s->quantidade,
        'validade'   => $s->validade ? $s->validade->format('d/m/Y') : 'S/Val',
        'nearExpiry' => $s->isNearExpiry(),
    ])->values();

    $procNorm   = mb_strtolower($surgery->procedimento ?? '');
    $canOperate = in_array(auth()->user()->role ?? '', ['admin', 'instrumentator'], true);
    $canAudit   = in_array(auth()->user()->role ?? '', ['admin', 'auditor'], true);
@endphp

<div class="flex flex-col gap-8" x-data="{
    tab: @js(in_array(request('tab'), ['materials', 'kits', 'authorization', 'evidence', 'audit_engine', 'history'], true) ? request('tab') : 'materials'),
    disclaimerModal: false,
    disclaimerAction: '',
    disclaimerMaterialName: '',
    disclaimerRequired: false,
    disclaimerText: '',
    openUseModal(actionUrl, name, required) {
        this.disclaimerAction = actionUrl;
        this.disclaimerMaterialName = name;
        this.disclaimerRequired = required;
        this.disclaimerText = '';
        this.disclaimerModal = true;
    }
}">
    <!-- Header -->
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            @if($surgery->procedimento)
                <span class="inline-block px-3 py-1 rounded-full text-xs font-bold bg-primary-light text-primary mb-2">
                    {{ $surgery->procedimento }}
                </span>
            @endif
            <div class="flex flex-wrap items-baseline gap-4">
                <h1 class="text-3xl font-bold text-text-primary">Cirurgia de {{ $surgery->paciente }}</h1>
                <span class="text-xl font-semibold text-text-secondary">{{ $surgery->data_hora->format('d/m/Y H:i') }}</span>
            </div>
        </div>
        @if($canOperate)
        <div class="flex flex-wrap gap-3">
            <button onclick="generateTvUrl({{ $surgery->id }})" class="px-5 py-2.5 bg-slate-900 text-white rounded-2xl font-bold shadow-sm hover:bg-slate-800 transition flex items-center gap-2">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>
                Monitorar na TV
            </button>
            <a href="{{ route('surgeries.edit', $surgery) }}" class="px-5 py-2.5 bg-white border border-border text-text-primary rounded-2xl font-semibold shadow-sm hover:bg-surface transition">
                Editar Procedimento
            </a>
            <form action="{{ route('surgeries.destroy', $surgery) }}" method="POST" onsubmit="return confirm('Tem certeza? Isso marcará a cirurgia como deletada (soft delete).')">
                @csrf @method('DELETE')
                <button type="submit" class="px-5 py-2.5 bg-red-50 text-danger border border-red-100 rounded-2xl font-semibold shadow-sm hover:bg-red-100 transition">
                    Remover
                </button>
            </form>
        </div>

        <script>
            function generateTvUrl(id) {
                fetch(`/surgeries/${id}/display-url`)
                    .then(r => r.json())
                    .then(data => {
                        window.open(data.url, '_blank');
                    })
                    .catch(e => alert('Erro ao gerar link da TV. Verifique os logs.'));
            }
        </script>
        @endif
    </div>

    <!-- Status Banner -->
    <div class="p-6 rounded-2xl flex flex-wrap items-center justify-between gap-4 border-2 {{ $surgery->status == 'realizada' ? 'bg-green-50 border-green-200 text-success' : ($surgery->status == 'cancelada' ? 'bg-red-50 border-red-200 text-danger' : 'bg-blue-50 border-blue-200 text-primary') }}">
        <div class="flex items-center gap-4">
            <div class="w-12 h-12 rounded-full flex items-center justify-center font-bold text-lg bg-white shadow-sm">
                {{ strtoupper(substr($surgery->status, 0, 1)) }}
            </div>
            <div>
                <h4 class="font-bold text-lg">Procedimento {{ ucfirst($surgery->status) }}</h4>
                <p class="text-sm opacity-90">
                    {{ $surgery->hospital }} • Dr(a). {{ $surgery->medico }}
                    @if($surgery->plano_saude || $surgery->authorization?->plano_saude)
                        • <span class="font-bold">Convênio: {{ $surgery->plano_saude ?? $surgery->authorization?->plano_saude }}</span>
                    @endif
                </p>
            </div>
        </div>
        <div class="flex gap-2">
            @if($canOperate && $surgery->status === 'agendada')
                <form action="{{ route('surgeries.change_status', $surgery) }}" method="POST">
                    @csrf
                    <input type="hidden" name="status" value="realizada">
                    <button type="submit" onclick="return confirm('Marcar esta cirurgia como realizada?')"
                        class="px-4 py-2 bg-success text-white rounded-xl text-sm font-bold shadow-sm hover:bg-green-700 transition">
                        Marcar como Realizada
                    </button>
                </form>
                <form action="{{ route('surgeries.change_status', $surgery) }}" method="POST">
                    @csrf
                    <input type="hidden" name="status" value="cancelada">
                    <button type="submit" onclick="return confirm('Cancelar esta cirurgia?')"
                        class="px-4 py-2 bg-white border border-danger text-danger rounded-xl text-sm font-bold shadow-sm hover:bg-red-50 transition">
                        Cancelar Cirurgia
                    </button>
                </form>
            @endif
        </div>
    </div>

    <!-- Tab Bar -->
    <div class="flex flex-wrap border-b border-border gap-2">
        <button @click="tab = 'materials'" :class="tab === 'materials' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary'" class="px-5 py-3 font-semibold border-b-2 transition flex items-center gap-2">
            Materiais da Cirurgia
            <span class="px-2 py-0.5 rounded-full text-xs bg-surface border border-border">{{ $surgery->materials->count() }}</span>
        </button>
        <button @click="tab = 'kits'" :class="tab === 'kits' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary'" class="px-5 py-3 font-semibold border-b-2 transition flex items-center gap-2">
            Kits Cirúrgicos
            <span class="px-2 py-0.5 rounded-full text-xs bg-surface border border-border">{{ $surgery->kits->count() }}</span>
        </button>
        <button @click="tab = 'authorization'" :class="tab === 'authorization' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary'" class="px-5 py-3 font-semibold border-b-2 transition flex items-center gap-2">
            Autorização / Convênio
            @if($surgery->authorization)
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-green-100 text-success">{{ strtoupper($surgery->authorization->status) }}</span>
            @else
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-700">PENDENTE</span>
            @endif
        </button>
        <button @click="tab = 'evidence'" :class="tab === 'evidence' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary'" class="px-5 py-3 font-semibold border-b-2 transition flex items-center gap-2">
            Evidências & Cobrança
            <span class="px-2 py-0.5 rounded-full text-xs bg-surface border border-border">{{ $evidences->count() }} / {{ $billingObservations->count() }}</span>
        </button>
        <button @click="tab = 'audit_engine'" :class="tab === 'audit_engine' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary'" class="px-5 py-3 font-semibold border-b-2 transition flex items-center gap-2">
            Auditoria Determinística
            @php $lastRun = $auditRuns->first(); @endphp
            @if($lastRun)
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold {{ $lastRun->overall_outcome === 'PASS' ? 'bg-green-100 text-success' : ($lastRun->overall_outcome === 'FAIL' ? 'bg-red-100 text-danger' : 'bg-amber-100 text-amber-800') }}">
                    {{ $lastRun->overall_outcome }}
                </span>
            @else
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-surface border border-border text-text-secondary">N/A</span>
            @endif
        </button>
        <button @click="tab = 'history'" :class="tab === 'history' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary'" class="px-5 py-3 font-semibold border-b-2 transition">
            Histórico Procedimento
        </button>
    </div>

    <!-- TAB 1: Materials Tab (Linked to Real Stock + Disclaimer) -->
    <div x-show="tab === 'materials'" class="grid grid-cols-1 lg:grid-cols-12 gap-8">
        <!-- Linked Materials List -->
        <div class="{{ $canOperate ? 'lg:col-span-7' : 'lg:col-span-12' }} bg-white rounded-2xl border border-border overflow-hidden shadow-sm self-start">
            <div class="px-6 py-4 border-b border-border bg-surface flex items-center justify-between">
                <h3 class="font-bold text-text-primary">Materiais Separados / Utilizados</h3>
                <span class="text-xs text-text-secondary">{{ $surgery->materials->count() }} {{ $surgery->materials->count() === 1 ? 'item' : 'itens' }}</span>
            </div>
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="text-text-secondary bg-surface/50 border-b border-border text-xs">
                        <th class="px-6 py-3 font-semibold">Material</th>
                        <th class="px-4 py-3 font-semibold text-center">Convênio / Status</th>
                        <th class="px-6 py-3 font-semibold text-right">Gerenciar</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse($surgery->materials as $material)
                    @php
                        $foraDaGuia = $material->pivot->dentro_autorizacao !== null && !(bool) $material->pivot->dentro_autorizacao;
                        $autorizado = $material->pivot->dentro_autorizacao !== null && (bool) $material->pivot->dentro_autorizacao;
                    @endphp
                    <tr class="hover:bg-surface/40 transition">
                        <td class="px-6 py-4">
                            <p class="font-bold text-text-primary">{{ $material->nome ?? 'Sem nome' }}</p>
                            <p class="text-[11px] text-text-secondary">
                                @if($canOperate)
                                    <a href="{{ route('materials.show', $material) }}" class="hover:underline text-primary">{{ $material->lote ? 'Lote: '.$material->lote : 'Sem lote informado' }}</a>
                                @else
                                    {{ $material->lote ? 'Lote: '.$material->lote : 'Sem lote informado' }}
                                @endif
                                • Fab: {{ $material->fabricante }}
                                @if($material->numero_serie) • SN: {{ $material->numero_serie }} @endif
                            </p>
                            @if($material->pivot->justificativa_uso)
                                <div class="mt-2 p-2.5 bg-amber-50 border border-amber-200 rounded-lg text-[11px] text-amber-900">
                                    <span class="font-bold">Disclaimer Médico:</span> {{ $material->pivot->justificativa_uso }}
                                </div>
                            @endif
                        </td>
                        <td class="px-4 py-4 text-center">
                            <div class="flex flex-col items-center gap-1.5">
                                <span class="inline-block px-3 py-1 rounded-full text-[10px] font-bold border {{ $material->pivot->acao == 'usado' ? 'bg-green-100 text-success border-success/20' : 'bg-blue-100 text-primary border-primary/20' }}">
                                    {{ $material->pivot->acao == 'usado' ? 'IMPLANTADO/USADO' : 'RESERVADO' }}
                                </span>
                                @if($autorizado)
                                    <span class="inline-block px-2 py-0.5 rounded-full text-[9px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                        AUTORIZADO NA GUIA
                                    </span>
                                @elseif($foraDaGuia)
                                    <span class="inline-block px-2 py-0.5 rounded-full text-[9px] font-bold bg-amber-50 text-amber-700 border border-amber-200">
                                        FORA DA GUIA (REQUER DISCLAIMER)
                                    </span>
                                @endif
                            </div>
                        </td>
                        <td class="px-6 py-4 text-right">
                            <div class="flex gap-2 justify-end">
                                @if($canOperate && $material->pivot->acao == 'reservado' && $surgery->status != 'cancelada')
                                    @if($foraDaGuia)
                                        <button type="button"
                                            @click="openUseModal('{{ route('surgeries.use', [$surgery, $material]) }}', @js($material->nome), true)"
                                            class="px-3 py-1.5 bg-amber-600 text-white rounded-lg text-[11px] font-bold hover:bg-amber-700 transition">
                                            Usar c/ Disclaimer
                                        </button>
                                    @else
                                        <form action="{{ route('surgeries.use', [$surgery, $material]) }}" method="POST">
                                            @csrf
                                            <button class="px-3 py-1.5 bg-success text-white rounded-lg text-[11px] font-bold hover:bg-green-700 transition">Confirmar Uso</button>
                                        </form>
                                    @endif
                                    <form action="{{ route('surgeries.unlink', [$surgery, $material]) }}" method="POST">
                                        @csrf @method('DELETE')
                                        <button class="px-3 py-1.5 bg-white border border-border text-text-secondary rounded-lg text-[11px] font-bold hover:bg-red-50 hover:text-danger hover:border-danger transition">Remover</button>
                                    </form>
                                @elseif($material->pivot->acao == 'usado')
                                    <span class="text-[11px] text-text-secondary italic">Imutável após uso</span>
                                @elseif(!$canOperate)
                                    <span class="text-[11px] text-text-secondary italic">Somente leitura</span>
                                @endif
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="3" class="px-6 py-12 text-center text-text-secondary italic font-medium">
                            Nenhum material vinculado a este procedimento.<br>
                            <span class="text-xs not-italic">Selecione itens do Estoque ao lado ou inicie um Kit Cirúrgico.</span>
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Add Material from Real Stock (with Live Search) -->
        @if($canOperate)
        <div class="lg:col-span-5 bg-surface rounded-2xl border border-border p-6 shadow-sm flex flex-col gap-4 self-start"
            x-data="{
                search: '',
                selectedId: '',
                items: @js($stockPayload),
                get filtered() {
                    const q = this.search.trim().toLowerCase();
                    if (!q) return this.items.slice(0, 30);
                    return this.items.filter(i =>
                        i.nome.toLowerCase().includes(q) ||
                        i.codigo.toLowerCase().includes(q) ||
                        i.fabricante.toLowerCase().includes(q) ||
                        i.lote.toLowerCase().includes(q) ||
                        i.categoria.toLowerCase().includes(q)
                    ).slice(0, 40);
                },
                get selectedItem() {
                    return this.items.find(i => String(i.id) === String(this.selectedId));
                }
            }">
            <div>
                <h3 class="font-bold text-text-primary text-base">Adicionar Material do Estoque</h3>
                <p class="text-xs text-text-secondary mt-1">
                    Pesquise entre os <strong>{{ $available_stock->count() }} lotes disponíveis</strong> no estoque para separar para esta cirurgia.
                </p>
            </div>

            @if($surgery->status === 'agendada')
                <div class="relative">
                    <input type="text" x-model="search" placeholder="Buscar por nome, código, fabricante ou lote..."
                        class="w-full bg-white border border-border rounded-xl pl-10 pr-4 py-2.5 text-sm focus:ring-2 focus:ring-primary outline-none">
                    <svg class="w-4 h-4 text-text-secondary absolute left-3.5 top-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                </div>

                <div class="max-h-72 overflow-y-auto bg-white rounded-xl border border-border divide-y divide-border">
                    <template x-for="item in filtered" :key="item.id">
                        <button type="button" @click="selectedId = item.id"
                            :class="String(selectedId) === String(item.id) ? 'bg-primary-light/60 border-l-4 border-l-primary' : 'hover:bg-surface'"
                            class="w-full text-left px-4 py-3 transition flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-xs font-bold text-text-primary truncate" x-text="item.nome"></p>
                                <p class="text-[11px] text-text-secondary truncate">
                                    <span x-text="item.codigo"></span> • <span x-text="item.fabricante"></span> • Lote: <span x-text="item.lote"></span>
                                </p>
                            </div>
                            <div class="text-right shrink-0">
                                <span class="inline-block px-2 py-0.5 rounded-full text-[10px] font-bold bg-green-50 text-success border border-green-200" x-text="'Qtd: ' + item.quantidade"></span>
                                <p class="text-[10px] mt-0.5" :class="item.nearExpiry ? 'text-amber-600 font-bold' : 'text-text-secondary'" x-text="'Val: ' + item.validade"></p>
                            </div>
                        </button>
                    </template>
                    <div x-show="filtered.length === 0" class="p-6 text-center text-xs text-text-secondary italic">
                        Nenhum item encontrado no estoque para "<span x-text="search"></span>".
                    </div>
                </div>

                <form action="{{ route('surgeries.link_stock', $surgery) }}" method="POST" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="stock_item_id" :value="selectedId">

                    <div x-show="selectedItem" class="p-3 bg-white rounded-xl border border-primary/30 text-xs">
                        <p class="text-[10px] font-bold uppercase text-primary">Selecionado para reserva (1 unidade)</p>
                        <p class="font-bold text-text-primary mt-0.5" x-text="selectedItem?.nome"></p>
                        <p class="text-text-secondary" x-text="selectedItem ? (selectedItem.fabricante + ' • Lote ' + selectedItem.lote) : ''"></p>
                    </div>

                    <button type="submit" :disabled="!selectedId"
                        :class="!selectedId ? 'opacity-50 cursor-not-allowed' : 'hover:shadow-md'"
                        class="w-full py-3 bg-primary text-white rounded-xl text-sm font-bold shadow-sm transition">
                        Separar do Estoque e Vincular
                    </button>
                </form>
            @else
                <div class="p-4 bg-white rounded-xl border border-border text-xs text-text-secondary text-center">
                    Cirurgia com status <strong>{{ ucfirst($surgery->status) }}</strong>. Não é possível vincular novos materiais.
                </div>
            @endif
        </div>
        @endif
    </div>

    <!-- TAB 2: Surgical Kits Tab -->
    <div x-show="tab === 'kits'" class="flex flex-col gap-6">
        @if($surgery->kits && $surgery->kits->count() > 0)
        <div class="bg-white rounded-2xl border border-border p-6 shadow-sm">
            <div class="flex items-center justify-between mb-4">
                <h3 class="font-bold text-text-primary">Kits Iniciados para esta Cirurgia</h3>
                @if($canOperate && $surgery->status === 'agendada')
                    <a href="{{ route('surgery-kits.create', $surgery) }}" class="px-4 py-2 bg-primary text-white rounded-xl text-xs font-bold hover:bg-primary/90 transition">
                        + Adicionar Outro Kit
                    </a>
                @endif
            </div>
            <div class="flex flex-col gap-3">
                @foreach($surgery->kits as $kit)
                <div class="flex items-center justify-between p-4 bg-surface rounded-xl border border-border">
                    <div>
                        <p class="font-bold text-text-primary text-sm">{{ $kit->kitTemplate->nome }}</p>
                        <p class="text-xs text-text-secondary">{{ $kit->kitTemplate->fabricante }} • {{ $kit->kitTemplate->procedimento }}</p>
                        @if($canOperate)
                            <a href="{{ route('surgery-kits.show', $kit) }}" class="inline-block mt-1 text-xs font-bold text-primary hover:underline">Abrir montagem / conferência →</a>
                        @endif
                    </div>
                    <span
                        x-data="{ status: '{{ $kit->status }}' }"
                        x-init="
                            if (typeof Echo !== 'undefined') {
                                Echo.private('tenant.{{ $surgery->tenant_id }}.operations')
                                    .listen('.kit.despachado', (e) => {
                                        if (e.surgery_kit_id === {{ $kit->id }}) {
                                            status = 'despachado';
                                        }
                                    })
                            }
                        "
                        :class="{
                            'bg-yellow-100 text-warning':  status === 'em_separacao',
                            'bg-orange-100 text-orange-700': status === 'aguardando_conferencia',
                            'bg-blue-100 text-primary':    status === 'conferido',
                            'bg-purple-100 text-purple-700': status === 'despachado',
                            'bg-green-100 text-success':   status === 'recebido_hospital' || status === 'pronto',
                            'bg-gray-100 text-gray-600':   status === 'utilizado' || status === 'devolvido',
                        }"
                        class="px-3 py-1 rounded-full text-xs font-bold"
                        x-text="status.replace(/_/g, ' ')"
                    >
                        {{ $kit->statusLabel() }}
                    </span>
                </div>
                @endforeach
            </div>
        </div>
        @endif

        @if($canOperate && $surgery->status === 'agendada')
        <div class="bg-white rounded-2xl border border-border p-6 shadow-sm">
            <h3 class="font-bold text-text-primary">Iniciar Montagem de Kit Completo (Caixa Cirúrgica)</h3>
            <p class="text-xs text-text-secondary mt-1 mb-5">
                Selecione o kit completo para enviar ao hospital com todos os tamanhos e sobressalentes do procedimento.
            </p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach($kit_templates as $tpl)
                @php
                    $isRecommended = $procNorm !== '' && (
                        str_contains(mb_strtolower($tpl->procedimento), $procNorm) ||
                        str_contains(mb_strtolower($tpl->nome), $procNorm) ||
                        (str_contains($procNorm, 'quadril') && str_contains(mb_strtolower($tpl->nome . ' ' . $tpl->procedimento), 'quadril')) ||
                        (str_contains($procNorm, 'joelho') && str_contains(mb_strtolower($tpl->nome . ' ' . $tpl->procedimento), 'joelho')) ||
                        (str_contains($procNorm, 'tíbia') && str_contains(mb_strtolower($tpl->nome . ' ' . $tpl->procedimento), 'trauma')) ||
                        (str_contains($procNorm, 'tibia') && str_contains(mb_strtolower($tpl->nome . ' ' . $tpl->procedimento), 'trauma'))
                    );
                @endphp
                <div class="p-4 rounded-xl border {{ $isRecommended ? 'border-primary bg-blue-50/40' : 'border-border bg-surface' }} flex items-center justify-between gap-4">
                    <div>
                        @if($isRecommended)
                            <span class="inline-block px-2 py-0.5 rounded-full text-[9px] font-bold bg-primary text-white mb-1">RECOMENDADO PARA ESTE PROCEDIMENTO</span>
                        @endif
                        <p class="font-bold text-sm text-text-primary">{{ $tpl->nome }}</p>
                        <p class="text-xs text-text-secondary">{{ $tpl->fabricante }} • {{ $tpl->items_count }} itens no kit</p>
                    </div>
                    <form action="{{ route('surgery-kits.store', $surgery) }}" method="POST">
                        @csrf
                        <input type="hidden" name="kit_template_id" value="{{ $tpl->id }}">
                        <button type="submit" class="px-4 py-2 bg-primary text-white rounded-xl text-xs font-bold hover:bg-primary/90 transition shrink-0">
                            Iniciar Kit
                        </button>
                    </form>
                </div>
                @endforeach
            </div>
        </div>
        @elseif(!$canOperate && (!$surgery->kits || $surgery->kits->count() === 0))
        <div class="bg-white rounded-2xl border border-border p-8 text-center text-xs text-text-secondary italic shadow-sm">
            Nenhum kit cirúrgico iniciado para este procedimento.
        </div>
        @endif
    </div>

    <!-- TAB 3: Insurance Authorization Tab -->
    <div x-show="tab === 'authorization'" class="flex flex-col gap-6">
        @if($surgery->authorization)
            @php $auth = $surgery->authorization; @endphp
            <div class="bg-white rounded-2xl border border-border p-6 shadow-sm flex flex-col gap-6">
                <div class="flex flex-wrap items-center justify-between gap-4 border-b border-border pb-4">
                    <div>
                        <p class="text-xs font-bold uppercase text-text-secondary">Guia de Autorização OPME</p>
                        <h3 class="text-xl font-bold text-text-primary">{{ $auth->plano_saude }}</h3>
                        <p class="text-xs text-text-secondary mt-1">
                            Código/Guia: <span class="font-bold text-text-primary">{{ $auth->codigo_autorizacao ?? 'Não informado' }}</span>
                            @if($auth->validade_autorizacao)
                                • Validade: {{ $auth->validade_autorizacao->format('d/m/Y') }}
                            @endif
                        </p>
                    </div>
                    <span class="px-3 py-1 rounded-full text-xs font-bold {{ $auth->status === 'recebida' ? 'bg-green-100 text-success' : ($auth->status === 'vencida' ? 'bg-red-100 text-danger' : 'bg-amber-100 text-amber-700') }}">
                        {{ strtoupper($auth->status) }}
                    </span>
                </div>

                <!-- Authorized Items Table -->
                <div>
                    <h4 class="font-bold text-sm text-text-primary mb-3">Materiais Autorizados pelo Convênio</h4>
                    <table class="w-full text-left text-sm border border-border rounded-xl overflow-hidden">
                        <thead class="bg-surface text-xs text-text-secondary border-b border-border">
                            <tr>
                                <th class="px-4 py-2.5">Código</th>
                                <th class="px-4 py-2.5">Descrição do Material</th>
                                <th class="px-4 py-2.5 text-center">Qtd. Autorizada</th>
                                <th class="px-4 py-2.5 text-center">Cobertura</th>
                                <th class="px-4 py-2.5 text-right">Ação</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @forelse($auth->items as $authItem)
                            <tr>
                                <td class="px-4 py-3 font-mono text-xs">{{ $authItem->codigo_produto ?? '—' }}</td>
                                <td class="px-4 py-3 font-semibold">{{ $authItem->descricao_produto }}</td>
                                <td class="px-4 py-3 text-center font-bold">{{ $authItem->quantidade_autorizada }}</td>
                                <td class="px-4 py-3 text-center">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold {{ $authItem->coberto ? 'bg-green-100 text-success' : 'bg-red-100 text-danger' }}">
                                        {{ $authItem->coberto ? 'COBERTO' : 'NÃO COBERTO' }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-right">
                                    @if($canOperate)
                                        <form action="{{ route('authorizations.remove-item', [$auth, $authItem]) }}" method="POST">
                                            @csrf @method('DELETE')
                                            <button class="text-xs font-bold text-danger hover:underline">Remover</button>
                                        </form>
                                    @else
                                        <span class="text-[11px] text-text-secondary italic">Somente leitura</span>
                                    @endif
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="5" class="px-4 py-6 text-center text-xs text-text-secondary italic">
                                    Nenhum item listado na guia ainda. Adicione abaixo os materiais autorizados no papel do convênio.
                                </td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <!-- Add Item to Authorization -->
                @if($canOperate)
                <form action="{{ route('authorizations.add-item', $auth) }}" method="POST" class="p-4 bg-surface rounded-xl border border-border grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                    @csrf
                    <div class="md:col-span-3 flex flex-col gap-1">
                        <label class="text-[10px] font-bold uppercase text-text-secondary">Código Produto (Opcional)</label>
                        <input type="text" name="codigo_produto" list="catalog-codes" placeholder="Ex: DEMO-CUP-54" class="bg-white border border-border rounded-lg px-3 py-2 text-xs outline-none focus:ring-2 focus:ring-primary">
                        <datalist id="catalog-codes">
                            @foreach($catalog_products as $cp)
                                <option value="{{ $cp->codigo }}">{{ $cp->nome }}</option>
                            @endforeach
                        </datalist>
                    </div>
                    <div class="md:col-span-5 flex flex-col gap-1">
                        <label class="text-[10px] font-bold uppercase text-text-secondary">Descrição do Material Autorizado</label>
                        <input type="text" name="descricao_produto" required placeholder="Ex: Componente Acetabular 54mm OrtoFicta" class="bg-white border border-border rounded-lg px-3 py-2 text-xs outline-none focus:ring-2 focus:ring-primary">
                    </div>
                    <div class="md:col-span-2 flex flex-col gap-1">
                        <label class="text-[10px] font-bold uppercase text-text-secondary">Qtd. Autorizada</label>
                        <input type="number" name="quantidade_autorizada" value="1" min="1" required class="bg-white border border-border rounded-lg px-3 py-2 text-xs outline-none focus:ring-2 focus:ring-primary">
                    </div>
                    <input type="hidden" name="coberto" value="1">
                    <div class="md:col-span-2">
                        <button type="submit" class="w-full py-2 bg-primary text-white rounded-lg text-xs font-bold hover:bg-primary/90 transition">
                            + Autorizar Item
                        </button>
                    </div>
                </form>
                @endif
            </div>
        @else
            <div class="bg-surface rounded-2xl border border-border p-8 text-center flex flex-col items-center gap-4">
                <div class="w-12 h-12 rounded-full bg-amber-100 text-amber-700 flex items-center justify-center font-bold text-xl">!</div>
                <div>
                    <h3 class="font-bold text-text-primary text-lg">Nenhuma autorização do convênio registrada</h3>
                    <p class="text-sm text-text-secondary mt-1 max-w-lg">
                        Cadastre a guia de autorização do plano de saúde ({{ $surgery->plano_saude ?? 'não informado' }}) para que o sistema valide automaticamente quais materiais do kit/estoque estão cobertos e exija disclaimer médico para itens extras.
                    </p>
                </div>
                @if($canOperate)
                    <a href="{{ route('authorizations.create', $surgery) }}" class="px-6 py-3 bg-primary text-white rounded-xl text-sm font-bold shadow-sm hover:shadow-md transition">
                        Registrar Autorização do Convênio
                    </a>
                @endif
            </div>
        @endif
    </div>

    <!-- TAB 4: History Tab -->
    <div x-show="tab === 'history'" class="bg-white rounded-2xl border border-border p-8 shadow-sm">
        <h3 class="text-lg font-bold text-text-primary mb-6">Auditoria do Procedimento</h3>
        <div class="divide-y divide-border">
            @forelse($audits as $audit)
            <div class="py-4 flex flex-col gap-1">
                <div class="flex items-center justify-between">
                    <span class="font-bold text-sm bg-primary-light text-primary px-2 py-0.5 rounded uppercase tracking-wider">{{ $audit->action }}</span>
                    <span class="text-xs text-text-secondary">{{ $audit->created_at->format('d/m/Y H:i') }}</span>
                </div>
                <p class="text-xs text-text-secondary">Executor: <span class="font-bold">{{ $audit->user?->name ?? 'Sistema' }}</span></p>
                <div class="mt-2 text-[10px] font-mono p-3 bg-surface border border-border rounded-lg opacity-80 overflow-x-auto">
                    {{ json_encode($audit->after ?? $audit->metadata) }}
                </div>
            </div>
            @empty
            <p class="py-8 text-center text-text-secondary italic">Ainda não há registros relevantes.</p>
            @endforelse
        </div>
    </div>

    <!-- TAB: Evidências & Cobrança Observada (P0-07 / P0-08) -->
    <div x-show="tab === 'evidence'" x-cloak class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <!-- Evidências Privadas (SHA-256) -->
        <div class="bg-white rounded-2xl border border-border p-6 shadow-sm space-y-5">
            <div>
                <h3 class="text-base font-bold text-text-primary">Evidências Documentais Privadas (SHA-256)</h3>
                <p class="text-xs text-text-secondary mt-1">PDF, PNG, JPG, CSV, TXT ou JSON (máx. 10 MB) verificados por hash SHA-256 no servidor.</p>
            </div>

            <form method="POST" action="{{ route('surgeries.evidence.store', $surgery) }}" enctype="multipart/form-data" class="space-y-3 bg-surface p-4 rounded-xl border border-border">
                @csrf
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-semibold text-text-secondary mb-1">Tipo de Vínculo</label>
                        <select name="link_type" class="w-full rounded-xl border border-border px-3 py-2 text-xs bg-white">
                            <option value="surgical_sheet">Folha de Sala</option>
                            <option value="authorization_guide">Guia de Autorização</option>
                            <option value="medical_disclaimer">Disclaimer Médico</option>
                            <option value="billing_invoice">Espelho de Cobrança</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-text-secondary mb-1">Arquivo</label>
                        <input type="file" name="file" required class="w-full text-xs text-text-secondary">
                    </div>
                </div>
                <button type="submit" class="px-4 py-2 bg-primary text-white rounded-xl text-xs font-bold hover:bg-blue-700 transition">
                    Anexar Evidência Privada
                </button>
            </form>

            <div class="space-y-2">
                @forelse($evidences as $ev)
                <div class="border border-border rounded-xl p-3 flex items-center justify-between text-xs">
                    <div>
                        <div class="font-semibold text-text-primary">{{ $ev->original_filename }} (v{{ $ev->version }})</div>
                        <div class="font-mono text-[11px] text-text-secondary">SHA-256: {{ substr($ev->sha256, 0, 20) }}… · {{ number_format($ev->byte_size / 1024, 1) }} KB</div>
                    </div>
                    <a href="{{ route('evidence.download', $ev) }}" class="text-primary font-bold hover:underline">Download</a>
                </div>
                @empty
                <p class="text-xs text-text-secondary italic py-4 text-center">Nenhuma evidência anexada a esta cirurgia.</p>
                @endforelse
            </div>
        </div>

        <!-- Cobrança Observada (P0-08) -->
        <div class="bg-white rounded-2xl border border-border p-6 shadow-sm space-y-5">
            <div>
                <h3 class="text-base font-bold text-text-primary">Cobrança Observada (BCMath / Moeda Explícita)</h3>
                <p class="text-xs text-text-secondary mt-1">Registra linhas de cobrança ou estorno para conciliação contra o consumo confirmado (AUD-003).</p>
            </div>

            @if($canAudit)
            <form method="POST" action="{{ route('surgeries.billing.store', $surgery) }}" class="space-y-3 bg-surface p-4 rounded-xl border border-border">
                @csrf
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-semibold text-text-secondary mb-1">Documento / Fatura</label>
                        <input type="text" name="document_ref" required placeholder="Ex: FAT-2026-001" class="w-full rounded-xl border border-border px-3 py-2 text-xs bg-white">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-text-secondary mb-1">Chave da Linha</label>
                        <input type="text" name="business_line_key" required placeholder="Ex: BL-ITEM-1" class="w-full rounded-xl border border-border px-3 py-2 text-xs bg-white">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block text-xs font-semibold text-text-secondary mb-1">Produto do Catálogo</label>
                        <select name="product_template_id" required class="w-full rounded-xl border border-border px-3 py-2 text-xs bg-white">
                            @foreach($catalog_products as $prod)
                                <option value="{{ $prod->id }}">{{ $prod->codigo }} — {{ $prod->nome }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-text-secondary mb-1">Quantidade</label>
                        <input type="number" step="0.0001" min="0.0001" name="quantity" required value="1" class="w-full rounded-xl border border-border px-3 py-2 text-xs bg-white">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-text-secondary mb-1">Preço Unitário (opcional)</label>
                        <input type="number" step="0.01" min="0" name="unit_price" placeholder="Ex: 350.00" class="w-full rounded-xl border border-border px-3 py-2 text-xs bg-white">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-text-secondary mb-1">Moeda (ISO-4217)</label>
                        <input type="text" name="currency" value="BRL" maxlength="3" required class="w-full rounded-xl border border-border px-3 py-2 text-xs bg-white uppercase">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-text-secondary mb-1">Tipo</label>
                        <select name="line_type" class="w-full rounded-xl border border-border px-3 py-2 text-xs bg-white">
                            <option value="charge">Cobrança (charge)</option>
                            <option value="credit_reversal">Estorno (credit_reversal)</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block text-xs font-semibold text-text-secondary mb-1">Motivo da Revisão (opcional — para v2+ do mesmo documento)</label>
                        <input type="text" name="revision_reason" maxlength="255" placeholder="Ex: Retificação de quantidade após conferência de folha de sala" class="w-full rounded-xl border border-border px-3 py-2 text-xs bg-white">
                    </div>
                </div>
                <button type="submit" class="px-4 py-2 bg-primary text-white rounded-xl text-xs font-bold hover:bg-blue-700 transition">
                    Registrar Cobrança Observada
                </button>
            </form>
            @endif

            <div class="space-y-3">
                @forelse($billingObservations as $obs)
                <div class="border border-border rounded-xl p-3 text-xs space-y-1.5">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-text-primary">{{ $obs->external_document_ref }} · Rev v{{ $obs->revision }}</span>
                        <span class="px-2 py-0.5 rounded-full font-semibold {{ $obs->document_state === 'confirmed' ? 'bg-green-100 text-success' : 'bg-slate-100 text-text-secondary' }}">
                            {{ $obs->document_state }}
                        </span>
                    </div>
                    @foreach($obs->lines as $bl)
                        <div class="font-mono text-[11px] text-text-secondary">
                            {{ $bl->product_ref }} · {{ $bl->line_type }} · Qtd: {{ $bl->quantity }} · {{ $bl->currency }} {{ $bl->unit_price ?? 'N/I' }}
                        </div>
                    @endforeach
                    @if($obs->revision_reason)
                        <div class="text-[11px] text-text-secondary italic">Motivo da revisão: {{ $obs->revision_reason }}</div>
                    @endif
                </div>
                @empty
                <p class="text-xs text-text-secondary italic py-4 text-center">Nenhuma observação de cobrança registrada.</p>
                @endforelse
            </div>
        </div>
    </div>

    <!-- TAB: Auditoria Determinística (P0-09 / P0-10) -->
    <div x-show="tab === 'audit_engine'" x-cloak class="space-y-6">
        <div class="bg-white rounded-2xl border border-border p-6 shadow-sm flex flex-wrap items-center justify-between gap-4">
            <div>
                <h3 class="text-base font-bold text-text-primary">Motor de Auditoria Determinística (AUD-001 a AUD-010)</h3>
                <p class="text-xs text-text-secondary mt-1">Avalia snapshot congelado de custódia, autorização, cobrança e evidências sem alterar fatos operacionais.</p>
            </div>
            @if($canAudit)
            <form method="POST" action="{{ route('surgeries.audit.run', $surgery) }}">
                @csrf
                <button type="submit" class="px-5 py-2.5 bg-primary text-white rounded-xl text-xs font-bold shadow-sm hover:bg-blue-700 transition">
                    Executar Auditoria Determinística
                </button>
            </form>
            @endif
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="bg-white rounded-2xl border border-border p-6 shadow-sm space-y-3">
                <h4 class="text-sm font-bold text-text-primary">Achados da Cirurgia ({{ $findings->count() }})</h4>
                @forelse($findings as $f)
                <div class="border border-border rounded-xl p-3 flex items-center justify-between text-xs">
                    <div>
                        <span class="font-bold text-text-primary">{{ $f->rule_key }}</span>
                        <span class="font-mono text-text-secondary ml-2">{{ $f->subject_key }}</span>
                        <div class="text-[11px] text-text-secondary mt-0.5">Status: <strong>{{ $f->current_status }}</strong></div>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="px-2 py-0.5 rounded-full font-bold {{ $f->last_outcome === 'FAIL' ? 'bg-red-100 text-danger' : ($f->last_outcome === 'UNKNOWN' ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-success') }}">
                            {{ $f->last_outcome }}
                        </span>
                        @if($canAudit)
                            <a href="{{ route('findings.show', $f) }}" class="text-primary font-bold hover:underline">Revisar</a>
                        @endif
                    </div>
                </div>
                @empty
                <p class="text-xs text-text-secondary italic py-4 text-center">Nenhum achado registrado para esta cirurgia.</p>
                @endforelse
            </div>

            <div class="bg-white rounded-2xl border border-border p-6 shadow-sm space-y-3">
                <h4 class="text-sm font-bold text-text-primary">Histórico de Execuções ({{ $auditRuns->count() }})</h4>
                @forelse($auditRuns as $r)
                <div class="border border-border rounded-xl p-3 text-xs space-y-1">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-text-primary">Run #{{ $r->id }} ({{ $r->trigger }} · v{{ $r->rule_set_version }})</span>
                        <span class="px-2 py-0.5 rounded-full font-bold {{ $r->overall_outcome === 'PASS' ? 'bg-green-100 text-success' : ($r->overall_outcome === 'FAIL' ? 'bg-red-100 text-danger' : 'bg-amber-100 text-amber-800') }}">
                            {{ $r->overall_outcome }}
                        </span>
                    </div>
                    <div class="font-mono text-[11px] text-text-secondary">
                        Snapshot: {{ substr($r->input_snapshot_hash, 0, 16) }}… · {{ $r->reference_time?->format('d/m/Y H:i') }}
                    </div>
                </div>
                @empty
                <p class="text-xs text-text-secondary italic py-4 text-center">Nenhuma auditoria executada ainda.</p>
                @endforelse
            </div>
        </div>
    </div>

    <!-- Modal Disclaimer (Material Fora da Autorização) -->
    <div x-show="disclaimerModal" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
        <div @click.away="disclaimerModal = false" class="bg-white rounded-2xl border border-border shadow-xl max-w-lg w-full p-6 flex flex-col gap-5">
            <div>
                <span class="inline-block px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800 mb-2">
                    MATERIAL FORA DA GUIA AUTORIZADA
                </span>
                <h3 class="text-lg font-bold text-text-primary">Disclaimer / Justificativa Médica</h3>
                <p class="text-xs text-text-secondary mt-1">
                    O item <strong x-text="disclaimerMaterialName"></strong> não consta nos materiais autorizados pelo convênio para esta cirurgia. Registre a justificativa clínica de urgência para respaldo de auditoria e faturamento.
                </p>
            </div>

            <form :action="disclaimerAction" method="POST" class="flex flex-col gap-4">
                @csrf
                <div class="flex flex-col gap-1">
                    <label class="text-xs font-bold text-text-secondary">Justificativa de Uso (Obrigatória)</label>
                    <textarea name="justificativa_uso" x-model="disclaimerText" :required="disclaimerRequired" rows="4"
                        placeholder="Ex: Durante o procedimento constatou-se fratura/necessidade anatômica imprevista exigindo o implante de urgência..."
                        class="w-full bg-surface border border-border rounded-xl px-4 py-3 text-sm focus:ring-2 focus:ring-amber-500 outline-none"></textarea>
                </div>
                <div class="flex justify-end gap-3">
                    <button type="button" @click="disclaimerModal = false" class="px-4 py-2 bg-white border border-border text-text-secondary rounded-xl text-sm font-semibold hover:bg-surface">
                        Cancelar
                    </button>
                    <button type="submit" class="px-5 py-2 bg-amber-600 text-white rounded-xl text-sm font-bold hover:bg-amber-700 transition">
                        Confirmar Uso c/ Disclaimer
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
