<?php

namespace App\Modules\Traceability\Application\Services;

use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\Evidence\Domain\Models\EvidenceLink;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\MovementLine;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use Illuminate\Support\Collection;

/**
 * Direct and reverse traceability lookup across lots, serialized units, and products (P0-11, BR-023, AT-26).
 * Strictly relies on BelongsToTenant global scopes so cross-tenant data is never exposed.
 */
class TraceabilityExplorerService
{
    public const ALLOWED_TYPES = ['auto', 'lot', 'serial', 'product'];

    /**
     * @return array{
     *   query: string,
     *   type: string,
     *   found: bool,
     *   lots: Collection,
     *   serialized_units: Collection,
     *   balances: Collection,
     *   state_totals: array<string, string>,
     *   timeline: Collection,
     *   impacted_surgeries: Collection,
     *   findings: Collection,
     *   evidences: Collection
     * }
     */
    public function explore(string $rawQuery, string $type = 'auto'): array
    {
        $query = trim($rawQuery);
        $normalizedType = in_array($type, self::ALLOWED_TYPES, true) ? $type : 'auto';

        if ($query === '') {
            return $this->emptyResult($query, $normalizedType);
        }

        $lots = collect();
        $serializedUnits = collect();

        if (in_array($normalizedType, ['auto', 'serial'], true)) {
            $serializedUnits = SerializedUnit::with(['product', 'lot'])
                ->where('serial_number', 'like', "%{$query}%")
                ->orderBy('id')
                ->limit(50)
                ->get();
        }

        if (in_array($normalizedType, ['auto', 'lot'], true)) {
            $lots = DeviceLot::with('product')
                ->where('lot_code', 'like', "%{$query}%")
                ->orderBy('id')
                ->limit(50)
                ->get();
        }

        if (in_array($normalizedType, ['auto', 'product'], true) && $lots->isEmpty() && $serializedUnits->isEmpty()) {
            $productIds = ProductTemplate::where('codigo', 'like', "%{$query}%")
                ->orWhere('nome', 'like', "%{$query}%")
                ->pluck('id');

            if ($productIds->isNotEmpty()) {
                $lots = DeviceLot::with('product')
                    ->whereIn('product_template_id', $productIds)
                    ->orderBy('id')
                    ->limit(50)
                    ->get();

                $serializedUnits = SerializedUnit::with(['product', 'lot'])
                    ->whereIn('product_template_id', $productIds)
                    ->orderBy('id')
                    ->limit(50)
                    ->get();
            }
        }

        // Se encontrou unidades seriadas, incluir os respectivos lotes para reconstrução completa
        $serialLotIds = $serializedUnits->pluck('device_lot_id')->filter()->unique();
        if ($serialLotIds->isNotEmpty()) {
            $extraLots = DeviceLot::with('product')
                ->whereIn('id', $serialLotIds->diff($lots->pluck('id')))
                ->get();
            $lots = $lots->merge($extraLots)->unique('id')->values();
        }

        $lotIds    = $lots->pluck('id')->all();
        $serialIds = $serializedUnits->pluck('id')->all();

        if (empty($lotIds) && empty($serialIds)) {
            return $this->emptyResult($query, $normalizedType);
        }

        // 1. Saldos atuais por bucket (BalanceProjection)
        // Da cirurgia só o necessário para distinguir as linhas: nada de paciente ou médico.
        $balances = BalanceProjection::with(['product', 'lot', 'serializedUnit', 'location.organization', 'surgery:id,procedimento'])
            ->where(function ($q) use ($lotIds, $serialIds, $normalizedType) {
                if ($normalizedType === 'serial' && !empty($serialIds)) {
                    $q->whereIn('serialized_unit_id', $serialIds);
                } else {
                    if (!empty($lotIds)) {
                        $q->whereIn('device_lot_id', $lotIds);
                    }
                    if (!empty($serialIds)) {
                        $q->orWhereIn('serialized_unit_id', $serialIds);
                    }
                }
            })
            ->where('quantity', '>', 0)
            ->orderBy('custody_state')
            ->orderBy('location_id')
            ->orderBy('surgery_id')
            ->get();

        $stateTotals = [];
        foreach ($balances as $b) {
            $state = (string) $b->custody_state;
            $stateTotals[$state] = bcadd($stateTotals[$state] ?? '0.0000', (string) $b->quantity, 4);
        }

        // 2. Linha do tempo cronológica de movimentações (MovementLine + CustodyEvent)
        $timeline = MovementLine::with([
            'custodyEvent.fromLocation.organization',
            'custodyEvent.toLocation.organization',
            'custodyEvent.surgery',
            'custodyEvent.actor',
            'product',
            'lot',
            'serializedUnit',
        ])
            ->where(function ($q) use ($lotIds, $serialIds, $normalizedType) {
                if ($normalizedType === 'serial' && !empty($serialIds)) {
                    $q->whereIn('serialized_unit_id', $serialIds);
                } else {
                    if (!empty($lotIds)) {
                        $q->whereIn('device_lot_id', $lotIds);
                    }
                    if (!empty($serialIds)) {
                        $q->orWhereIn('serialized_unit_id', $serialIds);
                    }
                }
            })
            ->join('custody_events', 'movement_lines.custody_event_id', '=', 'custody_events.id')
            ->orderBy('custody_events.occurred_at')
            ->orderBy('movement_lines.id')
            ->select('movement_lines.*')
            ->get();

        // 3. Cirurgias impactadas (busca reversa para recall/auditoria)
        $surgeryIds = $timeline
            ->pluck('custodyEvent.surgery_id')
            ->filter()
            ->unique()
            ->values();

        $impactedSurgeries = $surgeryIds->isNotEmpty()
            ? Surgery::whereIn('id', $surgeryIds)->orderByDesc('data_hora')->get()
            : collect();

        // 4. Achados de auditoria vinculados aos casos impactados
        $findings = $surgeryIds->isNotEmpty()
            ? Finding::with('surgery')
                ->whereIn('surgery_id', $surgeryIds)
                ->latest('updated_at')
                ->get()
            : collect();

        // 5. Evidências vinculadas aos casos ou eventos de custódia encontrados
        $eventIds = $timeline->pluck('custody_event_id')->filter()->unique()->values();
        $evidences = collect();
        if ($surgeryIds->isNotEmpty() || $eventIds->isNotEmpty()) {
            $links = EvidenceLink::with('evidence')
                ->where(function ($q) use ($surgeryIds, $eventIds) {
                    if ($surgeryIds->isNotEmpty()) {
                        $q->where(function ($sq) use ($surgeryIds) {
                            $sq->where('entity_type', 'surgery')->whereIn('entity_id', $surgeryIds);
                        });
                    }
                    if ($eventIds->isNotEmpty()) {
                        $q->orWhere(function ($eq) use ($eventIds) {
                            $eq->where('entity_type', 'custody_event')->whereIn('entity_id', $eventIds);
                        });
                    }
                })
                ->get();

            $evidences = $links
                ->pluck('evidence')
                ->filter()
                ->unique('id')
                ->values();
        }

        return [
            'query'              => $query,
            'type'               => $normalizedType,
            'found'              => true,
            'lots'               => $lots,
            'serialized_units'   => $serializedUnits,
            'balances'           => $balances,
            'state_totals'       => $stateTotals,
            'timeline'           => $timeline,
            'impacted_surgeries' => $impactedSurgeries,
            'findings'           => $findings,
            'evidences'          => $evidences,
        ];
    }

    private function emptyResult(string $query, string $type): array
    {
        return [
            'query'              => $query,
            'type'               => $type,
            'found'              => false,
            'lots'               => collect(),
            'serialized_units'   => collect(),
            'balances'           => collect(),
            'state_totals'       => [],
            'timeline'           => collect(),
            'impacted_surgeries' => collect(),
            'findings'           => collect(),
            'evidences'          => collect(),
        ];
    }
}
