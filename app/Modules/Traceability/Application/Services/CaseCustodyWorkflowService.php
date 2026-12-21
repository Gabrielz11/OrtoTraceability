<?php

namespace App\Modules\Traceability\Application\Services;

use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * End-to-end case custody workflow over CustodyLedgerService (P0-05 & P0-06).
 * Enforces BR-005, BR-006, BR-007, BR-008, BR-009, BR-010, BR-012, BR-015.
 */
class CaseCustodyWorkflowService
{
    public function __construct(
        private readonly CustodyLedgerService $ledger,
    ) {}

    /**
     * P0-05: Expede material do warehouse (available) para trânsito (in_transit).
     */
    public function dispatchToCase(
        Surgery $surgery,
        Location $warehouse,
        Location $transit,
        array $lines,
        ?string $idempotencyKey = null,
        ?string $reason = 'Expedição para caso cirúrgico',
        ?Carbon $occurredAt = null
    ): CustodyEvent {
        if ($surgery->status === 'cancelada') {
            throw new DomainException('Não é possível expedir materiais para uma cirurgia cancelada.');
        }

        return $this->ledger->transfer(
            fromLocation: $warehouse,
            fromState: 'available',
            toLocation: $transit,
            toState: 'in_transit',
            lines: $lines,
            eventType: 'dispatch',
            surgeryId: $surgery->id,
            idempotencyKey: $idempotencyKey,
            reason: $reason,
            occurredAt: $occurredAt,
            enforceLotNotBlocked: true,
        );
    }

    /**
     * P0-05: Confirma recebimento parcial ou total no hospital (in_transit -> case_custody) — AT-10, BR-006.
     */
    public function receiveAtHospital(
        Surgery $surgery,
        Location $transit,
        Location $hospitalCase,
        array $lines,
        ?string $idempotencyKey = null,
        ?string $reason = 'Recebimento confirmado no hospital',
        ?Carbon $occurredAt = null
    ): CustodyEvent {
        return $this->ledger->transfer(
            fromLocation: $transit,
            fromState: 'in_transit',
            toLocation: $hospitalCase,
            toState: 'case_custody',
            lines: $lines,
            eventType: 'receive',
            surgeryId: $surgery->id,
            idempotencyKey: $idempotencyKey,
            reason: $reason,
            occurredAt: $occurredAt,
            enforceLotNotBlocked: false,
        );
    }

    /**
     * P0-05: Registra consumo ou destinação (used -> consumed; opened_unused/discarded -> discarded).
     * Bloqueia consumo acima da custódia recebida e consumo duplicado de série (AT-12, BR-007, BR-008).
     */
    public function recordConsumption(
        Surgery $surgery,
        Location $hospitalCase,
        array $lines,
        ?string $idempotencyKey = null,
        ?string $reason = 'Consumo intraoperatório confirmado',
        ?Carbon $occurredAt = null
    ): CustodyEvent {
        if ($surgery->status === 'cancelada') {
            throw new DomainException('Não é possível registrar consumo em cirurgia cancelada.');
        }

        return DB::transaction(function () use ($surgery, $hospitalCase, $lines, $idempotencyKey, $reason, $occurredAt) {
            // Verifica duplicidade de série e determina estado destino conforme disposition
            $targetState = 'consumed';
            foreach ($lines as $line) {
                $disposition = $line['disposition'] ?? 'used';
                if (in_array($disposition, ['opened_unused', 'discarded'], true)) {
                    $targetState = 'discarded';
                }

                if (!empty($line['serialized_unit_id'])) {
                    $unit = SerializedUnit::lockForUpdate()->findOrFail($line['serialized_unit_id']);
                    if (in_array($unit->status, ['consumed', 'discarded'], true)) {
                        throw new DomainException("Unidade serializada '{$unit->serial_number}' já foi consumida/descartada e não pode ser usada novamente (BR-008).");
                    }
                }
            }

            $event = $this->ledger->transfer(
                fromLocation: $hospitalCase,
                fromState: 'case_custody',
                toLocation: $hospitalCase,
                toState: $targetState,
                lines: $lines,
                eventType: $targetState === 'discarded' ? 'discard' : 'consume',
                surgeryId: $surgery->id,
                idempotencyKey: $idempotencyKey,
                reason: $reason,
                occurredAt: $occurredAt,
                enforceLotNotBlocked: true,
            );

            foreach ($lines as $line) {
                if (!empty($line['serialized_unit_id'])) {
                    SerializedUnit::where('id', $line['serialized_unit_id'])
                        ->update(['status' => $targetState]);
                }
            }

            return $event;
        });
    }

    /**
     * P0-06: Registra devolução do hospital para o bucket de inspeção (case_custody -> return_inspection).
     * Nunca devolve direto para 'available' sem inspeção aprovada (BR-009).
     */
    public function recordReturn(
        Surgery $surgery,
        Location $hospitalCase,
        Location $returnInspection,
        array $lines,
        ?string $idempotencyKey = null,
        ?string $reason = 'Retorno de itens não consumidos para inspeção',
        ?Carbon $occurredAt = null
    ): CustodyEvent {
        return $this->ledger->transfer(
            fromLocation: $hospitalCase,
            fromState: 'case_custody',
            toLocation: $returnInspection,
            toState: 'return_inspection',
            lines: $lines,
            eventType: 'return',
            surgeryId: $surgery->id,
            idempotencyKey: $idempotencyKey,
            reason: $reason,
            occurredAt: $occurredAt,
            enforceLotNotBlocked: false,
        );
    }

    /**
     * P0-06: Inspeção de retorno — se aprovado libera para 'available'; se danificado envia para 'quarantine' (AT-13, BR-009).
     */
    public function inspectReturn(
        Surgery $surgery,
        Location $returnInspection,
        Location $targetLocation,
        array $lines,
        bool $approved,
        string $reason,
        ?string $idempotencyKey = null,
        ?Carbon $occurredAt = null
    ): CustodyEvent {
        if (trim($reason) === '') {
            throw new DomainException('Motivo/resultado da inspeção de retorno é obrigatório.');
        }

        $toState   = $approved ? 'available' : 'quarantine';
        $eventType = $approved ? 'inspect_approve' : 'inspect_quarantine';

        $event = $this->ledger->transfer(
            fromLocation: $returnInspection,
            fromState: 'return_inspection',
            toLocation: $targetLocation,
            toState: $toState,
            lines: $lines,
            eventType: $eventType,
            surgeryId: $surgery->id,
            idempotencyKey: $idempotencyKey,
            reason: $reason,
            occurredAt: $occurredAt,
            enforceLotNotBlocked: false,
        );

        if (!$approved) {
            foreach ($lines as $line) {
                if (!empty($line['serialized_unit_id'])) {
                    SerializedUnit::where('id', $line['serialized_unit_id'])
                        ->update(['status' => 'quarantined']);
                }
            }
        }

        return $event;
    }

    /**
     * P0-06: Cancelamento de cirurgia pós-despacho preserva custódia e sinaliza pendência de retorno (AT-14, BR-010).
     *
     * @return array{surgery:Surgery, has_pending_custody:bool, pending_in_transit:float, pending_in_case_custody:float}
     */
    public function cancelSurgeryPreservingCustody(Surgery $surgery, string $reason): array
    {
        if (trim($reason) === '') {
            throw new DomainException('Motivo do cancelamento da cirurgia é obrigatório.');
        }

        $surgery->update([
            'status'      => 'cancelada',
            'observacoes' => trim(($surgery->observacoes ? $surgery->observacoes . "\n" : '') . "[CANCELAMENTO] {$reason}"),
        ]);

        // Verifica se há saldo em trânsito ou sob custódia do caso relacionado aos eventos desta cirurgia
        $dispatchedEventIds = CustodyEvent::where('surgery_id', $surgery->id)
            ->whereIn('event_type', ['dispatch', 'receive'])
            ->pluck('id');

        $pendingTransit = 0.0;
        $pendingCase    = 0.0;

        if ($dispatchedEventIds->isNotEmpty()) {
            $locationIds = CustodyEvent::where('surgery_id', $surgery->id)
                ->pluck('to_location_id')
                ->filter()
                ->unique()
                ->values();

            $pendingTransit = (float) BalanceProjection::whereIn('location_id', $locationIds)
                ->where('custody_state', 'in_transit')
                ->sum('quantity');

            $pendingCase = (float) BalanceProjection::whereIn('location_id', $locationIds)
                ->where('custody_state', 'case_custody')
                ->sum('quantity');
        }

        return [
            'surgery'                 => $surgery->fresh(),
            'has_pending_custody'     => ($pendingTransit + $pendingCase) > 0,
            'pending_in_transit'      => $pendingTransit,
            'pending_in_case_custody' => $pendingCase,
        ];
    }

    /**
     * P0-06: Reversão compensatória de evento confirmado sem alterar/excluir o original (AT-15, BR-015).
     * Bloqueia reversão se já revertido ou se efeitos posteriores consumiram o saldo destino.
     */
    public function reverseEvent(
        CustodyEvent $originalEvent,
        string $reason,
        ?string $idempotencyKey = null
    ): CustodyEvent {
        if (trim($reason) === '') {
            throw new DomainException('Motivo da reversão compensatória é obrigatório (BR-015).');
        }

        if ($originalEvent->event_type === 'reversal') {
            throw new DomainException('Não é permitido reverter um evento que já é uma reversão.');
        }

        $alreadyReversed = CustodyEvent::where('reversal_of_event_id', $originalEvent->id)->exists();
        if ($alreadyReversed) {
            throw new DomainException('Este evento de custódia já possui uma reversão compensatória registrada.');
        }

        $originalEvent->load('lines', 'fromLocation', 'toLocation');
        $meta      = $originalEvent->metadata ?? [];
        $fromState = $meta['from_state'] ?? null;
        $toState   = $meta['to_state'] ?? null;

        if (!$originalEvent->fromLocation || !$originalEvent->toLocation || !$fromState || !$toState) {
            throw new DomainException('Somente eventos de transferência entre buckets suportam reversão automática.');
        }

        $reverseLines = $originalEvent->lines->map(fn ($l) => [
            'product_template_id' => $l->product_template_id,
            'device_lot_id'       => $l->device_lot_id,
            'serialized_unit_id'  => $l->serialized_unit_id,
            'quantity'            => (string) $l->quantity,
            'uom'                 => $l->uom,
            'disposition'         => $l->disposition,
        ])->all();

        // A inversão de buckets (to -> from) automaticamente valida saldo no bucket destino atual:
        // se efeitos posteriores já moveram/consumiram o saldo, o ledger rejeita (AT-15)!
        $reversal = $this->ledger->transfer(
            fromLocation: $originalEvent->toLocation,
            fromState: $toState,
            toLocation: $originalEvent->fromLocation,
            toState: $fromState,
            lines: $reverseLines,
            eventType: 'reversal',
            surgeryId: $originalEvent->surgery_id,
            idempotencyKey: $idempotencyKey,
            reason: $reason,
            enforceLotNotBlocked: false,
            reversalOfEventId: $originalEvent->id,
        );

        // Vincula reversal_of_event_id via novo insert? Não podemos dar UPDATE em custody_events (trigger append-only)!
        // Portanto, passamos reversal_of_event_id diretamente no transfer() — vamos suportá-lo como parâmetro no CustodyLedgerService!
        foreach ($reverseLines as $line) {
            if (!empty($line['serialized_unit_id']) && in_array($toState, ['consumed', 'discarded', 'quarantine'], true)) {
                SerializedUnit::where('id', $line['serialized_unit_id'])
                    ->update(['status' => 'available']);
            }
        }

        return $reversal;
    }
}
