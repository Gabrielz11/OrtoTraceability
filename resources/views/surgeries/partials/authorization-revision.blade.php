@php
    $byCode = $all_products->keyBy('codigo');
    $rows = collect(old('items') ?? $auth->items->map(function ($item) use ($all_products, $byCode) {
        // Item antigo com código do catálogo e sem produto chega com o produto já selecionado.
        $product = $item->product_template_id
            ? $all_products->firstWhere('id', $item->product_template_id)
            : $byCode->get($item->codigo_produto);

        return [
            'product_template_id'   => $product?->id,
            'codigo_produto'        => $product->codigo ?? $item->codigo_produto,
            'descricao_produto'     => $product->nome ?? $item->descricao_produto,
            'quantidade_autorizada' => $item->quantidade_autorizada,
            'uom'                   => $item->uom ?? 'EA',
            'valor_unitario'        => $item->valor_unitario,
            'coberto'               => $item->coberto ? 1 : 0,
        ];
    })->all())->values();
    // Produto inativo só aparece na lista quando a guia já o usa.
    $used = $rows->pluck('product_template_id')->filter()->all();
    $options = $all_products->filter(fn ($p) => $p->ativo || in_array($p->id, $used))->map->only(['id', 'codigo', 'nome'])->values();
@endphp

<details class="border-t border-border pt-4" {{ old('items') ? 'open' : '' }}>
    <summary class="cursor-pointer text-sm font-bold text-primary dark:text-blue-400">{{ __('Criar revisão') }}</summary>
    <form action="{{ route('authorizations.revise', $auth) }}" method="POST" class="flex flex-col gap-4 mt-4"
          x-data="{
              rows: @js($rows),
              catalog: @js($options),
              pick(row, id) {
                  const product = this.catalog.find(p => p.id == id);
                  row.codigo_produto = product ? product.codigo : '';
                  row.descricao_produto = product ? product.nome : '';
              },
          }">
        @csrf
        <input type="hidden" name="tab" value="authorization">
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            <label class="flex flex-col gap-1">
                <span class="{{ $label }}">Plano de Saúde</span>
                <input type="text" name="plano_saude" required value="{{ old('plano_saude', $auth->plano_saude) }}" class="{{ $input }}">
            </label>
            <label class="flex flex-col gap-1">
                <span class="{{ $label }}">{{ __('Código') }}</span>
                <input type="text" name="codigo_autorizacao" value="{{ old('codigo_autorizacao', $auth->codigo_autorizacao) }}" class="{{ $input }}">
            </label>
            <label class="flex flex-col gap-1">
                <span class="{{ $label }}">Validade</span>
                <input type="date" name="validade_autorizacao" value="{{ old('validade_autorizacao', $auth->validade_autorizacao?->format('Y-m-d')) }}" class="{{ $input }} dark:[color-scheme:dark]">
            </label>
        </div>

        <template x-for="(row, i) in rows" :key="i">
            <div class="grid grid-cols-1 md:grid-cols-12 gap-2 items-end p-3 bg-surface rounded-xl border border-border">
                <label class="md:col-span-6 flex flex-col gap-1">
                    <span class="{{ $label }}">{{ __('Produto do catálogo') }}</span>
                    <select :name="`items[${i}][product_template_id]`" x-model="row.product_template_id" @change="pick(row, $event.target.value)" class="{{ $input }}">
                        <option value="">{{ __('Texto livre (não mapeado)') }}</option>
                        <template x-for="product in catalog" :key="product.id">
                            <option :value="product.id" :selected="product.id == row.product_template_id" x-text="`${product.codigo} — ${product.nome}`"></option>
                        </template>
                    </select>
                </label>
                <label class="md:col-span-6 flex flex-col gap-1">
                    <span class="{{ $label }}">{{ __('Descrição') }}</span>
                    <input type="text" :name="`items[${i}][descricao_produto]`" x-model="row.descricao_produto" :readonly="!!row.product_template_id" :required="!row.product_template_id" maxlength="255" class="{{ $input }}">
                </label>
                <label class="md:col-span-2 flex flex-col gap-1">
                    <span class="{{ $label }}">{{ __('Quantidade') }}</span>
                    <input type="number" min="1" required :name="`items[${i}][quantidade_autorizada]`" x-model="row.quantidade_autorizada" class="{{ $input }}">
                </label>
                <label class="md:col-span-3 flex flex-col gap-1">
                    <span class="{{ $label }}">{{ __('Cobertura') }}</span>
                    <select :name="`items[${i}][coberto]`" x-model="row.coberto" class="{{ $input }}">
                        <option value="1">{{ __('Coberto') }}</option>
                        <option value="0">{{ __('Não coberto') }}</option>
                    </select>
                </label>
                <button type="button" @click="rows.splice(i, 1)" class="md:col-span-2 md:col-start-11 py-2 text-xs font-bold text-danger dark:text-red-400">{{ __('Remover') }}</button>
                <input type="hidden" :name="`items[${i}][codigo_produto]`" :value="row.codigo_produto">
                <input type="hidden" :name="`items[${i}][uom]`" :value="row.uom || 'EA'">
                <input type="hidden" :name="`items[${i}][valor_unitario]`" :value="row.valor_unitario">
            </div>
        </template>
        <button type="button" @click="rows.push({ product_template_id: '', descricao_produto: '', quantidade_autorizada: 1, coberto: 1, uom: 'EA' })" class="self-start text-xs font-bold text-primary dark:text-blue-400">+ {{ __('Adicionar item') }}</button>

        <div class="flex flex-wrap items-end gap-3">
            <label class="flex flex-col gap-1">
                <span class="{{ $label }}">{{ __('Completude') }}</span>
                <select name="completeness_status" required class="{{ $input }}">
                    <option value="">{{ __('Selecione a completude') }}</option>
                    @foreach($completeness as $value => $text)
                        <option value="{{ $value }}" @selected(old('completeness_status') === $value)>{{ $text }}</option>
                    @endforeach
                </select>
            </label>
            <label class="flex flex-col gap-1 grow">
                <span class="{{ $label }}">{{ __('Motivo da revisão') }}</span>
                <input type="text" name="revision_reason" required maxlength="1000" value="{{ old('revision_reason') }}" placeholder="{{ __('Não informe dados do paciente.') }}" class="{{ $input }}">
            </label>
            <button type="submit" class="px-4 py-2 bg-primary text-white rounded-lg text-xs font-bold">{{ __('Criar revisão') }}</button>
        </div>
    </form>
</details>
