<?php

namespace App\Modules\Stock\Application\Services;

use App\Modules\Kit\Domain\Models\KitTemplate;
use Illuminate\Support\Collection;

class StockAlertService
{
    public function kitsComEstoqueInsuficiente(): Collection
    {
        return KitTemplate::where('ativo', true)
            ->with('items.productTemplate')
            ->get()
            ->filter(fn ($kit) => !$kit->podeSerMontado())
            ->map(function ($kit) {
                return [
                    'kit'            => $kit,
                    'itens_faltando' => $kit->itensComEstoqueInsuficiente(),
                ];
            });
    }
}
