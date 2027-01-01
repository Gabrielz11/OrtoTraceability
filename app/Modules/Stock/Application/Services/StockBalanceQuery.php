<?php

namespace App\Modules\Stock\Application\Services;

use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Saldos do ledger para as telas de estoque. Tabela, contadores e alertas partem daqui. */
class StockBalanceQuery
{
    /** Estados mostrados, com o título da coluna. Consumido e descartado não são mais estoque. */
    public const STATES = [
        'available'         => 'Disponível',
        'in_transit'        => 'Em trânsito',
        'case_custody'      => 'Em caso',
        'return_inspection' => 'Inspeção',
        'quarantine'        => 'Quarentena',
    ];

    /**
     * Linhas por lote e série de cada produto, da validade mais próxima para a mais distante; sem validade no fim.
     *
     * @param array<int, int> $productIds
     * @return Collection<int, Collection<int, array{lot:?DeviceLot, serial:?string, quantities:array<string, float>}>>
     */
    public function byProduct(array $productIds): Collection
    {
        return BalanceProjection::with(['lot', 'serializedUnit'])
            ->whereIn('product_template_id', $productIds)
            ->whereIn('custody_state', array_keys(self::STATES))
            ->where('quantity', '>', 0)
            ->orderBy('id')
            ->get()
            ->groupBy('product_template_id')
            ->map(fn (Collection $balances) => $balances
                ->groupBy(fn (BalanceProjection $balance) => "{$balance->device_lot_id}|{$balance->serialized_unit_id}")
                ->map(fn (Collection $group) => [
                    'lot'        => $group->first()->lot,
                    'serial'     => $group->first()->serializedUnit?->serial_number,
                    'quantities' => self::sumByState($group),
                ])
                ->sortBy(fn (array $row) => $row['lot']?->expiry_date?->toDateString() ?? '9999-12-31')
                ->values());
    }

    /** @return array<string, float> total de cada estado */
    public static function totals(Collection $rows): array
    {
        return array_map(
            fn (string $state) => (float) $rows->sum(fn (array $row) => $row['quantities'][$state]),
            array_combine(array_keys(self::STATES), array_keys(self::STATES)),
        );
    }

    /** Lotes vencidos com saldo disponível. */
    public function expiredLots(): Builder
    {
        return $this->lotsInStock()->whereDate('expiry_date', '<', today());
    }

    /** Lotes com saldo disponível que vencem no período, sem os já vencidos. */
    public function expiringLots(int $days = 30): Builder
    {
        return $this->lotsInStock()
            ->whereDate('expiry_date', '>=', today())
            ->whereDate('expiry_date', '<=', today()->addDays($days));
    }

    /** Ids dos produtos com saldo disponível, para uso em subconsulta. */
    public function productsInStock(): Builder
    {
        return BalanceProjection::where('custody_state', 'available')->where('quantity', '>', 0)->select('product_template_id');
    }

    public static function format(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 4, ',', '.'), '0'), ',');
    }

    private function lotsInStock(): Builder
    {
        return DeviceLot::whereIn('id', BalanceProjection::where('custody_state', 'available')
            ->where('quantity', '>', 0)->whereNotNull('device_lot_id')->select('device_lot_id'));
    }

    /** @return array<string, float> */
    private static function sumByState(Collection $balances): array
    {
        $sums = array_fill_keys(array_keys(self::STATES), 0.0);
        foreach ($balances as $balance) {
            $sums[$balance->custody_state] += (float) $balance->quantity;
        }

        return $sums;
    }
}
