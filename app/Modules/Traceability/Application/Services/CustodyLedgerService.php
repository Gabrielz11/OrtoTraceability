<?php

namespace App\Modules\Traceability\Application\Services;

use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Domain\Exceptions\IdempotencyConflictException;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\IdempotencyRecord;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\MovementLine;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use Closure;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Transactional append-only custody ledger & balance projection service (P0-03).
 * Enforces BR-001, BR-002, BR-003, BR-004, BR-005, BR-017.
 */
class CustodyLedgerService
{
    private const ATTEMPTS = 3;

    private ?int $tenantId = null;

    /** Instância para uso sem usuário autenticado (linha de comando). Com usuário, só o próprio tenant é aceito. */
    public function forTenant(int $tenantId): static
    {
        if (auth()->hasUser() && (int) auth()->user()->tenant_id !== $tenantId) {
            throw new LogicException('O ledger não pode operar em outro tenant.');
        }

        $ledger = clone $this;
        $ledger->tenantId = $tenantId;

        return $ledger;
    }

    /**
     * Operação composta: o que o callback grava junto com os eventos também acontece uma única vez por chave.
     *
     * @param array<string, mixed> $requestPayload conteúdo do pedido, comparado quando a chave se repete
     * @param Closure(): array<int, CustodyEvent> $callback
     * @return array<int, CustodyEvent>
     */
    public function once(string $operation, ?string $idempotencyKey, array $requestPayload, Closure $callback): array
    {
        return $this->runOnce($this->resolveTenantId(), $operation, $idempotencyKey, $requestPayload, $callback);
    }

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
        $normalizedLines = $this->normalizeLines($lines);

        $requestPayload = [
            'to_location_id' => $toLocation->id,
            'to_state'       => $toState,
            'lines'          => $normalizedLines,
            'reason'         => $reason,
            'source_system'  => $sourceSystem,
        ];

        return $this->runOnce($tenantId, 'custody.receipt', $idempotencyKey, $requestPayload, fn () => $this->move($tenantId, [[
            'eventType'     => 'receipt',
            'surgeryId'     => null,
            'from'          => null,
            'fromState'     => null,
            'to'            => $toLocation,
            'toState'       => $toState,
            'lines'         => $normalizedLines,
            'reason'        => $reason,
            'sourceSystem'  => $sourceSystem,
            'occurredAt'    => $occurredAt,
            'correlationId' => $correlationId,
            'enforceLot'    => false,
        ]]))[0];
    }

    /**
     * Atomic transfer between two buckets (fromLocation/fromState -> toLocation/toState).
     * Acquires all row locks in a fixed order to prevent deadlocks and negative balances (BR-004).
     * O destino só é nulo no estorno de uma entrada: o material deixa de constar no estoque.
     *
     * @param array<int, array{product_template_id:int, device_lot_id?:?int, serialized_unit_id?:?int, quantity:string|int|float, uom?:string, disposition?:?string}> $lines
     */
    public function transfer(
        Location $fromLocation,
        string $fromState,
        ?Location $toLocation,
        ?string $toState,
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
        ?int $reversalOfEventId = null,
        ?string $refuseIfCancelled = null
    ): CustodyEvent {
        $tenantId = $this->resolveTenantId();
        $this->assertLocationBelongsToTenant($fromLocation, $tenantId);
        if ($toLocation !== null) {
            $this->assertLocationBelongsToTenant($toLocation, $tenantId);
        } elseif ($reversalOfEventId === null) {
            throw new DomainException('A movimentação exige um local de destino.');
        }
        $normalizedLines = $this->normalizeLines($lines);

        $requestPayload = $this->transferPayload(
            $eventType, $surgeryId, $fromLocation, $fromState, $toLocation, $toState, $normalizedLines, $reason, $reversalOfEventId
        );

        return $this->runOnce($tenantId, 'custody.' . $eventType, $idempotencyKey, $requestPayload, fn () => $this->move($tenantId, [[
            'eventType'         => $eventType,
            'surgeryId'         => $surgeryId,
            'from'              => $fromLocation,
            'fromState'         => $fromState,
            'to'                => $toLocation,
            'toState'           => $toState,
            'lines'             => $normalizedLines,
            'reason'            => $reason,
            'sourceSystem'      => $sourceSystem,
            'occurredAt'        => $occurredAt,
            'correlationId'     => $correlationId,
            'enforceLot'        => $enforceLotNotBlocked,
            'hook'              => $afterLedgerHook,
            'reversalOf'        => $reversalOfEventId,
            'refuseIfCancelled' => $refuseIfCancelled,
        ]]))[0];
    }

    /**
     * Registra usados e descartados de um caso em um só pedido: até dois eventos na mesma transação,
     * com as chaves "{key}:consume" e "{key}:discard", além do registro do pedido inteiro.
     *
     * @param array<int, array<string, mixed>> $used
     * @param array<int, array<string, mixed>> $discarded
     * @return array<int, CustodyEvent> consumo antes do descarte
     */
    public function recordOutcome(
        Location $location,
        int $surgeryId,
        array $used,
        array $discarded,
        ?string $idempotencyKey = null,
        ?string $reason = null,
        ?Carbon $occurredAt = null,
        ?string $refuseIfCancelled = null
    ): array {
        $tenantId = $this->resolveTenantId();
        $this->assertLocationBelongsToTenant($location, $tenantId);

        // Sobra espaço para o sufixo das chaves derivadas na coluna de 128 caracteres.
        if ($idempotencyKey !== null && strlen($idempotencyKey) > 120) {
            throw new DomainException('A chave de idempotência deve ter no máximo 120 caracteres.');
        }

        $moves = [];
        foreach (['consume' => [$used, 'consumed'], 'discard' => [$discarded, 'discarded']] as $eventType => [$lines, $toState]) {
            if ($lines === []) {
                continue;
            }

            $moves[] = [
                'eventType'         => $eventType,
                'surgeryId'         => $surgeryId,
                'from'              => $location,
                'fromState'         => 'case_custody',
                'to'                => $location,
                'toState'           => $toState,
                'lines'             => $this->normalizeLines($lines),
                'reason'            => $reason,
                'sourceSystem'      => 'manual',
                'occurredAt'        => $occurredAt,
                'correlationId'     => null,
                'enforceLot'        => true,
                'refuseIfCancelled' => $refuseIfCancelled,
            ];
        }

        if ($moves === []) {
            throw new DomainException('A movimentação deve conter ao menos uma linha.');
        }

        $requestPayload = [
            'surgery_id'  => $surgeryId,
            'location_id' => $location->id,
            'lines'       => array_merge(...array_column($moves, 'lines')),
            'reason'      => $reason,
        ];

        return $this->runOnce($tenantId, 'custody.outcome', $idempotencyKey, $requestPayload, function () use ($tenantId, $moves, $idempotencyKey) {
            $records = [];
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                foreach ($moves as $i => $move) {
                    $key = "{$idempotencyKey}:{$move['eventType']}";
                    [$record, $replay] = $this->claim($tenantId, "custody.{$move['eventType']}", $key, $this->transferPayload(
                        $move['eventType'], $move['surgeryId'], $move['from'], $move['fromState'],
                        $move['to'], $move['toState'], $move['lines'], $move['reason']
                    ));
                    if ($replay !== null) {
                        throw new IdempotencyConflictException("Conflito de idempotência: a chave '{$key}' já foi usada em outra operação.");
                    }
                    $records[$i] = $record;
                }
            }

            $events = $this->move($tenantId, $moves);

            foreach ($records as $i => $record) {
                $this->complete($record, [$events[$i]]);
            }

            return $events;
        });
    }

    /**
     * Reconstructs all bucket balances from append-only custody_events + movement_lines
     * and compares against balance_projections (AT-04 integrity check).
     *
     * @return array{consistent:bool, reconstructed:array<string,string>, projected:array<string,string>, diffs:array<string,array{reconstructed:string,projected:string}>}
     */
    public function reconstructBalances(int $tenantId): array
    {
        $projected = [];
        $rows = BalanceProjection::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->get();

        foreach ($rows as $row) {
            $projected[$row->bucket_key] = number_format((float) $row->quantity, 4, '.', '');
        }

        $reconstructedFmt = [];
        foreach (app(ProjectionRebuilder::class)->fold($tenantId) as $k => $bucket) {
            $reconstructedFmt[$k] = number_format($bucket['quantity'], 4, '.', '');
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

    private function transferPayload(
        string $eventType,
        ?int $surgeryId,
        Location $from,
        string $fromState,
        ?Location $to,
        ?string $toState,
        array $lines,
        ?string $reason,
        ?int $reversalOfEventId = null
    ): array {
        $payload = [
            'event_type'       => $eventType,
            'surgery_id'       => $surgeryId,
            'from_location_id' => $from->id,
            'from_state'       => $fromState,
            'to_location_id'   => $to?->id,
            'to_state'         => $toState,
            'lines'            => $lines,
            'reason'           => $reason,
        ];
        // Sem isto, a mesma chave em dois eventos iguais devolveria a reversão do outro.
        if ($reversalOfEventId !== null) {
            $payload['reversal_of_event_id'] = $reversalOfEventId;
        }

        return $payload;
    }

    /**
     * Executa a operação uma única vez por chave, em uma transação.
     *
     * O registro de idempotência é o primeiro dado gravado, antes de qualquer validação que dependa do banco:
     * repetir a chave devolve o evento original mesmo que o lote, a série ou a cirurgia tenham mudado.
     * Se a operação falhar, o registro é desfeito junto e a mesma chave pode ser usada de novo.
     *
     * As 3 tentativas em caso de deadlock só valem quando esta é a transação mais externa. Chamado dentro
     * de outra transação, o deadlock sobe para quem a abriu, que precisa repetir o bloco inteiro.
     *
     * @param Closure(): array<int, CustodyEvent> $callback
     * @return array<int, CustodyEvent>
     */
    private function runOnce(int $tenantId, string $operation, ?string $idempotencyKey, array $requestPayload, Closure $callback): array
    {
        return DB::transaction(function () use ($tenantId, $operation, $idempotencyKey, $requestPayload, $callback) {
            // Primeiro lock de todos: a reconstrução de saldos usa o lock exclusivo desta linha.
            Tenant::whereKey($tenantId)->sharedLock()->first();

            if ($idempotencyKey === null || $idempotencyKey === '') {
                return $callback();
            }

            [$record, $replay] = $this->claim($tenantId, $operation, $idempotencyKey, $requestPayload);
            if ($replay !== null) {
                return $replay;
            }

            $events = $callback();
            $this->complete($record, $events);

            return $events;
        }, self::ATTEMPTS);
    }

    /**
     * Reserva a chave. Se ela já existe, devolve os eventos da execução original.
     *
     * @return array{0:?IdempotencyRecord, 1:?array<int, CustodyEvent>}
     */
    private function claim(int $tenantId, string $operation, string $idempotencyKey, array $requestPayload): array
    {
        $requestHash = hash('sha256', json_encode($requestPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        try {
            return [IdempotencyRecord::create([
                'tenant_id'       => $tenantId,
                'operation'       => $operation,
                'idempotency_key' => $idempotencyKey,
                'request_hash'    => $requestHash,
                'status'          => 'processing',
            ]), null];
        } catch (UniqueConstraintViolationException) {
            // Leitura bloqueante: enxerga o que já foi confirmado mesmo com um snapshot anterior aberto.
            $existing = IdempotencyRecord::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('operation', $operation)
                ->where('idempotency_key', $idempotencyKey)
                ->sharedLock()
                ->firstOrFail();

            if ($existing->request_hash !== $requestHash) {
                throw new IdempotencyConflictException(
                    "Conflito de idempotência: a chave '{$idempotencyKey}' já foi usada com conteúdo distinto."
                );
            }

            if ($existing->status !== 'completed') {
                throw new DomainException("A operação da chave '{$idempotencyKey}' ainda não foi concluída.");
            }

            $ids = $existing->response_payload['event_ids'] ?? [(int) $existing->result_ref];

            return [null, CustodyEvent::withoutGlobalScope('tenant')
                ->with(['lines' => fn ($query) => $query->withoutGlobalScope('tenant')->sharedLock()])
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->sharedLock()
                ->get()
                ->all()];
        }
    }

    /** @param array<int, CustodyEvent> $events */
    private function complete(IdempotencyRecord $record, array $events): void
    {
        $record->update([
            'status'           => 'completed',
            'result_ref'       => (string) $events[0]->id,
            'response_payload' => [
                'event_id'   => $events[0]->id,
                'event_uuid' => $events[0]->event_uuid,
                'event_ids'  => array_map(fn (CustodyEvent $event) => $event->id, $events),
            ],
        ]);
    }

    /**
     * Valida e grava um ou mais movimentos. Os locks seguem sempre a mesma ordem, para todos os movimentos juntos:
     * evento original (reversão), cirurgia, lotes, séries e saldos (por bucket_key).
     *
     * @param array<int, array<string, mixed>> $moves
     * @return array<int, CustodyEvent>
     */
    private function move(int $tenantId, array $moves): array
    {
        $this->lockReversedEvents($moves);
        $this->lockSurgeries($tenantId, $moves);
        $lots = $this->lockLots($tenantId, $moves);
        $units = $this->lockSerials($tenantId, $moves);

        foreach ($moves as $move) {
            $this->assertSurgeryForCaseStates($move['surgeryId'], ...array_filter([$move['fromState'], $move['toState']]));
        }

        $balances = $this->lockBalances($tenantId, $moves);
        $this->refuseRepeatedEntry($tenantId, $moves, $units);

        return array_map(fn (array $move) => $this->write($tenantId, $move, $balances, $lots, $units), $moves);
    }

    /**
     * Uma série com saldo em qualquer estado, inclusive consumida, já entrou. O estorno da entrada zera o saldo.
     * Vem depois de lockBalances: com os saldos da série já criados, a leitura não trava a entrada de outras.
     */
    private function refuseRepeatedEntry(int $tenantId, array $moves, Collection $units): void
    {
        $entries = array_filter($moves, fn (array $move) => $move['from'] === null);
        $ids = array_filter(array_merge(...array_map(fn (array $move) => array_column($move['lines'], 'serialized_unit_id'), array_values($entries))));

        if ($ids === []) {
            return;
        }
        if (count($ids) !== count(array_unique($ids))) {
            throw new DomainException('A mesma série aparece mais de uma vez na entrada.');
        }

        $held = BalanceProjection::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereIn('serialized_unit_id', $ids)
            ->where('quantity', '>', 0)
            ->sharedLock()
            ->first();

        if ($held) {
            throw new DomainException("A série '{$units->get($held->serialized_unit_id)->serial_number}' já deu entrada e não pode ser recebida de novo.");
        }
    }

    private function lockReversedEvents(array $moves): void
    {
        foreach ($moves as $move) {
            if (empty($move['reversalOf'])) {
                continue;
            }

            CustodyEvent::withoutGlobalScope('tenant')->whereKey($move['reversalOf'])->lockForUpdate()->firstOrFail();

            if (CustodyEvent::withoutGlobalScope('tenant')->where('reversal_of_event_id', $move['reversalOf'])->sharedLock()->exists()) {
                throw new DomainException('Este evento de custódia já possui uma reversão compensatória registrada.');
            }
        }
    }

    private function lockSurgeries(int $tenantId, array $moves): void
    {
        foreach ($moves as $move) {
            if ($move['surgeryId'] === null) {
                continue;
            }

            // Cirurgias excluídas antes desta fase ainda precisam receber a devolução do material.
            $surgery = Surgery::withTrashed()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->whereKey($move['surgeryId'])
                ->sharedLock()
                ->first();

            if (!$surgery) {
                throw new DomainException('Cirurgia não encontrada no escopo do tenant autenticado.');
            }

            $refusal = $move['refuseIfCancelled'] ?? null;
            if ($refusal !== null && ($surgery->status === 'cancelada' || $surgery->trashed())) {
                throw new DomainException($refusal);
            }
        }
    }

    /**
     * Regra para lote vencido, bloqueado ou em quarentena: consumo e descarte exigem justificativa; depois da
     * inspeção ele só vai para a quarentena; a expedição é recusada; receber, devolver e compensar são livres.
     */
    private function lotRule(array $move): string
    {
        return match (true) {
            in_array($move['toState'], ['consumed', 'discarded'], true)              => 'justify',
            $move['fromState'] === 'return_inspection' && $move['toState'] === 'available' => 'quarantine_only',
            $move['enforceLot']                                                      => 'block',
            default                                                                  => 'allow',
        };
    }

    private function lockLots(int $tenantId, array $moves): Collection
    {
        $lots = DeviceLot::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $this->lineIds($moves, 'device_lot_id'))
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->keyBy('id');

        foreach ($moves as $move) {
            foreach ($move['lines'] as $line) {
                if ($line['device_lot_id'] === null) {
                    continue;
                }

                $lot = $lots->get($line['device_lot_id']);
                if (!$lot) {
                    throw new DomainException('Lote não encontrado no escopo do tenant autenticado.');
                }
                if ((int) $lot->product_template_id !== $line['product_template_id']) {
                    throw new DomainException("O lote '{$lot->lot_code}' não pertence ao produto informado.");
                }
                $rule = $this->lotRule($move);
                if ($rule === 'allow' || !$lot->isBlockedForDispatch($move['occurredAt'])) {
                    continue;
                }

                $blocked = "Lote '{$lot->lot_code}' está bloqueado, em quarentena ou vencido";
                if ($rule === 'block') {
                    throw new DomainException("{$blocked} e não pode ser movimentado no fluxo normal (BR-005).");
                }
                if ($rule === 'quarantine_only') {
                    throw new DomainException("{$blocked}: após a inspeção, só pode ir para a quarentena.");
                }
                if (empty($line['justification'])) {
                    throw new DomainException("{$blocked}: informe a justificativa do uso ou descarte.");
                }
            }
        }

        return $lots;
    }

    /** Situação de cada lote no momento do consumo ou descarte; o cadastro pode mudar depois. */
    private function lotSnapshot(array $move, Collection $lots): array
    {
        $snapshot = [];
        foreach ($move['lines'] as $line) {
            $lot = $line['device_lot_id'] !== null ? $lots->get($line['device_lot_id']) : null;
            if ($lot === null) {
                continue;
            }

            $snapshot[] = [
                'device_lot_id'      => $lot->id,
                'serialized_unit_id' => $line['serialized_unit_id'],
                'quantity'           => $line['quantity'],
                'lot_status'         => $lot->status,
                'lot_expiry_date'    => $lot->expiry_date?->toDateString(),
                'lot_expired'        => $lot->isExpiredAt($move['occurredAt']),
            ];
        }

        return $snapshot;
    }

    private function lockSerials(int $tenantId, array $moves): Collection
    {
        $units = SerializedUnit::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $this->lineIds($moves, 'serialized_unit_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($moves as $move) {
            foreach ($move['lines'] as $line) {
                if ($line['serialized_unit_id'] === null) {
                    continue;
                }

                $unit = $units->get($line['serialized_unit_id']);
                if (!$unit) {
                    throw new DomainException('Unidade serializada não encontrada no escopo do tenant autenticado.');
                }
                if ((int) $unit->product_template_id !== $line['product_template_id']) {
                    throw new DomainException("A série '{$unit->serial_number}' não pertence ao produto informado.");
                }
                if ((int) $unit->device_lot_id !== $line['device_lot_id']) {
                    throw new DomainException("A série '{$unit->serial_number}' não pertence ao lote informado.");
                }
                if (in_array($move['eventType'], ['consume', 'discard'], true) && in_array($unit->status, ['consumed', 'discarded'], true)) {
                    throw new DomainException("Unidade serializada '{$unit->serial_number}' já foi consumida/descartada e não pode ser usada novamente (BR-008).");
                }
            }
        }

        return $units;
    }

    /** @return array<int, int> */
    private function lineIds(array $moves, string $column): array
    {
        $ids = [];
        foreach ($moves as $move) {
            foreach ($move['lines'] as $line) {
                if ($line[$column] !== null) {
                    $ids[$line[$column]] = $line[$column];
                }
            }
        }
        sort($ids);

        return $ids;
    }

    /** Colunas que identificam o saldo de um lado (origem ou destino) de uma linha. */
    private function bucketOf(int $tenantId, array $move, array $line, Location $location, string $state): array
    {
        $surgeryId = in_array($state, BalanceProjection::CASE_SCOPED_STATES, true) ? $move['surgeryId'] : null;

        return [
            'bucket_key' => BalanceProjection::makeBucketKey(
                $tenantId, $line['product_template_id'], $line['device_lot_id'], $line['serialized_unit_id'], $location->id, $state, $surgeryId
            ),
            'tenant_id'           => $tenantId,
            'product_template_id' => $line['product_template_id'],
            'device_lot_id'       => $line['device_lot_id'],
            'serialized_unit_id'  => $line['serialized_unit_id'],
            'location_id'         => $location->id,
            'custody_state'       => $state,
            'surgery_id'          => $surgeryId,
        ];
    }

    /**
     * Trava de uma vez todos os saldos envolvidos, em ordem de bucket_key.
     *
     * @return array<string, BalanceProjection>
     */
    private function lockBalances(int $tenantId, array $moves): array
    {
        $buckets = [];
        foreach ($moves as $move) {
            foreach ($move['lines'] as $line) {
                foreach ([[$move['from'], $move['fromState']], [$move['to'], $move['toState']]] as [$location, $state]) {
                    if ($location === null) {
                        continue;
                    }
                    $bucket = $this->bucketOf($tenantId, $move, $line, $location, $state);
                    $buckets[$bucket['bucket_key']] = $bucket;
                }
            }
        }
        ksort($buckets, SORT_STRING);

        $locked = [];
        $now = now();
        foreach ($buckets as $key => $bucket) {
            // Garante a linha para haver o que travar. Em uma linha existente, só a própria chave é regravada.
            DB::table('balance_projections')->upsert(
                [$bucket + ['quantity' => '0.0000', 'version' => 1, 'created_at' => $now, 'updated_at' => $now]],
                ['bucket_key'],
                ['bucket_key']
            );

            $locked[$key] = BalanceProjection::withoutGlobalScope('tenant')
                ->where('bucket_key', $key)
                ->lockForUpdate()
                ->firstOrFail();
        }

        return $locked;
    }

    /** @param array<string, BalanceProjection> $balances */
    private function write(int $tenantId, array $move, array $balances, Collection $lots, Collection $units): CustodyEvent
    {
        $now = now()->utc();
        $metadata = array_filter(['from_state' => $move['fromState'], 'to_state' => $move['toState']]);
        if ($this->lotRule($move) === 'justify') {
            $metadata['lines'] = $this->lotSnapshot($move, $lots);
        }

        $event = CustodyEvent::create([
            'tenant_id'            => $tenantId,
            'event_uuid'           => (string) Str::uuid(),
            'event_type'           => $move['eventType'],
            'surgery_id'           => $move['surgeryId'],
            'from_location_id'     => $move['from']?->id,
            'to_location_id'       => $move['to']?->id,
            'occurred_at'          => ($move['occurredAt']?->copy() ?? $now->copy())->utc(),
            'recorded_at'          => $now,
            'actor_user_id'        => auth()->id(),
            'source_system'        => $move['sourceSystem'],
            'reason'               => $move['reason'],
            'correlation_id'       => $move['correlationId'],
            'reversal_of_event_id' => $move['reversalOf'] ?? null,
            'metadata'             => $metadata,
        ]);

        foreach ($move['lines'] as $line) {
            MovementLine::create([
                'tenant_id'           => $tenantId,
                'custody_event_id'    => $event->id,
                'product_template_id' => $line['product_template_id'],
                'device_lot_id'       => $line['device_lot_id'],
                'serialized_unit_id'  => $line['serialized_unit_id'],
                'quantity'            => $line['quantity'],
                'uom'                 => $line['uom'],
                'disposition'         => $line['disposition'],
                'justification'       => $line['justification'] ?? null,
            ]);

            if (!empty($move['hook'])) {
                $move['hook']($event, $line);
            }

            foreach ([[$move['from'], $move['fromState'], -1], [$move['to'], $move['toState'], 1]] as [$location, $state, $sign]) {
                if ($location !== null) {
                    $key = $this->bucketOf($tenantId, $move, $line, $location, $state)['bucket_key'];
                    $this->addToBalance($balances[$key], $sign * (float) $line['quantity']);
                }
            }

            // Na mesma transação do movimento, inclusive no replay, que não repete este trecho.
            // Sem destino (entrada estornada), a série não está em nenhum estado e mantém o status de cadastro.
            if ($line['serialized_unit_id'] !== null && $move['toState'] !== null) {
                $units->get($line['serialized_unit_id'])->update(['status' => SerializedUnit::statusFor($move['toState'])]);
            }
        }

        return $event->load('lines');
    }

    private function addToBalance(BalanceProjection $balance, float $delta): void
    {
        $newQty = round((float) $balance->quantity + $delta, 4);
        if ($newQty < 0) {
            throw new DomainException(sprintf(
                'Saldo insuficiente no bucket "%s": disponível %s, solicitado %s.',
                $balance->bucket_key,
                number_format((float) $balance->quantity, 4, '.', ''),
                number_format(abs($delta), 4, '.', '')
            ));
        }

        $balance->update([
            'quantity' => number_format($newQty, 4, '.', ''),
            'version'  => $balance->version + 1,
        ]);
    }

    /**
     * Confere e padroniza só o que o cliente enviou, sem consultar o banco: é o conteúdo do request_hash.
     *
     * @param array<int, array<string, mixed>> $lines
     * @return array<int, array{product_template_id:int, device_lot_id:?int, serialized_unit_id:?int, quantity:string, uom:string, disposition:?string}>
     */
    private function normalizeLines(array $lines): array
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

            $entry = [
                'product_template_id' => (int) $line['product_template_id'],
                'device_lot_id'       => isset($line['device_lot_id']) ? (int) $line['device_lot_id'] : null,
                'serialized_unit_id'  => $serialId,
                'quantity'            => number_format($qty, 4, '.', ''),
                'uom'                 => (string) ($line['uom'] ?? 'EA'),
                'disposition'         => $line['disposition'] ?? null,
            ];

            // Só entra quando preenchida, para não mudar o hash de chaves gravadas sem ela.
            $justification = trim((string) ($line['justification'] ?? ''));
            if ($justification !== '') {
                $entry['justification'] = $justification;
            }

            $normalized[] = $entry;
        }

        return $normalized;
    }

    private function assertSurgeryForCaseStates(?int $surgeryId, string ...$states): void
    {
        if ($surgeryId === null && array_intersect($states, BalanceProjection::CASE_SCOPED_STATES)) {
            throw new DomainException('Movimentações em trânsito, custódia, inspeção, consumo ou descarte exigem a cirurgia (D4).');
        }
    }

    private function resolveTenantId(): int
    {
        if (auth()->hasUser() && auth()->user()->tenant_id !== null) {
            return (int) auth()->user()->tenant_id;
        }

        return $this->tenantId ?? Tenant::ensureDefault()->id;
    }

    private function assertLocationBelongsToTenant(Location $location, int $tenantId): void
    {
        if ((int) $location->tenant_id !== $tenantId) {
            throw new DomainException('Local de custódia fora do escopo do tenant autenticado (BR-001).');
        }
    }
}
