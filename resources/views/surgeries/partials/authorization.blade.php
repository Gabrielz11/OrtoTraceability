@php
    $states = ['confirmed' => __('Confirmada'), 'draft' => __('Rascunho'), 'superseded' => __('Substituída'), 'voided' => __('Descartada')];
    $completeness = ['complete' => __('Completa'), 'incomplete' => __('Incompleta'), 'unknown' => __('Desconhecida'), 'not_applicable' => __('Não se aplica')];
    $current = $authorizations->firstWhere('document_state', 'confirmed');
    $drafts = $authorizations->where('document_state', 'draft')->sortByDesc('revision');
    $history = $authorizations->whereIn('document_state', ['superseded', 'voided'])->sortByDesc('revision');
    $latestRevision = $authorizations->whereIn('document_state', ['confirmed', 'superseded'])->max('revision');
    $isAdmin = auth()->user()->role === 'admin';
    $input = 'bg-white border border-border rounded-lg px-3 py-2 text-xs outline-none focus:ring-2 focus:ring-primary';
    $label = 'text-[10px] font-bold uppercase text-text-secondary';
@endphp

<div x-show="tab === 'authorization'" class="flex flex-col gap-6">
    @if($errors->any())
    <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-danger">
        @foreach($errors->all() as $message)
            <p>{{ __($message) }}</p>
        @endforeach
    </div>
    @endif

    @foreach(collect([$current])->filter()->concat($drafts) as $auth)
    <div class="bg-white rounded-2xl border border-border p-6 shadow-sm flex flex-col gap-5">
        <div class="flex flex-wrap items-center justify-between gap-4 border-b border-border pb-4">
            <div>
                <p class="{{ $label }}">{{ $auth->document_state === 'confirmed' ? __('Autorização vigente') : __('Rascunho') }}</p>
                <h3 class="text-xl font-bold text-text-primary">{{ $auth->plano_saude }}</h3>
                <p class="text-xs text-text-secondary mt-1">
                    {{ __('Código') }}: <span class="font-bold text-text-primary">{{ $auth->codigo_autorizacao ?? '—' }}</span>
                    @if($auth->validade_autorizacao)
                        • Validade: {{ $auth->validade_autorizacao->format('d/m/Y') }}
                    @endif
                </p>
                @include('surgeries.partials.authorization-effective-at')
            </div>
            <span class="px-3 py-1 rounded-full text-xs font-bold {{ $auth->document_state === 'confirmed' ? 'bg-green-100 text-success' : 'bg-amber-100 text-amber-700' }}">
                {{ __('Revisão') }} {{ $auth->revision }} · {{ $states[$auth->document_state] }} · {{ __('Completude') }}: {{ $completeness[$auth->completeness_status] }}
            </span>
        </div>

        @include('surgeries.partials.authorization-items', ['removable' => $canOperate && $auth->document_state === 'draft'])

        @if($auth->document_state === 'draft' && $canOperate)
        <form action="{{ route('authorizations.add-item', $auth) }}" method="POST" x-data="{ product: '', description: '' }" class="p-4 bg-surface rounded-xl border border-border grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
            @csrf
            <input type="hidden" name="tab" value="authorization">
            <label class="md:col-span-6 flex flex-col gap-1">
                <span class="{{ $label }}">{{ __('Produto do catálogo') }}</span>
                <select name="product_template_id" x-model="product" @change="description = product ? $event.target.selectedOptions[0].dataset.name : ''" class="{{ $input }}">
                    <option value="">{{ __('Texto livre (não mapeado)') }}</option>
                    @foreach($catalog_products as $product)
                        <option value="{{ $product->id }}" data-name="{{ $product->nome }}">{{ $product->codigo }} — {{ $product->nome }}</option>
                    @endforeach
                </select>
            </label>
            <label class="md:col-span-6 flex flex-col gap-1">
                <span class="{{ $label }}">{{ __('Descrição') }}</span>
                <input type="text" name="descricao_produto" x-model="description" :readonly="!!product" :required="!product" maxlength="255" class="{{ $input }}">
            </label>
            <label class="md:col-span-2 flex flex-col gap-1">
                <span class="{{ $label }}">{{ __('Quantidade') }}</span>
                <input type="number" name="quantidade_autorizada" value="1" min="1" required class="{{ $input }}">
            </label>
            <label class="md:col-span-3 flex flex-col gap-1">
                <span class="{{ $label }}">{{ __('Cobertura') }}</span>
                <select name="coberto" class="{{ $input }}">
                    <option value="1">{{ __('Coberto') }}</option>
                    <option value="0">{{ __('Não coberto') }}</option>
                </select>
            </label>
            <button type="submit" class="md:col-span-3 md:col-start-10 py-2 bg-primary text-white rounded-lg text-xs font-bold">{{ __('Adicionar item') }}</button>
            <p class="md:col-span-12 text-[11px] text-text-secondary">{{ __('Item sem produto do catálogo: a auditoria pode não conseguir compará-lo.') }}</p>
        </form>

        @if($current && $auth->revision < $latestRevision)
            <p class="text-xs text-amber-700 dark:text-amber-400">{{ __('Este rascunho é mais antigo que a guia vigente: só pode ser descartado.') }}</p>
        @elseif($current && !$isAdmin)
            <p class="text-xs text-text-secondary">{{ __('Somente um administrador substitui a guia vigente.') }}</p>
        @else
        <form action="{{ route('authorizations.confirm', $auth) }}" method="POST" class="flex flex-wrap items-end gap-3">
            @csrf
            <input type="hidden" name="tab" value="authorization">
            <label class="flex flex-col gap-1">
                <span class="{{ $label }}">{{ __('Completude') }}</span>
                <select name="completeness_status" required class="{{ $input }}">
                    <option value="">{{ __('Selecione a completude') }}</option>
                    @foreach($completeness as $value => $text)
                        <option value="{{ $value }}">{{ $text }}</option>
                    @endforeach
                </select>
            </label>
            <label class="flex flex-col gap-1" x-data="{ local: '' }">
                <span class="{{ $label }}">{{ __('Vigência (opcional)') }}</span>
                <input type="datetime-local" name="effective_at" x-model="local" class="{{ $input }} dark:[color-scheme:dark]">
                {{-- Vale o último campo: o valor com fuso. Sem JavaScript vai só o local, que o servidor recusa. --}}
                <input type="hidden" :name="'effective_at'" :value="withTimezone(local)">
            </label>
            @if($current)
            <label class="flex flex-col gap-1 grow">
                <span class="{{ $label }}">{{ __('Motivo') }}</span>
                <input type="text" name="revision_reason" required maxlength="1000" placeholder="{{ __('Não informe dados do paciente.') }}" class="{{ $input }}">
            </label>
            @endif
            <button type="submit" class="px-4 py-2 bg-primary text-white rounded-lg text-xs font-bold">{{ __('Confirmar guia') }}</button>
        </form>
        @endif

        <form action="{{ route('authorizations.discard', $auth) }}" method="POST" class="flex flex-wrap items-end gap-3 border-t border-border pt-4">
            @csrf
            <input type="hidden" name="tab" value="authorization">
            <label class="flex flex-col gap-1 grow">
                <span class="{{ $label }}">{{ __('Motivo do descarte') }}</span>
                <input type="text" name="reason" required maxlength="1000" placeholder="{{ __('Não informe dados do paciente.') }}" class="{{ $input }}">
            </label>
            <button type="submit" class="px-4 py-2 bg-white border border-border text-danger dark:text-red-400 rounded-lg text-xs font-bold">{{ __('Descartar rascunho') }}</button>
        </form>
        @endif

        @if($auth->document_state === 'confirmed' && $isAdmin)
            @include('surgeries.partials.authorization-revision')
        @endif
    </div>
    @endforeach

    @if(!$current && $drafts->isEmpty())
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

    @if($history->isNotEmpty())
    <div class="bg-white rounded-2xl border border-border p-6 shadow-sm flex flex-col gap-3">
        <h4 class="text-sm font-bold text-text-primary">{{ __('Histórico de revisões') }}</h4>
        @foreach($history as $auth)
        <details class="border border-border rounded-xl p-3 text-xs">
            <summary class="cursor-pointer font-semibold">{{ __('Revisão') }} {{ $auth->revision }} · {{ $states[$auth->document_state] }} · {{ __('Completude') }}: {{ $completeness[$auth->completeness_status] }}</summary>
            @include('surgeries.partials.authorization-effective-at')
            @if($auth->revision_reason)
                <p class="text-text-secondary italic my-2">{{ __('Motivo') }}: {{ $auth->revision_reason }}</p>
            @endif
            @include('surgeries.partials.authorization-items', ['removable' => false])
        </details>
        @endforeach
    </div>
    @endif
</div>
