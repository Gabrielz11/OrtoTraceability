<?php

namespace App\Modules\Traceability\Application\Services;

use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Traceability\Domain\Exceptions\IdempotencyConflictException;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\IdempotencyRecord;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\MovementLine;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Transactional append-only custody ledger & balance projection service (P0-03).
 * Enforces BR-001, BR-002, BR-003, BR-004, BR-005, BR-017.
 */
class CustodyLedgerService
{
    /**
     * External receipt into a target location (default custody_state = 'available').
     *
     * @param array<int, array{product_template_id:int, device_lot_id?:?int, serialized_unit_id?:?int, quantity:string|int|float, uom?:string}> $lines
     */
    public function recordReceipt(
        Location $toLocation,
        array $lines,
        ?string $idempotencyKey = null,
        string $reason = 'Entrada de material',
        string $sourceSystem = 'manual',
        ?Carbon $occurredAt = null,
        ?string $correlationId = null,
        string $toState = 'available'
    ): CustodyEvent {
        $tenantId = $this->resolveTenantId();
        $this->assertLocationBelongsToTenant($toLocation, $tenantId);
        $normalizedLines = $this->validateAndNormalizeLines($lines, $tenantId, false, $occurredAt);

        $requestPayload = [
            'to_location_id' => $toLocation->id,
            'to_state'       => $toState,
            'lines'          => $normalizedLines,
            'reason'         => $reason,
            'source_system'  => $sourceSystem,
        ];

        return $this->executeIdempotent(
            tenantId: $tenantId,
            operation: 'custody.receipt',
            idempotencyKey: $idempotencyKey,
            requestPayload: $requestPayload,
            callback: function () use ($tenantId, $toLocation, $normalizedLines, $reason, $sourceSystem, $occurredAt, $correlationId, $toState) {
                $now = now()->utc();
                $event = CustodyEvent::create([
                    'tenant_id'      => $tenantId,
                    'event_uuid'     => (string) Str::uuid(),
                    'event_type'     => 'receipt',
                    'to_location_id' => $toLocation->id,
                    'occurred_at'    => ($occurredAt ?? $now)->utc(),
                    'recorded_at'    => $now,
                    'actor_user_id'  => auth()->id(),
                    'source_system'  => $sourceSystem,
                    'reason'         => $reason,
                    'correlation_id' => $correlationId,
                    'metadata'       => ['to_state' => $toState],
                ]);

                foreach ($normalizedLines as $line) {
                    MovementLine::create([
                        'tenant_id'           => $tenantId,
                        'custody_event_id'    => $event->id,
                        'product_template_id' => $line['product_template_id'],
                        'device_lot_id'       => $line['device_lot_id'],
                        'serialized_unit_id'  => $line['serialized_unit_id'],
                        'quantity'            => $line['quantity'],
                        'uom'                 => $line['uom'],
                    ]);

                    $this->adjustBucket(
                        tenantId: $tenantId,
                        productId: $line['product_template_id'],
                        lotId: $line['device_lot_id'],
                        serialId: $line['serialized_unit_id'],
                        locationId: $toLocation->id,
                        custodyState: $toState,
                        delta: (float) $line['quantity']
                    );
                }

                return $event->load('lines');
            }
        );
    }

    /**
     * Atomic transfer between two buckets (fromLocation/fromState -> toLocation/toState).
     * Acquires row locks in deterministic bucket_key order to prevent deadlocks and negative balances (BR-004).
     *
     * @param array<int, array{product_template_id:int, device_lot_id?:?int, serialized_unit_id?:?int, quantity:string|int|float, uom?:string, disposition?:?string}> $lines
     */
    public function transfer(
        Location $fromLocation,
        string $fromState,
        Location $toLocation,
        string $toState,
        array $lines,
        string $eventType = 'transfer',
        ?int $surgeryId = null,
        ?string $idempotencyKey = null,
        ?string $reason = null,
        string $sourceSystem = 'manual',
        ?Carbon $occurredAt = null,
        ?string $correlationId = null,
        bool $enforceLotNotBlocked = true,
        ?callable $afterLedgerHook = null,
        ?int $reversalOfEventId = null
    ): CustodyEvent {
        $tenantId = $this->resolveTenantId();
        $this->assertLocationBelongsToTenant($fromLocation, $tenantId);
        $this->assertLocationBelongsToTenant($toLocation, $tenantId);
        $normalizedLines = $this->validateAndNormalizeLines($lines, $tenantId, $enforceLotNotBlocked, $occurredAt);

        $requestPayload = [
            'event_type'       => $eventType,
            'surgery_id'       => $surgeryId,
            'from_location_id' => $fromLocation->id,
            'from_state'       => $fromState,
            'to_location_id'   => $toLocation->id,
            'to_state'         => $toState,
            'lines'            => $normalizedLines,
            'reason'           => $reason,
        ];

        return $this->executeIdempotent(
            tenantId: $tenantId,
            operation: 'custody.' . $eventType,
            idempotencyKey: $idempotencyKey,
            requestPayload: $requestPayload,
            callback: function () use (
                $tenantId, $fromLocation, $fromState, $toLocation, $toState,
                $normalizedLines, $eventType, $surgeryId, $reason, $sourceSystem,
                $occurredAt, $correlationId, $afterLedgerHook, $reversalOfEventId
            ) {
                $now = now()->utc();

                $event = CustodyEvent::create([
                    'tenant_id'            => $tenantId,
                    'event_uuid'           => (string) Str::uuid(),
                    'event_type'           => $eventType,
                    'surgery_id'           => $surgeryId,
                    'from_location_id'     => $fromLocation->id,
                    'to_location_id'       => $toLocation->id,
                    'occurred_at'          => ($occurredAt ?? $now)->utc(),
                    'recorded_at'          => $now,
                    'actor_user_id'        => auth()->id(),
                    'source_system'        => $sourceSystem,
                    'reason'               => $reason,
                    'correlation_id'       => $correlationId,
                    'reversal_of_event_id' => $reversalOfEventId,
                    'metadata'             => [
                        'from_state' => $fromState,
                        'to_state'   => $toState,
                    ],
                ]);

                foreach ($normalizedLines as $line) {
                    MovementLine::create([
                        'tenant_id'           => $tenantId,
                        'custody_event_id'    => $event->id,
                        'product_template_id' => $line['product_template_id'],
                        'device_lot_id'       => $line['device_lot_id'],
                        'serialized_unit_id'  => $line['serialized_unit_id'],
                        'quantity'            => $line['quantity'],
                        'uom'                 => $line['uom'],
                        'disposition'         => $line['disposition'] ?? null,
                    ]);

                    if ($afterLedgerHook !== null) {
                        $afterLedgerHook($event, $line);
                    }

                    $fromKey = BalanceProjection::makeBucketKey(
                        $tenantId, $line['product_template_id'], $line['device_lot_id'], $line['serialized_unit_id'], $fromLocation->id, $fromState
                    );
                    $toKey = BalanceProjection::makeBucketKey(
                        $tenantId, $line['product_template_id'], $line['device_lot_id'], $line['serialized_unit_id'], $toLocation->id, $toState
                    );

                    // Lock both buckets in deterministic lexicographical order
                    $keys = [$fromKey, $toKey];
                    sort($keys);
                    BalanceProjection::withoutGlobalScope('tenant')
                        ->whereIn('bucket_key', $keys)
                        ->orderBy('bucket_key')
                        ->lockForUpdate()
                        ->get();

                    $this->adjustBucket(
                        tenantId: $tenantId,
                        productId: $line['product_template_id'],
                        lotId: $line['device_lot_id'],
                        serialId: $line['serialized_unit_id'],
                        locationId: $fromLocation->id,
                        custodyState: $fromState,
                        delta: -((float) $line['quantity'])
                    );

                    $this->adjustBucket(
                        tenantId: $tenantId,
                        productId: $line['product_template_id'],
                        lotId: $line['device_lot_id'],
                        serialId: $line['serialized_unit_id'],
                        locationId: $toLocation->id,
                        custodyState: $toState,
                        delta: (float) $line['quantity']
                    );
                }

                return $event->load('lines');
            }
        );
    }

    /**
     * Reconstructs all bucket balances from append-only custody_events + movement_lines
     * and compares against balance_projections (AT-04 integrity check).
     *
     * @return array{consistent:bool, reconstructed:array<string,string>, projected:array<string,string>, diffs:array<string,array{reconstructed:string,projected:string}>}
     */
    public function reconstructBalances(int $tenantId): array
    {
        $reconstructed = [];

        $events = CustodyEvent::withoutGlobalScope('tenant')
            ->with('lines')
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->get();

        foreach ($events as $event) {
            $meta      = $event->metadata ?? [];
            $fromState = $meta['from_state'] ?? null;
            $toState   = $meta['to_state'] ?? 'available';

            foreach ($event->lines as $line) {
                $qty = (float) $line->quantity;

                if ($event->from_location_id && $fromState) {
                    $fromKey = BalanceProjection::makeBucketKey(
                        $tenantId, $line->product_template_id, $line->device_lot_id, $line->serialized_unit_id, $event->from_location_id, $fromState
                    );
                    $reconstructed[$fromKey] = ($reconstructed[$fromKey] ?? 0.0) - $qty;
                }

                if ($event->to_location_id && $toState) {
                    $toKey = BalanceProjection::makeBucketKey(
                        $tenantId, $line->product_template_id, $line->device_lot_id, $line->serialized_unit_id, $event->to_location_id, $toState
                    );
                    $reconstructed[$toKey] = ($reconstructed[$toKey] ?? 0.0) + $qty;
                }
            }
        }

        $projected = [];
        $rows = BalanceProjection::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->get();

        foreach ($rows as $row) {
            $projected[$row->bucket_key] = number_format((float) $row->quantity, 4, '.', '');
        }

        $reconstructedFmt = [];
        foreach ($reconstructed as $k => $v) {
            $reconstructedFmt[$k] = number_format($v, 4, '.', '');
        }

        $allKeys = array_unique(array_merge(array_keys($reconstructedFmt), array_keys($projected)));
        $diffs = [];

        foreach ($allKeys as $k) {
            $r = $reconstructedFmt[$k] ?? '0.0000';
            $p = $projected[$k] ?? '0.0000';
            if ($r !== $p) {
                $diffs[$k] = ['reconstructed' => $r, 'projected' => $p];
            }
        }

        return [
            'consistent'    => empty($diffs),
            'reconstructed' => $reconstructedFmt,
            'projected'     => $projected,
            'diffs'         => $diffs,
        ];
    }

    private function executeIdempotent(
        int $tenantId,
        string $operation,
        ?string $idempotencyKey,
        array $requestPayload,
        callable $callback
    ): CustodyEvent {
        $requestHash = hash('sha256', json_encode($requestPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = IdempotencyRecord::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('operation', $operation)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                if ($existing->request_hash !== $requestHash) {
                    throw new IdempotencyConflictException(
                        "Conflito de idempotência: a chave '{$idempotencyKey}' já foi usada com conteúdo distinto."
                    );
                }

                if ($existing->status === 'completed' && $existing->result_ref) {
                    return CustodyEvent::withoutGlobalScope('tenant')
                        ->with('lines')
                        ->findOrFail((int) $existing->result_ref);
                }
            }
        }

        return DB::transaction(function () use ($tenantId, $operation, $idempotencyKey, $requestHash, $callback) {
            $record = null;
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $record = IdempotencyRecord::create([
                    'tenant_id'       => $tenantId,
                    'operation'       => $operation,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash'    => $requestHash,
                    'status'          => 'processing',
                ]);
            }

            /** @var CustodyEvent $event */
            $event = $callback();

            if ($record) {
                $record->update([
                    'status'           => 'completed',
                    'result_ref'       => (string) $event->id,
                    'response_payload' => ['event_id' => $event->id, 'event_uuid' => $event->event_uuid],
                ]);
            }

            return $event;
        });
    }

    private function adjustBucket(
        int $tenantId,
        int $productId,
        ?int $lotId,
        ?int $serialId,
        int $locationId,
        string $custodyState,
        float $delta
    ): BalanceProjection {
        $bucketKey = BalanceProjection::makeBucketKey($tenantId, $productId, $lotId, $serialId, $locationId, $custodyState);

        $projection = BalanceProjection::withoutGlobalScope('tenant')
            ->where('bucket_key', $bucketKey)
            ->lockForUpdate()
            ->first();

        if (!$projection) {
            if ($delta < 0) {
                throw new DomainException('Saldo insuficiente no bucket de origem para realizar a movimentação.');
            }

            return BalanceProjection::create([
                'tenant_id'           => $tenantId,
                'bucket_key'          => $bucketKey,
                'product_template_id' => $productId,
                'device_lot_id'       => $lotId,
                'serialized_unit_id'  => $serialId,
                'location_id'         => $locationId,
                'custody_state'       => $custodyState,
                'quantity'            => number_format($delta, 4, '.', ''),
                'version'             => 1,
            ]);
        }

        $newQty = round((float) $projection->quantity + $delta, 4);
        if ($newQty < 0) {
            throw new DomainException(sprintf(
                'Saldo insuficiente no bucket "%s": disponível %s, solicitado %s.',
                $bucketKey,
                number_format((float) $projection->quantity, 4, '.', ''),
                number_format(abs($delta), 4, '.', '')
            ));
        }

        $projection->update([
            'quantity' => number_format($newQty, 4, '.', ''),
            'version'  => $projection->version + 1,
        ]);

        return $projection;
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @return array<int, array{product_template_id:int, device_lot_id:?int, serialized_unit_id:?int, quantity:string, uom:string, disposition:?string}>
     */
    private function validateAndNormalizeLines(array $lines, int $tenantId, bool $enforceLotNotBlocked, ?Carbon $occurredAt): array
    {
        if (empty($lines)) {
            throw new DomainException('A movimentação deve conter ao menos uma linha.');
        }

        $normalized = [];
        foreach ($lines as $line) {
            $qty = (float) ($line['quantity'] ?? 0);
            if ($qty <= 0) {
                throw new DomainException('A quantidade de cada linha deve ser estritamente positiva (BR-002).');
            }

            $serialId = isset($line['serialized_unit_id']) ? (int) $line['serialized_unit_id'] : null;
            if ($serialId !== null && abs($qty - 1.0) > 0.00001) {
                throw new DomainException('Unidade serializada deve possuir quantidade exatamente igual a 1 (BR-002).');
            }

            $lotId = isset($line['device_lot_id']) ? (int) $line['device_lot_id'] : null;
            if ($lotId !== null) {
                $lot = DeviceLot::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->find($lotId);
                if (!$lot) {
                    throw new DomainException('Lote não encontrado no escopo do tenant autenticado.');
                }
                if ($enforceLotNotBlocked && $lot->isBlockedForDispatch($occurredAt)) {
                    throw new DomainException("Lote '{$lot->lot_code}' está bloqueado, em quarentena ou vencido e não pode ser movimentado no fluxo normal (BR-005).");
                }
            }

            if ($serialId !== null) {
                $unit = SerializedUnit::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->find($serialId);
                if (!$unit) {
                    throw new DomainException('Unidade serializada não encontrada no escopo do tenant autenticado.');
                }
            }

            $normalized[] = [
                'product_template_id' => (int) $line['product_template_id'],
                'device_lot_id'       => $lotId,
                'serialized_unit_id'  => $serialId,
                'quantity'            => number_format($qty, 4, '.', ''),
                'uom'                 => (string) ($line['uom'] ?? 'EA'),
                'disposition'         => $line['disposition'] ?? null,
            ];
        }

        return $normalized;
    }

    private function resolveTenantId(): int
    {
        if (auth()->hasUser() && auth()->user()->tenant_id !== null) {
            return (int) auth()->user()->tenant_id;
        }

        return Tenant::ensureDefault()->id;
    }

    private function assertLocationBelongsToTenant(Location $location, int $tenantId): void
    {
        if ((int) $location->tenant_id !== $tenantId) {
            throw new DomainException('Local de custódia fora do escopo do tenant autenticado (BR-001).');
        }
    }
}
