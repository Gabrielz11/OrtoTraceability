@extends('layouts.app')
@use('App\Modules\Stock\Application\Services\StockBalanceQuery')

@section('content')
<div class="flex flex-col gap-6">

    <div class="flex items-center justify-between">
        <div class="flex items-center gap-3">
            <a href="{{ route('stock.index') }}" class="text-gray-400 hover:text-gray-600 text-sm">← Estoque</a>
            <span class="text-gray-300">/</span>
            <h1 class="text-xl font-semibold text-text-primary">{{ $product->nome }}</h1>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('stock.items.create', $product) }}"
               class="text-sm bg-primary hover:bg-blue-700 text-white px-4 py-2 rounded-lg transition">
                + Entrada de Estoque
            </a>
            <a href="{{ route('stock.products.edit', $product) }}"
               class="text-sm text-gray-600 hover:text-gray-800 px-4 py-2 rounded-lg hover:bg-gray-100 transition">
                Editar
            </a>
        </div>
    </div>

    {{-- Dados do produto --}}
    <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 max-w-2xl">
        <dl class="grid grid-cols-2 gap-4 text-sm">
            <div>
                <dt class="text-gray-500">Código</dt>
                <dd class="font-medium text-text-primary mt-0.5">{{ $product->codigo }}</dd>
            </div>
            <div>
                <dt class="text-gray-500">ANVISA</dt>
                <dd class="font-medium text-text-primary mt-0.5">{{ $product->codigo_anvisa ?? '—' }}</dd>
            </div>
            <div>
                <dt class="text-gray-500">Fabricante</dt>
                <dd class="font-medium text-text-primary mt-0.5">{{ $product->fabricante }}</dd>
            </div>
            <div>
                <dt class="text-gray-500">Tipo</dt>
                <dd class="font-medium text-text-primary mt-0.5">{{ $product->tipoLabel() }}</dd>
            </div>
            <div>
                <dt class="text-gray-500">Categoria</dt>
                <dd class="font-medium text-text-primary mt-0.5">{{ $product->categoriaLabel() }}</dd>
            </div>
            @foreach(StockBalanceQuery::totals($rows) as $state => $quantity)
            <div>
                <dt class="text-gray-500">{{ __(StockBalanceQuery::STATES[$state]) }}</dt>
                <dd class="font-medium text-text-primary mt-0.5">{{ StockBalanceQuery::format($quantity) }}</dd>
            </div>
            @endforeach
        </dl>
    </div>

    <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
        @include('stock.partials.balances', ['rows' => $rows])
    </div>

</div>
@endsection
