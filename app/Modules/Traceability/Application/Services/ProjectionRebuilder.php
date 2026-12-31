<?php

namespace App\Modules\Traceability\Application\Services;

use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Recalcula balance_projections a partir de custody_events + movement_lines (append-only).
 * É o único caminho autorizado a apagar linhas de balance_projections.
 */
class ProjectionRebuilder
{
    /**
     * Saldos que os eventos do tenant produzem, indexados por bucket_key.
     * Eventos antigos sem cirurgia em estado de caso caem em "c:null"; a reconstrução não os recusa.
     *
     * @return array<string, array{product_template_id:int, device_lot_id:?int, serialized_unit_id:?int, location_id:int, custody_state:string, surgery_id:?int, quantity:float}>
     */
    public function fold(int $tenantId): array
    {
        $events = CustodyEvent::withoutGlobalScope('tenant')
            ->with(['lines' => fn ($query) => $query->withoutGlobalScope('tenant')])
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->get();

        $buckets = [];

        foreach ($events as $event) {
            $sides = [
                [$event->from_location_id, $event->metadata['from_state'] ?? null, -1],
                [$event->to_location_id, $event->metadata['to_state'] ?? 'available', 1],
            ];

            foreach ($event->lines as $line) {
                foreach ($sides as [$locationId, $state, $sign]) {
                    if (!$locationId || !$state) {
                        continue;
                    }

                    $surgeryId = in_array($state, BalanceProjection::CASE_SCOPED_STATES, true) ? $event->surgery_id : null;
                    $key = BalanceProjection::makeBucketKey(
                        $tenantId, $line->product_template_id, $line->device_lot_id, $line->serialized_unit_id, $locationId, $state, $surgeryId
                    );

                    $buckets[$key] ??= [
                        'product_template_id' => $line->product_template_id,
                        'device_lot_id'       => $line->device_lot_id,
                        'serialized_unit_id'  => $line->serialized_unit_id,
                        'location_id'         => $locationId,
                        'custody_state'       => $state,
                        'surgery_id'          => $surgeryId,
                        'quantity'            => 0.0,
                    ];
                    $buckets[$key]['quantity'] = round($buckets[$key]['quantity'] + $sign * (float) $line->quantity, 4);
                }
            }
        }

        return $buckets;
    }

    /**
     * Substitui as projeções do tenant e realinha o status das séries que têm eventos.
     * O lock exclusivo no tenant impede que um movimento entre durante a reconstrução.
     *
     * @return array{buckets:int, legacy_keys:array<int,string>, ambiguous_serials:array<int,int>}
     */
    public function rebuild(int $tenantId): array
    {
        return DB::transaction(function () use ($tenantId) {
            Tenant::whereKey($tenantId)->lockForUpdate()->firstOrFail();

            $buckets = $this->fold($tenantId);
            $now = now();
            $legacyKeys = [];
            $serialStates = [];

            DB::table('balance_projections')->where('tenant_id', $tenantId)->delete();

            foreach ($buckets as $key => $bucket) {
                if ($bucket['quantity'] < 0) {
                    throw new RuntimeException("Os eventos produzem saldo negativo no bucket {$key}; nada foi alterado.");
                }

                DB::table('balance_projections')->insert(array_merge($bucket, [
                    'tenant_id'  => $tenantId,
                    'bucket_key' => $key,
                    'quantity'   => number_format($bucket['quantity'], 4, '.', ''),
                    'version'    => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));

                if (str_ends_with($key, '|c:null')) {
                    $legacyKeys[] = $key;
                }

                if ($bucket['serialized_unit_id'] && $bucket['quantity'] > 0) {
                    $serialStates[$bucket['serialized_unit_id']][] = $bucket['custody_state'];
                }
            }

            $ambiguous = [];
            foreach ($serialStates as $serialId => $states) {
                // A mesma série em dois saldos (entrada repetida) não tem um status correto a escolher.
                if (count($states) !== 1) {
                    $ambiguous[] = $serialId;
                    continue;
                }

                SerializedUnit::withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenantId)
                    ->whereKey($serialId)
                    ->update(['status' => SerializedUnit::statusFor($states[0])]);
            }

            return ['buckets' => count($buckets), 'legacy_keys' => $legacyKeys, 'ambiguous_serials' => $ambiguous];
        });
    }
}
