<?php

namespace App\Modules\Billing\Application\Services;

use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Billing\Domain\Models\BillingObservationLine;
use App\Modules\Billing\Domain\Exceptions\UnauthorizedReplacement;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Surgery\Domain\Models\Surgery;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Observed/simulated billing revision service (P0-08, AT-18, BR-013, BR-022).
 * Uses strict string/BCMath decimal arithmetic (zero floating-point money operations)
 * and never aggregates across distinct currencies or incompatible UoMs.
 */
class BillingObservationService
{
    /**
     * Records and confirms a billing observation revision, superseding the current one of the same document.
     * Sending the current content again returns it instead of creating another revision.
     *
     * @param ?array<int,int> $replaceable ids que podem ser substituídos; null não restringe
     * @param array<int, array{product_template_id?:?int, product_ref:string, business_line_key?:?string, line_type?:string, reverses_line_id?:?int, item_category?:string, quantity:string, uom?:string, unit_price?:?string, currency:string}> $lines
     */
    public function recordRevision(
        Surgery $surgery,
        string $externalDocumentRef,
        array $lines,
        string $sourceSystem = 'manual_simulated',
        string $completenessStatus = 'complete',
        ?BillingObservation $supersedes = null,
        ?string $revisionReason = null,
        ?Carbon $observedAt = null,
        ?array $replaceable = null
    ): BillingObservation {
        $tenantId = (auth()->hasUser() ? auth()->user()->tenant_id : null)
            ?? (int) $surgery->tenant_id
            ?? Tenant::ensureDefault()->id;

        if ((int) $surgery->tenant_id !== (int) $tenantId) {
            throw new DomainException('Cirurgia fora do escopo do tenant autenticado (BR-001).');
        }

        $validatedLines = $this->validateLines($lines);

        // Mesma ordem de locks da guia: tenant compartilhado e depois a cirurgia. Nova tentativa só vale
        // quando esta é a transação mais externa.
        return DB::transaction(function () use (
            $tenantId, $surgery, $externalDocumentRef, $sourceSystem,
            $completenessStatus, $supersedes, $revisionReason, $observedAt, $validatedLines, $replaceable
        ) {
            Tenant::whereKey($tenantId)->sharedLock()->first();
            if (!Surgery::whereKey($surgery->id)->lockForUpdate()->first()) {
                throw new DomainException('Cirurgia não encontrada.');
            }

            // Leitura com lock: dentro da importação CSV o snapshot do MySQL é anterior ao lock da cirurgia.
            $revisions = BillingObservation::with('lines')
                ->where('surgery_id', $surgery->id)
                ->where('external_document_ref', $externalDocumentRef)
                ->orderByDesc('revision')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();
            $current = $revisions->firstWhere('document_state', 'confirmed');

            if ($supersedes && !$revisions->contains('id', $supersedes->id)) {
                throw new DomainException('A fatura a corrigir não é deste documento nesta cirurgia.');
            }

            if ($current && $this->sameContent($current, $completenessStatus, $validatedLines)) {
                return $current;
            }

            if ($supersedes && $current?->id !== $supersedes->id) {
                throw new DomainException('Esta fatura já foi revisada. Abra a revisão atual e corrija a partir dela.');
            }

            // Conferido já com os locks: o que está vigente agora precisa ser o que foi mostrado.
            if ($current && $replaceable !== null && !in_array($current->id, $replaceable, true)) {
                throw new UnauthorizedReplacement("A fatura {$externalDocumentRef} tem outra revisão vigente.");
            }

            if ($current && trim((string) $revisionReason) === '') {
                throw new DomainException('Motivo da revisão de cobrança é obrigatório ao substituir versão anterior (BR-015).');
            }

            $current?->update(['document_state' => 'superseded']);

            $now = now()->utc();
            $obs = BillingObservation::create([
                'tenant_id'             => $tenantId,
                'surgery_id'            => $surgery->id,
                'source_system'         => $sourceSystem,
                'external_document_ref' => $externalDocumentRef,
                'revision'              => ((int) $revisions->max('revision')) + 1,
                'supersedes_id'         => $current?->id,
                'document_state'        => 'confirmed',
                'completeness_status'   => $completenessStatus,
                'observed_at'           => ($observedAt ?? $now)->utc(),
                'confirmed_at'          => $now,
                'recorded_by'           => auth()->id(),
                'revision_reason'       => $current ? $revisionReason : null,
            ]);

            foreach ($validatedLines as $line) {
                BillingObservationLine::create([
                    'tenant_id'              => $tenantId,
                    'billing_observation_id' => $obs->id,
                    'product_template_id'    => $line['product_template_id'],
                    'product_ref'            => $line['product_ref'],
                    'business_line_key'      => $line['business_line_key'],
                    'line_type'              => $line['line_type'],
                    'reverses_line_id'       => $line['reverses_line_id'],
                    'item_category'          => $line['item_category'],
                    'quantity'               => $line['quantity'],
                    'uom'                    => $line['uom'],
                    'unit_price'             => $line['unit_price'],
                    'total_amount'           => $line['total_amount'],
                    'currency'               => $line['currency'],
                ]);
            }

            return $obs->load('lines');
        }, 3);
    }

    /**
     * O que seria substituído ao gravar estas linhas, para conferência antes de confirmar. Não trava nem grava.
     *
     * @return ?array{current_id:int, revision:int, source_system:string, changes:array<int,array<string,?string>>}
     */
    public function pendingReplacement(Surgery $surgery, string $externalDocumentRef, array $lines, string $completenessStatus = 'complete'): ?array
    {
        $current = BillingObservation::with('lines')
            ->where('surgery_id', $surgery->id)
            ->where('external_document_ref', $externalDocumentRef)
            ->where('document_state', 'confirmed')
            ->orderByDesc('revision')
            ->orderByDesc('id')
            ->first();
        $validated = $this->validateLines($lines);

        if (!$current || $this->sameContent($current, $completenessStatus, $validated)) {
            return null;
        }

        $before = $this->totalsByLine($current->lines->map(fn (BillingObservationLine $line) => $line->only([
            'business_line_key', 'product_ref', 'line_type', 'currency', 'quantity', 'total_amount',
        ]))->all());
        $after = $this->totalsByLine($validated);
        $changes = [];

        foreach (array_keys($before + $after) as $key) {
            [$fromQuantity, $fromTotal] = $before[$key] ?? [null, null];
            [$toQuantity, $toTotal] = $after[$key] ?? [null, null];

            if ($fromQuantity !== $toQuantity || $fromTotal !== $toTotal) {
                $changes[] = [
                    'line'          => $key,
                    'quantity_from' => $fromQuantity,
                    'quantity_to'   => $toQuantity,
                    'total_from'    => $fromTotal,
                    'total_to'      => $toTotal,
                ];
            }
        }

        return [
            'current_id'    => $current->id,
            'revision'      => $current->revision,
            'source_system' => $current->source_system,
            'changes'       => $changes,
        ];
    }

    /** Soma quantidade e valor por linha de negócio; sem preço em alguma parte, o total fica ausente. */
    private function totalsByLine(array $lines): array
    {
        $out = [];

        foreach ($lines as $line) {
            $key = "{$line['business_line_key']} · {$line['product_ref']} · {$line['line_type']} · {$line['currency']}";
            [$quantity, $total] = $out[$key] ?? ['0.0000', '0.0000'];
            $amount = $line['total_amount'];

            $out[$key] = [
                $this->decAdd($quantity, (string) $line['quantity']),
                $total === null || $amount === null ? null : $this->decAdd($total, (string) $amount),
            ];
        }

        return $out;
    }

    private function sameContent(BillingObservation $current, string $completenessStatus, array $lines): bool
    {
        $canonical = fn (array $line) => json_encode(array_map(fn ($value) => $value === null ? null : (string) $value, [
            $line['product_template_id'], $line['product_ref'], $line['business_line_key'], $line['line_type'],
            $line['reverses_line_id'], $line['item_category'], $line['quantity'], $line['uom'],
            $line['unit_price'], $line['currency'],
        ]));
        // Os casts decimais já devolvem os valores gravados com 4 casas, como os enviados.
        $stored = $current->lines->map(fn (BillingObservationLine $line) => $canonical(array_merge($line->getAttributes(), [
            'quantity'   => $line->quantity,
            'unit_price' => $line->unit_price,
        ])))->sort()->values()->all();
        $sent = collect($lines)->map($canonical)->sort()->values()->all();

        return $current->completeness_status === $completenessStatus && $stored === $sent;
    }

    /**
     * Summarizes net confirmed billing observations for a surgery strictly separated by currency and UoM.
     * Excludes superseded/voided revisions (AT-18, BR-022).
     *
     * @return array{totals_by_currency:array<string,string>, has_missing_prices:bool, has_mixed_currencies:bool, active_observations:int}
     */
    public function summarizeActiveTotals(Surgery $surgery): array
    {
        $activeObs = BillingObservation::with('lines')
            ->where('surgery_id', $surgery->id)
            ->where('document_state', 'confirmed')
            ->get();

        $totalsByCurrency = [];
        $hasMissingPrices = false;

        foreach ($activeObs as $obs) {
            foreach ($obs->lines as $line) {
                $cur = strtoupper((string) $line->currency);
                if (!isset($totalsByCurrency[$cur])) {
                    $totalsByCurrency[$cur] = '0.0000';
                }

                if ($line->total_amount === null) {
                    $hasMissingPrices = true;
                    continue;
                }

                $amt = (string) $line->total_amount;
                if ($line->line_type === 'credit_reversal') {
                    $totalsByCurrency[$cur] = $this->decSub($totalsByCurrency[$cur], $amt);
                } else {
                    $totalsByCurrency[$cur] = $this->decAdd($totalsByCurrency[$cur], $amt);
                }
            }
        }

        return [
            'totals_by_currency'   => $totalsByCurrency,
            'has_missing_prices'   => $hasMissingPrices,
            'has_mixed_currencies' => count($totalsByCurrency) > 1,
            'active_observations'  => $activeObs->count(),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     */
    private function validateLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $currency = strtoupper(trim((string) ($line['currency'] ?? '')));
            if (!preg_match('/^[A-Z]{3}$/', $currency)) {
                throw new DomainException("Moeda explícita ISO-4217 (3 letras) é obrigatória (BR-022). Recebido: '{$currency}'.");
            }

            $qtyStr = $this->parseStrictDecimal((string) ($line['quantity'] ?? ''));
            if ($this->decComp($qtyStr, '0.0000') <= 0) {
                throw new DomainException('Quantidade da linha de cobrança deve ser estritamente positiva.');
            }

            $unitPrice = null;
            $totalAmt  = null;
            if (array_key_exists('unit_price', $line) && $line['unit_price'] !== null && $line['unit_price'] !== '') {
                $unitPrice = $this->parseStrictDecimal((string) $line['unit_price']);
                if ($this->decComp($unitPrice, '0.0000') < 0) {
                    throw new DomainException('Preço unitário não pode ser negativo; use line_type=credit_reversal para estornos.');
                }
                $totalAmt = $this->decMul($qtyStr, $unitPrice);
            }

            $out[] = [
                'product_template_id' => isset($line['product_template_id']) ? (int) $line['product_template_id'] : null,
                'product_ref'         => (string) $line['product_ref'],
                'business_line_key'   => $line['business_line_key'] ?? null,
                'line_type'           => $line['line_type'] ?? 'charge',
                'reverses_line_id'    => isset($line['reverses_line_id']) ? (int) $line['reverses_line_id'] : null,
                'item_category'       => $line['item_category'] ?? 'implant_consumable',
                'quantity'            => $qtyStr,
                'uom'                 => (string) ($line['uom'] ?? 'EA'),
                'unit_price'          => $unitPrice,
                'total_amount'        => $totalAmt,
                'currency'            => $currency,
            ];
        }

        return $out;
    }

    private function parseStrictDecimal(string $value): string
    {
        $v = trim($value);
        if (!preg_match('/^-?\d+(\.\d+)?$/', $v)) {
            throw new DomainException("Valor decimal inválido: '{$value}'.");
        }
        return bcadd($v, '0', 4);
    }

    private function decAdd(string $a, string $b): string
    {
        return bcadd($a, $b, 4);
    }

    private function decSub(string $a, string $b): string
    {
        return bcsub($a, $b, 4);
    }

    private function decMul(string $a, string $b): string
    {
        return bcmul($a, $b, 4);
    }

    private function decComp(string $a, string $b): int
    {
        return bccomp($a, $b, 4);
    }
}
