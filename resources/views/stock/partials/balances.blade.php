@use('App\Modules\Stock\Application\Services\StockBalanceQuery')
{{-- Saldos do ledger por lote e série. --}}
<div class="overflow-x-auto">
    <table class="w-full text-left text-sm">
        <thead class="bg-surface text-xs text-text-secondary border-b border-border">
            <tr>
                <th class="px-4 py-2.5">{{ __('Lote') }}</th>
                <th class="px-4 py-2.5">{{ __('Série') }}</th>
                <th class="px-4 py-2.5">{{ __('Validade') }}</th>
                @foreach(StockBalanceQuery::STATES as $label)
                <th class="px-4 py-2.5 text-center whitespace-nowrap">{{ __($label) }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody class="divide-y divide-border">
            @forelse($rows as $row)
            <tr>
                <td class="px-4 py-3 font-mono text-xs text-text-primary">{{ $row['lot']?->lot_code ?? '—' }}</td>
                <td class="px-4 py-3 font-mono text-xs text-text-primary">{{ $row['serial'] ?? '—' }}</td>
                <td class="px-4 py-3 text-xs whitespace-nowrap text-text-secondary">
                    @if($row['lot']?->expiry_date)
                        {{ $row['lot']->expiry_date->format('d/m/Y') }}
                        @if($row['lot']->isExpiredAt())
                        <span class="ml-1 px-2 py-0.5 rounded-full font-bold bg-red-100 text-red-700">{{ __('vencido') }}</span>
                        @elseif($row['lot']->isNearExpiry())
                        <span class="ml-1 px-2 py-0.5 rounded-full font-bold bg-yellow-100 text-yellow-700">{{ __('a vencer') }}</span>
                        @endif
                    @else
                        {{ __('não informada') }}
                    @endif
                </td>
                @foreach($row['quantities'] as $quantity)
                <td class="px-4 py-3 text-center {{ $quantity > 0 ? 'font-bold text-text-primary' : 'text-text-secondary' }}">{{ StockBalanceQuery::format($quantity) }}</td>
                @endforeach
            </tr>
            @empty
            <tr>
                <td colspan="{{ 3 + count(StockBalanceQuery::STATES) }}" class="px-4 py-6 text-center text-xs text-text-secondary italic">{{ __('Nenhum saldo no momento.') }}</td>
            </tr>
            @endforelse
        </tbody>
    </table>
</div>
