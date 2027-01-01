@php
    $blank = ['product_template_id' => '', 'product_ref' => '', 'business_line_key' => '', 'quantity' => '1', 'unit_price' => '', 'currency' => 'BRL', 'line_type' => 'charge', 'uom' => 'EA', 'item_category' => 'implant_consumable'];
    $stored = $correcting?->lines->map(fn ($line) => [
        'product_template_id' => $line->product_template_id,
        'product_ref'         => $line->product_ref,
        'business_line_key'   => $line->business_line_key,
        'quantity'            => (string) $line->quantity,
        'unit_price'          => $line->unit_price === null ? '' : (string) $line->unit_price,
        'currency'            => $line->currency,
        'line_type'           => $line->line_type,
        'uom'                 => $line->uom,
        'item_category'       => $line->item_category,
    ])->all();
    $rows = collect(old('lines') ?? $stored ?? [$blank])->map(fn ($row) => $row + $blank)->values();
    $field = 'w-full rounded-xl border border-border px-3 py-2 text-xs bg-white';
    $caption = 'block text-xs font-semibold text-text-secondary mb-1';
@endphp

<form method="POST" action="{{ route('surgeries.billing.store', $surgery) }}" class="space-y-3 bg-surface p-4 rounded-xl border border-border"
      x-data="{ rows: @js($rows), blank: @js($blank), catalog: @js($catalog_products->map->only(['id', 'codigo', 'nome'])->values()) }">
    @csrf
    <input type="hidden" name="tab" value="evidence">
    @if($correcting)
        <input type="hidden" name="supersedes_id" value="{{ $correcting->id }}">
        <p class="text-xs font-bold text-amber-700 dark:text-amber-400">
            {{ __('Corrigindo a revisão') }} {{ $correcting->revision }} · {{ $correcting->external_document_ref }}
            <a href="{{ route('surgeries.show', ['surgery' => $surgery, 'tab' => 'evidence']) }}" class="ml-2 text-primary dark:text-blue-400 underline">{{ __('Cancelar correção') }}</a>
        </p>
    @endif
    <label class="block">
        <span class="{{ $caption }}">{{ __('Documento / Fatura') }}</span>
        <input type="text" name="document_ref" required maxlength="100" value="{{ old('document_ref', $correcting?->external_document_ref) }}" @readonly($correcting) class="{{ $field }}">
    </label>

    <template x-for="(row, i) in rows" :key="i">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3 bg-white rounded-xl border border-border">
            <label class="sm:col-span-2">
                <span class="{{ $caption }}">{{ __('Produto do catálogo') }}</span>
                <select :name="`lines[${i}][product_template_id]`" x-model="row.product_template_id" class="{{ $field }}">
                    <option value="" x-text="row.product_ref ? `{{ __('Não mapeado') }}: ${row.product_ref}` : '{{ __('Selecione o produto') }}'"></option>
                    <template x-for="product in catalog" :key="product.id">
                        <option :value="product.id" :selected="product.id == row.product_template_id" x-text="`${product.codigo} — ${product.nome}`"></option>
                    </template>
                    <template x-if="row.product_template_id && !catalog.some(p => p.id == row.product_template_id)">
                        <option :value="row.product_template_id" selected x-text="row.product_ref"></option>
                    </template>
                </select>
            </label>
            <label>
                <span class="{{ $caption }}">{{ __('Chave da linha') }}</span>
                <input type="text" :name="`lines[${i}][business_line_key]`" x-model="row.business_line_key" required maxlength="100" class="{{ $field }}">
            </label>
            <label>
                <span class="{{ $caption }}">{{ __('Quantidade') }}</span>
                <input type="text" inputmode="decimal" :name="`lines[${i}][quantity]`" x-model="row.quantity" required class="{{ $field }}">
            </label>
            <label>
                <span class="{{ $caption }}">{{ __('Preço unitário (opcional)') }}</span>
                <input type="text" inputmode="decimal" :name="`lines[${i}][unit_price]`" x-model="row.unit_price" class="{{ $field }}">
            </label>
            <label>
                <span class="{{ $caption }}">{{ __('Moeda (ISO-4217)') }}</span>
                <input type="text" :name="`lines[${i}][currency]`" x-model="row.currency" maxlength="3" required class="{{ $field }} uppercase">
            </label>
            <label>
                <span class="{{ $caption }}">{{ __('Tipo') }}</span>
                <select :name="`lines[${i}][line_type]`" x-model="row.line_type" class="{{ $field }}">
                    <option value="charge">{{ __('Cobrança') }}</option>
                    <option value="credit_reversal">{{ __('Estorno') }}</option>
                </select>
            </label>
            <div class="flex items-end justify-end">
                <button type="button" x-show="rows.length > 1" @click="rows.splice(i, 1)" class="py-2 text-xs font-bold text-danger dark:text-red-400">{{ __('Remover') }}</button>
            </div>
            <input type="hidden" :name="`lines[${i}][product_ref]`" :value="row.product_ref">
            <input type="hidden" :name="`lines[${i}][uom]`" :value="row.uom">
            <input type="hidden" :name="`lines[${i}][item_category]`" :value="row.item_category">
        </div>
    </template>
    <button type="button" @click="rows.push({ ...blank })" class="text-xs font-bold text-primary dark:text-blue-400">+ {{ __('Adicionar linha') }}</button>
    <p class="text-[11px] text-text-secondary">{{ __('Use ponto como separador decimal.') }}</p>

    <label class="block">
        <span class="{{ $caption }}">{{ __('Motivo da revisão') }}</span>
        <input type="text" name="revision_reason" maxlength="255" value="{{ old('revision_reason') }}" @required($correcting) placeholder="{{ __('Não informe dados do paciente.') }}" class="{{ $field }}">
    </label>
    <button type="submit" class="px-4 py-2 bg-primary text-white rounded-xl text-xs font-bold">{{ __('Registrar cobrança') }}</button>
</form>
