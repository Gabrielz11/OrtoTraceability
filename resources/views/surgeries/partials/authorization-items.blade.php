<table class="w-full text-left text-sm border border-border rounded-xl overflow-hidden">
    <thead class="bg-surface text-xs text-text-secondary border-b border-border">
        <tr>
            <th class="px-4 py-2.5">{{ __('Código') }}</th>
            <th class="px-4 py-2.5">{{ __('Descrição') }}</th>
            <th class="px-4 py-2.5 text-center">{{ __('Quantidade') }}</th>
            <th class="px-4 py-2.5 text-center">{{ __('Cobertura') }}</th>
            @if($removable)<th class="px-4 py-2.5"></th>@endif
        </tr>
    </thead>
    <tbody class="divide-y divide-border">
        @forelse($auth->items as $item)
        <tr>
            <td class="px-4 py-3 font-mono text-xs whitespace-nowrap">{{ $item->codigo_produto ?? '—' }}</td>
            <td class="px-4 py-3 font-semibold">
                {{ $item->descricao_produto }}
                @if(!$item->product_template_id && !in_array($item->codigo_produto, $catalog_codes, true))
                    <span data-unmapped class="ml-2 inline-block whitespace-nowrap px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-700">{{ __('Não mapeado') }}</span>
                @endif
            </td>
            <td class="px-4 py-3 text-center font-bold">{{ $item->quantidade_autorizada }}</td>
            <td class="px-4 py-3 text-center">
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold {{ $item->coberto ? 'bg-green-100 text-success' : 'bg-red-100 text-danger' }}">
                    {{ $item->coberto ? __('Coberto') : __('Não coberto') }}
                </span>
            </td>
            @if($removable)
            <td class="px-4 py-3 text-right">
                <form action="{{ route('authorizations.remove-item', [$auth, $item]) }}" method="POST">
                    @csrf @method('DELETE')
                    <input type="hidden" name="tab" value="authorization">
                    <button class="text-xs font-bold text-danger dark:text-red-400 hover:underline">{{ __('Remover') }}</button>
                </form>
            </td>
            @endif
        </tr>
        @empty
        <tr>
            <td colspan="{{ $removable ? 5 : 4 }}" class="px-4 py-6 text-center text-xs text-text-secondary italic">{{ __('Nenhum item.') }}</td>
        </tr>
        @endforelse
    </tbody>
</table>
