<?php

namespace App\Modules\AuditEngine\Application\Services;

use App\Modules\AuditEngine\Domain\Models\AuditRun;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\AuditEngine\Domain\Models\FindingOccurrence;
use App\Modules\AuditEngine\Domain\Models\FindingResolution;
use App\Modules\AuditEngine\Domain\Models\FindingReviewDecision;
use App\Modules\AuditEngine\Domain\Models\RuleVersion;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Evidence\Application\Services\SecurityAuditService;
use App\Modules\Evidence\Domain\Models\EvidenceLink;
use App\Modules\Stock\Domain\CatalogCodeIndex;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic Surgical Operational Audit Engine (P0-09).
 * Implements AUD-001 through AUD-010 over a versioned point-in-time snapshot.
 *
 * Guarantees:
 * - Deterministic & reproducible for a given (snapshot, referenceTime, ruleSetVersion).
 * - Never mutates operational facts, never classifies divergences as fraud, never uses AI.
 * - Never converts missing/incomplete data into 0 (returns UNKNOWN with missing_inputs).
 */
class DeterministicAuditEngineService
{
    public const RULE_SET_VERSION = '1.1.0';

    private const RULE_CATALOG = [
        'AUD-001' => 'Identificação obrigatória por produto (lote/série)',
        'AUD-002' => 'Consumo versus autorização vigente (delta_auth)',
        'AUD-003' => 'Cobrança observada versus consumo (delta_bill)',
        'AUD-004' => 'Conciliação de custódia (D - U - R - X - H = 0)',
        'AUD-005' => 'Unidade serializada duplicada em consumo confirmado',
        'AUD-006' => 'Validade do dispositivo na data da ocorrência',
        'AUD-007' => 'Evidência documental exigida pela política',
        'AUD-008' => 'Mapeamento de produtos e conflitos de fontes',
        'AUD-009' => 'Retorno e condição de inspeção',
        'AUD-010' => 'Cobrança potencialmente duplicada',
    ];

    public function __construct(
        private readonly AuthorizationService $authService,
        private readonly SecurityAuditService $securityAudit,
    ) {}

    /**
     * Executes a deterministic audit run for a surgical case.
     *
     * @param array{
     *   consumption_complete?:bool,
     *   return_complete?:bool,
     *   require_evidence?:bool,
     *   billing_applicable?:bool
     * } $policy
     */
    public function runForSurgery(
        Surgery $surgery,
        ?Carbon $referenceTime = null,
        string $trigger = 'on_demand',
        array $policy = []
    ): AuditRun {
        $refTime  = ($referenceTime ?? now())->copy()->utc()->startOfSecond();
        $tenantId = (int) $surgery->tenant_id;

        $effectivePolicy = array_merge([
            'consumption_complete' => true,
            'return_complete'      => true,
            'require_evidence'     => true,
            'billing_applicable'   => true,
        ], $policy);

        $this->ensureRuleVersionsPublished();

        // 1) Captura snapshot consistente e imutável dos fatos confirmados até $refTime
        $snapshot     = $this->captureSnapshot($surgery, $refTime, $effectivePolicy);
        $snapshotHash = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // A impressão digital do achado identifica os fatos; o instante da auditoria não é um fato.
        // O mapeamento também não: é deduzido do catálogo, e só a AUD-002 deve reagir quando ele muda.
        $facts = array_diff_key($snapshot, ['reference_time' => true]);
        $facts['authorization']['lines'] = array_map(
            fn ($line) => array_diff_key($line, ['mapped' => true, 'catalog_code' => true]),
            $facts['authorization']['lines']
        );
        $factsHash = hash('sha256', json_encode(
            $facts,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));

        return DB::transaction(function () use ($tenantId, $surgery, $trigger, $refTime, $snapshot, $snapshotHash, $factsHash, $effectivePolicy) {
            $run = AuditRun::create([
                'tenant_id'           => $tenantId,
                'surgery_id'          => $surgery->id,
                'trigger'             => $trigger,
                'reference_time'      => $refTime,
                'rule_set_version'    => self::RULE_SET_VERSION,
                'input_snapshot'      => $snapshot,
                'input_snapshot_hash' => $snapshotHash,
                'status'              => 'running',
                'triggered_by'        => auth()->id(),
                'started_at'          => now()->utc(),
            ]);

            $evaluations = array_merge(
                $this->evaluateAud001($snapshot),
                $this->evaluateAud002($snapshot, $effectivePolicy),
                $this->evaluateAud003($snapshot, $effectivePolicy),
                $this->evaluateAud004($snapshot, $effectivePolicy),
                $this->evaluateAud005($snapshot),
                $this->evaluateAud006($snapshot),
                $this->evaluateAud007($snapshot, $effectivePolicy),
                $this->evaluateAud008($snapshot),
                $this->evaluateAud009($snapshot),
                $this->evaluateAud010($snapshot),
            );

            $hasFail    = false;
            $hasUnknown = false;
            $evaluatedFindingIds = [];

            foreach ($evaluations as $ev) {
                if ($ev['outcome'] === 'FAIL') {
                    $hasFail = true;
                } elseif ($ev['outcome'] === 'UNKNOWN') {
                    $hasUnknown = true;
                }

                $findingId = null;
                $stableKey = sprintf('t:%d|c:%d|r:%s|s:%s', $tenantId, $surgery->id, $ev['rule_key'], $ev['subject_key']);
                $inputFingerprint = $this->inputFingerprint($ev, $factsHash);

                // Cria ou atualiza Finding estável (sem duplicação em reexecuções — AT-21)
                // e reabre automaticamente quando novos fatos invalidam resolução/exceção (AT-25 / BR-025)
                if (in_array($ev['outcome'], ['FAIL', 'UNKNOWN'], true)) {
                    $finding = Finding::withoutGlobalScope('tenant')->where('stable_key', $stableKey)->first();
                    if (!$finding) {
                        $finding = Finding::create([
                            'tenant_id'              => $tenantId,
                            'surgery_id'             => $surgery->id,
                            'rule_key'               => $ev['rule_key'],
                            'subject_key'            => $ev['subject_key'],
                            'stable_key'             => $stableKey,
                            'current_status'         => 'open',
                            'last_outcome'           => $ev['outcome'],
                            'severity'               => $ev['severity'],
                            'last_run_id'            => $run->id,
                            'last_input_fingerprint' => $inputFingerprint,
                            'reopened_count'         => 0,
                        ]);
                    } else {
                        $updates = [
                            'last_outcome'           => $ev['outcome'],
                            'severity'               => $ev['severity'],
                            'last_run_id'            => $run->id,
                            'last_input_fingerprint' => $inputFingerprint,
                        ];

                        if (in_array($finding->current_status, ['resolved', 'accepted_exception', 'dismissed'], true)) {
                            $approvedResolution = FindingResolution::withoutGlobalScope('tenant')
                                ->where('finding_id', $finding->id)
                                ->where('status', 'approved')
                                ->latest('id')
                                ->first();

                            $approvedFingerprint = $approvedResolution?->input_fingerprint ?? $finding->last_input_fingerprint;
                            $fingerprintChanged  = $approvedFingerprint !== $inputFingerprint;
                            $shouldReopen        = $finding->current_status === 'resolved' || $fingerprintChanged;

                            if ($shouldReopen) {
                                $previousStatus            = $finding->current_status;
                                $updates['current_status'] = 'open';
                                $updates['reopened_count'] = ((int) $finding->reopened_count) + 1;

                                if ($approvedResolution) {
                                    $approvedResolution->update(['status' => 'superseded_by_reopen']);
                                }

                                FindingReviewDecision::create([
                                    'tenant_id'             => $tenantId,
                                    'finding_id'            => $finding->id,
                                    'finding_resolution_id' => $approvedResolution?->id,
                                    'decision'              => 'reopened',
                                    'notes'                 => "Reabertura automática na reauditoria #{$run->id}: status anterior '{$previousStatus}' invalidado por " . ($fingerprintChanged ? 'mudança no input_fingerprint.' : 'persistência do achado após resolução.'),
                                    'reviewer_id'           => null,
                                    'decided_at'            => now()->utc(),
                                ]);

                                $this->securityAudit->record(
                                    stream: 'finding_review',
                                    action: 'finding.reopened',
                                    subjectType: 'finding',
                                    subjectId: (string) $finding->id,
                                    payload: [
                                        'audit_run_id'         => $run->id,
                                        'previous_status'      => $previousStatus,
                                        'previous_fingerprint' => $approvedFingerprint,
                                        'new_fingerprint'      => $inputFingerprint,
                                        'reopened_count'       => $updates['reopened_count'],
                                    ],
                                    tenantId: $tenantId,
                                );
                            }
                        }

                        $finding->update($updates);
                    }
                    $findingId = $finding->id;
                } else {
                    // Se havia finding aberto para essa chave e agora passou, atualiza last_outcome mantendo histórico
                    $existingFinding = Finding::withoutGlobalScope('tenant')->where('stable_key', $stableKey)->first();
                    if ($existingFinding) {
                        $existingFinding->update([
                            'last_outcome'           => $ev['outcome'],
                            'last_run_id'            => $run->id,
                            'last_input_fingerprint' => $inputFingerprint,
                        ]);
                        $findingId = $existingFinding->id;
                    }
                }

                if ($findingId !== null) {
                    $evaluatedFindingIds[] = $findingId;
                }

                $this->recordOccurrence($run, $findingId, $ev, $inputFingerprint);
            }

            // Fora do resultado geral: só tira de FAIL/UNKNOWN o que as regras concluíram sem avaliar.
            $notEvaluatedCount = $this->markFindingsNoLongerEvaluated($run, $evaluations, $evaluatedFindingIds, $factsHash);

            $overall = $hasFail ? 'FAIL' : ($hasUnknown ? 'UNKNOWN' : 'PASS');

            $run->update([
                'status'          => 'completed',
                'overall_outcome' => $overall,
                'completed_at'    => now()->utc(),
            ]);

            $this->securityAudit->record(
                stream: 'audit_engine',
                action: 'audit_run.completed',
                subjectType: 'audit_run',
                subjectId: (string) $run->id,
                payload: [
                    'surgery_id'          => $surgery->id,
                    'rule_set_version'    => self::RULE_SET_VERSION,
                    'input_snapshot_hash' => $snapshotHash,
                    'overall_outcome'     => $overall,
                    'occurrences_count'   => count($evaluations) + $notEvaluatedCount,
                ],
                tenantId: $tenantId,
            );

            return $run->load('occurrences');
        });
    }

    private function inputFingerprint(array $ev, string $factsHash): string
    {
        return hash('sha256', json_encode([
            'rule'    => $ev['rule_key'],
            'subject' => $ev['subject_key'],
            'exp'     => $ev['expected_value'] ?? null,
            'obs'     => $ev['observed_value'] ?? null,
            'delta'   => $ev['delta_value'] ?? null,
            'missing' => $ev['missing_inputs'] ?? [],
            'snap'    => $factsHash,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function recordOccurrence(AuditRun $run, ?int $findingId, array $ev, string $inputFingerprint): void
    {
        FindingOccurrence::create([
            'tenant_id'         => $run->tenant_id,
            'audit_run_id'      => $run->id,
            'finding_id'        => $findingId,
            'rule_key'          => $ev['rule_key'],
            'rule_version'      => self::RULE_SET_VERSION,
            'subject_key'       => $ev['subject_key'],
            'outcome'           => $ev['outcome'],
            'severity'          => $ev['severity'],
            'expected_value'    => $ev['expected_value'] ?? null,
            'observed_value'    => $ev['observed_value'] ?? null,
            'delta_value'       => $ev['delta_value'] ?? null,
            'unit'              => $ev['unit'] ?? null,
            'potential_amount'  => $ev['potential_amount'] ?? null,
            'currency'          => $ev['currency'] ?? null,
            'evidence_refs'     => $ev['evidence_refs'] ?? [],
            'missing_inputs'    => $ev['missing_inputs'] ?? [],
            'explanation'       => $ev['explanation'],
            'input_fingerprint' => $inputFingerprint,
        ]);
    }

    /**
     * Achados da cirurgia cujo sujeito nenhuma regra avaliou nesta execução (ex.: "case" depois que a
     * guia existe, produto com consumo estornado). Como no PASS, current_status não muda.
     *
     * Regra que devolveu UNKNOWN para "case" não concluiu: os outros achados dela não são tocados.
     * O last_run_id também fica, porque o painel soma o valor por moeda pela ocorrência dessa execução.
     *
     * @param  list<int>  $evaluatedFindingIds
     * @return int quantidade de ocorrências gravadas
     */
    private function markFindingsNoLongerEvaluated(AuditRun $run, array $evaluations, array $evaluatedFindingIds, string $factsHash): int
    {
        $inconclusiveRules = [];
        foreach ($evaluations as $ev) {
            if ($ev['subject_key'] === 'case' && $ev['outcome'] === 'UNKNOWN') {
                $inconclusiveRules[] = $ev['rule_key'];
            }
        }

        $findings = Finding::withoutGlobalScope('tenant')
            ->where('tenant_id', $run->tenant_id)
            ->where('surgery_id', $run->surgery_id)
            ->whereNotIn('id', $evaluatedFindingIds)
            ->whereNotIn('rule_key', $inconclusiveRules)
            ->orderBy('id')
            ->get();

        foreach ($findings as $finding) {
            $ev = [
                'rule_key'    => $finding->rule_key,
                'subject_key' => $finding->subject_key,
                'outcome'     => 'NOT_APPLICABLE',
                'severity'    => 'info',
                'explanation' => "O sujeito {$finding->subject_key} deixou de ser avaliado pela regra {$finding->rule_key} com os fatos desta execução.",
            ];
            $inputFingerprint = $this->inputFingerprint($ev, $factsHash);

            $finding->update([
                'last_outcome'           => 'NOT_APPLICABLE',
                'last_run_id'            => $run->id,
                'last_input_fingerprint' => $inputFingerprint,
            ]);

            $this->recordOccurrence($run, $finding->id, $ev, $inputFingerprint);
        }

        return $findings->count();
    }

    private function captureSnapshot(Surgery $surgery, Carbon $refTime, array $policy): array
    {
        $tenantId = (int) $surgery->tenant_id;

        // Autorização efetiva em $refTime
        $authResolution = $this->authService->resolveEffectiveAuthorization($surgery, $refTime);
        $auth           = $authResolution['authorization'];

        $authLines = [];
        if ($auth) {
            $catalog = CatalogCodeIndex::forTenant($tenantId);
            foreach ($auth->items as $item) {
                // O produto escolhido prevalece sobre o código gravado na linha.
                $product = ($item->product_template_id ? ProductTemplate::forTenant($tenantId)->find($item->product_template_id) : null)
                    ?? $catalog->match($item->codigo_produto);
                $code = $item->codigo_produto ?: ($item->product_template_id ? ProductTemplate::withoutGlobalScope('tenant')->where('id', $item->product_template_id)->value('codigo') : $item->descricao_produto);
                $authLines[] = [
                    'id'                  => $item->id,
                    'product_template_id' => $item->product_template_id,
                    'product_code'        => (string) $code,
                    'quantity'            => bcadd((string) $item->quantidade_autorizada, '0', 4),
                    'uom'                 => (string) ($item->uom ?? 'EA'),
                    'coberto'             => (bool) $item->coberto,
                    'mapped'              => $product !== null,
                    'catalog_code'        => $product?->codigo,
                ];
            }
        }

        // Eventos de custódia da cirurgia até $refTime (excluindo revertidos em pares)
        $events = CustodyEvent::withoutGlobalScope('tenant')
            ->with(['lines.product', 'lines.lot', 'lines.serializedUnit'])
            ->where('tenant_id', $tenantId)
            ->where('surgery_id', $surgery->id)
            ->where('occurred_at', '<=', $refTime)
            ->orderBy('id')
            ->get();

        $reversedIds = $events->pluck('reversal_of_event_id')->filter()->map(fn ($id) => (int) $id)->all();

        $custodyEventsSnap = [];
        foreach ($events as $ev) {
            if ($ev->event_type === 'reversal' || in_array((int) $ev->id, $reversedIds, true)) {
                continue;
            }
            $linesSnap = [];
            foreach ($ev->lines as $line) {
                $linesSnap[] = [
                    'line_id'             => $line->id,
                    'product_template_id' => $line->product_template_id,
                    'product_code'        => $line->product?->codigo ?? ('PROD-' . $line->product_template_id),
                    'requer_lote'         => $line->product?->requer_lote,
                    'requer_numero_serie' => $line->product?->requer_numero_serie,
                    'device_lot_id'       => $line->device_lot_id,
                    'lot_code'            => $line->lot?->lot_code,
                    'expiry_date'         => $line->lot?->expiry_date?->toDateString(),
                    'serialized_unit_id'  => $line->serialized_unit_id,
                    'serial_number'       => $line->serializedUnit?->serial_number,
                    'quantity'            => bcadd((string) $line->quantity, '0', 4),
                    'uom'                 => (string) $line->uom,
                    'disposition'         => $line->disposition,
                ];
            }

            $custodyEventsSnap[] = [
                'event_id'    => $ev->id,
                'event_type'  => $ev->event_type,
                'occurred_at' => $ev->occurred_at->copy()->utc()->toIso8601ZuluString(),
                'from_state'  => $ev->metadata['from_state'] ?? null,
                'to_state'    => $ev->metadata['to_state'] ?? null,
                'reason'      => $ev->reason,
                'lines'       => $linesSnap,
            ];
        }

        // Cobranças observadas confirmadas até $refTime
        $billings = BillingObservation::withoutGlobalScope('tenant')
            ->with('lines.product')
            ->where('tenant_id', $tenantId)
            ->where('surgery_id', $surgery->id)
            ->where('document_state', 'confirmed')
            ->where('observed_at', '<=', $refTime)
            ->orderBy('id')
            ->get();

        $billingsSnap = [];
        foreach ($billings as $b) {
            $bLines = [];
            foreach ($b->lines as $bl) {
                $bLines[] = [
                    'line_id'             => $bl->id,
                    'product_template_id' => $bl->product_template_id,
                    'product_code'        => $bl->product?->codigo ?? $bl->product_ref,
                    'business_line_key'   => $bl->business_line_key,
                    'line_type'           => $bl->line_type,
                    'item_category'       => $bl->item_category,
                    'quantity'            => bcadd((string) $bl->quantity, '0', 4),
                    'uom'                 => (string) $bl->uom,
                    'unit_price'          => $bl->unit_price !== null ? bcadd((string) $bl->unit_price, '0', 4) : null,
                    'total_amount'        => $bl->total_amount !== null ? bcadd((string) $bl->total_amount, '0', 4) : null,
                    'currency'            => strtoupper((string) $bl->currency),
                ];
            }
            $billingsSnap[] = [
                'observation_id'        => $b->id,
                'source_system'         => $b->source_system,
                'external_document_ref' => $b->external_document_ref,
                'revision'              => $b->revision,
                'completeness_status'   => $b->completeness_status,
                'lines'                 => $bLines,
            ];
        }

        // Evidências vinculadas ao caso
        $evidenceLinks = EvidenceLink::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('entity_type', 'surgery')
            ->where('entity_id', $surgery->id)
            ->get()
            ->map(fn ($l) => [
                'evidence_id' => $l->evidence_object_id,
                'link_type'   => $l->link_type,
            ])->all();

        return [
            'surgery_id'     => $surgery->id,
            'reference_time' => $refTime->toIso8601ZuluString(),
            'policy'         => $policy,
            'authorization'  => [
                'outcome'        => $authResolution['outcome'],
                'id'             => $auth?->id,
                'revision'       => $auth?->revision,
                'missing_inputs' => $authResolution['missing_inputs'],
                'lines'          => $authLines,
            ],
            'custody_events' => $custodyEventsSnap,
            'billings'       => $billingsSnap,
            'evidence_links' => $evidenceLinks,
        ];
    }

    /** AUD-001: Identificação obrigatória por produto (lote/série) */
    private function evaluateAud001(array $snap): array
    {
        $missing = [];
        $unknown = [];
        $checked = 0;

        foreach ($snap['custody_events'] as $ev) {
            foreach ($ev['lines'] as $line) {
                $checked++;
                if ($line['requer_lote'] === null && $line['requer_numero_serie'] === null) {
                    $unknown[] = $line['product_code'];
                    continue;
                }
                if ($line['requer_lote'] && empty($line['lot_code'])) {
                    $missing[] = "{$line['product_code']} (sem lote no evento #{$ev['event_id']})";
                }
                if ($line['requer_numero_serie'] && empty($line['serial_number'])) {
                    $missing[] = "{$line['product_code']} (sem série no evento #{$ev['event_id']})";
                }
            }
        }

        if ($checked === 0) {
            return [[
                'rule_key'       => 'AUD-001',
                'subject_key'    => 'case',
                'outcome'        => 'NOT_APPLICABLE',
                'severity'       => 'info',
                'explanation'    => 'Sem linhas de custódia confirmadas para verificação de identificação.',
            ]];
        }

        if (!empty($missing)) {
            return [[
                'rule_key'       => 'AUD-001',
                'subject_key'    => 'case',
                'outcome'        => 'FAIL',
                'severity'       => 'high',
                'observed_value' => (string) count($missing),
                'expected_value' => '0',
                'explanation'    => 'Identificação obrigatória ausente: ' . implode('; ', $missing) . '.',
            ]];
        }

        if (!empty($unknown)) {
            return [[
                'rule_key'       => 'AUD-001',
                'subject_key'    => 'case',
                'outcome'        => 'UNKNOWN',
                'severity'       => 'warning',
                'missing_inputs' => $unknown,
                'explanation'    => 'Modo de rastreio não definido para: ' . implode(', ', array_unique($unknown)) . '.',
            ]];
        }

        return [[
            'rule_key'    => 'AUD-001',
            'subject_key' => 'case',
            'outcome'     => 'PASS',
            'severity'    => 'info',
            'explanation' => "Todas as {$checked} linhas de custódia possuem identificação completa conforme catálogo.",
        ]];
    }

    /**
     * AUD-002: Consumo (U) versus Autorização (A) — delta_auth = max(U - A, 0).
     * Só linhas cobertas com produto do catálogo contam em A. As cobertas sem produto (linhas livres) podem deixar
     * o excesso em UNKNOWN, salvo quando há linha não coberta do próprio produto.
     */
    private function evaluateAud002(array $snap, array $policy): array
    {
        $authOutcome = $snap['authorization']['outcome'];

        if ($authOutcome === 'NOT_APPLICABLE') {
            return [[
                'rule_key'    => 'AUD-002',
                'subject_key' => 'case',
                'outcome'     => 'NOT_APPLICABLE',
                'severity'    => 'info',
                'explanation' => 'Autorização explicitamente marcada como não aplicável pela política do caso.',
            ]];
        }

        if ($authOutcome !== 'COMPLETE' || !($policy['consumption_complete'] ?? true)) {
            $missing = $snap['authorization']['missing_inputs'];
            if (!($policy['consumption_complete'] ?? true)) {
                $missing[] = 'consumption_completeness';
            }
            return [[
                'rule_key'       => 'AUD-002',
                'subject_key'    => 'case',
                'outcome'        => 'UNKNOWN',
                'severity'       => 'warning',
                'missing_inputs' => $missing,
                'explanation'    => 'Dados de autorização ou consumo incompletos; não é possível conciliar U vs A sem assumir zero.',
            ]];
        }

        $authorized = [];
        $units      = [];
        $unmapped   = [];
        $denied     = [];
        foreach ($snap['authorization']['lines'] as $l) {
            if (!$l['coberto']) {
                if ($l['mapped']) {
                    $denied[$l['catalog_code']] = true;
                }
                continue;
            }
            if (!$l['mapped']) {
                $unmapped[] = $l;
                continue;
            }
            $code = $l['catalog_code'];
            $authorized[$code] = bcadd($authorized[$code] ?? '0.0000', $l['quantity'], 4);
            $units[$code][$this->normalizeUnit($l['uom'])] = true;
        }

        foreach ($snap['custody_events'] as $ev) {
            foreach ($ev['event_type'] === 'consume' ? $ev['lines'] : [] as $l) {
                $units[$l['product_code']][$this->normalizeUnit($l['uom'])] = true;
            }
        }

        $consumed = $this->aggregateConsumedByProduct($snap);
        $products = array_unique(array_merge(array_keys($authorized), array_keys($consumed)));

        if (empty($products)) {
            return [[
                'rule_key'    => 'AUD-002',
                'subject_key' => 'case',
                'outcome'     => 'PASS',
                'severity'    => 'info',
                'explanation' => 'Sem consumo acima da autorização vigente.',
            ]];
        }

        $authorizationRef = ['authorization:' . $snap['authorization']['id'] . '@v' . $snap['authorization']['revision']];

        $results = [];
        foreach ($products as $code) {
            $u = $consumed[$code] ?? '0.0000';
            $a = $authorized[$code] ?? '0.0000';
            $diff = bcsub($u, $a, 4);
            $delta = bccomp($diff, '0.0000', 4) > 0 ? $diff : '0.0000';
            // Sem unidade única, o excesso não é comparável com as linhas não mapeadas.
            $unit = count($units[$code]) === 1 ? (string) array_key_first($units[$code]) : null;

            if (bccomp($delta, '0.0000', 4) > 0) {
                // Produto negado pela guia não é coberto por linha livre.
                $isDenied = isset($denied[$code]);
                $doubt    = $isDenied ? null : $this->unmappedDoubt($unmapped, $delta, $unit);
                $reason   = match (true) {
                    $isDenied        => ' A guia negou cobertura para este produto: a diferença está sem cobertura confirmada.',
                    $doubt !== null  => $doubt,
                    $unmapped !== [] => ' O excesso também passa da quantidade autorizada sem produto identificado.',
                    default          => '',
                };

                $results[] = [
                    'rule_key'       => 'AUD-002',
                    'subject_key'    => "product:{$code}",
                    'outcome'        => $doubt === null ? 'FAIL' : 'UNKNOWN',
                    'severity'       => $doubt === null ? 'high' : 'warning',
                    'expected_value' => $a,
                    'observed_value' => $u,
                    'delta_value'    => $delta,
                    'unit'           => $unit ?? 'EA',
                    'evidence_refs'  => $authorizationRef,
                    'missing_inputs' => $doubt === null ? [] : array_map(fn ($l) => "authorization_item:{$l['id']}", $unmapped),
                    'explanation'    => "Consumo confirmado ({$u}) excede quantidade autorizada ({$a}) para {$code} em +{$delta} " . ($unit ?? 'EA') . '.'
                        . $reason,
                ];
            } else {
                $results[] = [
                    'rule_key'       => 'AUD-002',
                    'subject_key'    => "product:{$code}",
                    'outcome'        => 'PASS',
                    'severity'       => 'info',
                    'expected_value' => $a,
                    'observed_value' => $u,
                    'delta_value'    => '0.0000',
                    'unit'           => $unit ?? 'EA',
                    'explanation'    => "Consumo ({$u}) dentro da quantidade autorizada ({$a}) para {$code}.",
                ];
            }
        }

        return $results;
    }

    /**
     * Motivo pelo qual as linhas cobertas sem produto impedem concluir que houve excesso, ou null se não
     * impedem. Cada excesso é comparado sozinho com a soma dessas linhas. O texto pede a identificação do produto.
     *
     * @param list<array<string, mixed>> $unmapped
     */
    private function unmappedDoubt(array $unmapped, string $excess, ?string $unit): ?string
    {
        $total     = '0.0000';
        $otherUnit = false;
        foreach ($unmapped as $line) {
            if ($unit !== null && $this->normalizeUnit($line['uom']) === $unit) {
                $total = bcadd($total, $line['quantity'], 4);
            } else {
                $otherUnit = true;
            }
        }

        $ask = ' Identifique o produto da linha livre na guia.';

        if (bccomp($excess, $total, 4) <= 0) {
            return " Há quantidade autorizada sem produto identificado ({$total} {$unit}) que pode cobrir o excesso." . $ask;
        }

        return $otherUnit
            ? ' Há quantidade autorizada sem produto identificado em unidade diferente, que não pode ser comparada com o excesso.' . $ask
            : null;
    }

    private function normalizeUnit(string $uom): string
    {
        return mb_strtoupper(trim($uom));
    }

    /** AUD-003: Cobrança observada (B) versus Consumo (U) — delta_bill = max(B - U, 0) */
    private function evaluateAud003(array $snap, array $policy): array
    {
        if (!($policy['billing_applicable'] ?? true)) {
            return [[
                'rule_key'    => 'AUD-003',
                'subject_key' => 'case',
                'outcome'     => 'NOT_APPLICABLE',
                'severity'    => 'info',
                'explanation' => 'Conciliação de cobrança marcada como não aplicável para este caso.',
            ]];
        }

        if (empty($snap['billings']) || !($policy['consumption_complete'] ?? true)) {
            return [[
                'rule_key'       => 'AUD-003',
                'subject_key'    => 'case',
                'outcome'        => 'UNKNOWN',
                'severity'       => 'warning',
                'missing_inputs' => empty($snap['billings']) ? ['confirmed_billing_observation'] : ['consumption_completeness'],
                'explanation'    => 'Observação de cobrança ou completude de consumo ausente.',
            ]];
        }

        foreach ($snap['billings'] as $b) {
            if ($b['completeness_status'] === 'not_applicable') {
                return [[
                    'rule_key'    => 'AUD-003',
                    'subject_key' => 'case',
                    'outcome'     => 'NOT_APPLICABLE',
                    'severity'    => 'info',
                    'explanation' => 'Cobrança não relacionada a itens consumíveis comparáveis.',
                ]];
            }
            if ($b['completeness_status'] !== 'complete') {
                return [[
                    'rule_key'       => 'AUD-003',
                    'subject_key'    => 'case',
                    'outcome'        => 'UNKNOWN',
                    'severity'       => 'warning',
                    'missing_inputs' => ['billing_completeness:' . $b['completeness_status']],
                    'explanation'    => 'Observação de cobrança marcada como incompleta.',
                ]];
            }
        }

        $consumed = $this->aggregateConsumedByProduct($snap);
        $billed   = [];
        $prices   = [];
        $currencies = [];

        foreach ($snap['billings'] as $b) {
            foreach ($b['lines'] as $bl) {
                if ($bl['item_category'] !== 'implant_consumable') {
                    continue;
                }
                $code = $bl['product_code'];
                $qty  = $bl['line_type'] === 'credit_reversal' ? bcmul($bl['quantity'], '-1', 4) : $bl['quantity'];
                $billed[$code] = bcadd($billed[$code] ?? '0.0000', $qty, 4);
                if ($bl['unit_price'] !== null) {
                    $prices[$code][$bl['unit_price']] = true;
                }
                $currencies[$code][$bl['currency']] = true;
            }
        }

        if (empty($billed)) {
            return [[
                'rule_key'    => 'AUD-003',
                'subject_key' => 'case',
                'outcome'     => 'NOT_APPLICABLE',
                'severity'    => 'info',
                'explanation' => 'Nenhuma linha de cobrança de implante consumível para comparar.',
            ]];
        }

        $results = [];
        foreach ($billed as $code => $bQty) {
            $uQty  = $consumed[$code] ?? '0.0000';
            $diff  = bcsub($bQty, $uQty, 4);
            $delta = bccomp($diff, '0.0000', 4) > 0 ? $diff : '0.0000';

            $curList   = array_keys($currencies[$code] ?? []);
            $priceList = array_keys($prices[$code] ?? []);

            if (count($curList) > 1) {
                $results[] = [
                    'rule_key'       => 'AUD-003',
                    'subject_key'    => "product:{$code}",
                    'outcome'        => 'UNKNOWN',
                    'severity'       => 'warning',
                    'missing_inputs' => ['currency_conversion_policy'],
                    'explanation'    => "Múltiplas moedas encontradas para {$code} (" . implode(', ', $curList) . '); sem agregação silenciosa.',
                ];
                continue;
            }

            $currency = $curList[0] ?? null;
            $potentialAmount = null;
            if (bccomp($delta, '0.0000', 4) > 0 && count($priceList) === 1 && $currency !== null) {
                $potentialAmount = bcmul($delta, $priceList[0], 4);
            }

            if (bccomp($delta, '0.0000', 4) > 0) {
                $results[] = [
                    'rule_key'         => 'AUD-003',
                    'subject_key'      => "product:{$code}",
                    'outcome'          => 'FAIL',
                    'severity'         => 'high',
                    'expected_value'   => $uQty,
                    'observed_value'   => $bQty,
                    'delta_value'      => $delta,
                    'unit'             => 'EA',
                    'potential_amount' => $potentialAmount,
                    'currency'         => $currency,
                    'explanation'      => sprintf(
                        'Cobrança observada (%s) excede consumo confirmado (%s) para %s em +%s EA%s.',
                        $bQty,
                        $uQty,
                        $code,
                        $delta,
                        $potentialAmount !== null ? " (valor potencial {$currency} {$potentialAmount})" : ' (valor potencial desconhecido)'
                    ),
                ];
            } else {
                $results[] = [
                    'rule_key'       => 'AUD-003',
                    'subject_key'    => "product:{$code}",
                    'outcome'        => 'PASS',
                    'severity'       => 'info',
                    'expected_value' => $uQty,
                    'observed_value' => $bQty,
                    'delta_value'    => '0.0000',
                    'unit'           => 'EA',
                    'currency'       => $currency,
                    'explanation'    => "Cobrança observada ({$bQty}) compatível com consumo confirmado ({$uQty}) para {$code}.",
                ];
            }
        }

        return $results;
    }

    /** AUD-004: Conciliação de custódia — delta_custody = D - U - R - X - H */
    private function evaluateAud004(array $snap, array $policy): array
    {
        if (!($policy['consumption_complete'] ?? true) || !($policy['return_complete'] ?? true)) {
            $missing = [];
            if (!($policy['consumption_complete'] ?? true)) {
                $missing[] = 'consumption_completeness';
            }
            if (!($policy['return_complete'] ?? true)) {
                $missing[] = 'return_completeness';
            }
            return [[
                'rule_key'       => 'AUD-004',
                'subject_key'    => 'case',
                'outcome'        => 'UNKNOWN',
                'severity'       => 'warning',
                'missing_inputs' => $missing,
                'explanation'    => 'Etapa de consumo ou retorno sem completude confirmada; conciliação de custódia marcada como UNKNOWN.',
            ]];
        }

        $byProduct = [];
        foreach ($snap['custody_events'] as $ev) {
            foreach ($ev['lines'] as $l) {
                $code = $l['product_code'];
                if (!isset($byProduct[$code])) {
                    $byProduct[$code] = ['D' => '0.0000', 'U' => '0.0000', 'R' => '0.0000', 'X' => '0.0000'];
                }
                match ($ev['event_type']) {
                    'receive' => $byProduct[$code]['D'] = bcadd($byProduct[$code]['D'], $l['quantity'], 4),
                    'consume' => $byProduct[$code]['U'] = bcadd($byProduct[$code]['U'], $l['quantity'], 4),
                    'return'  => $byProduct[$code]['R'] = bcadd($byProduct[$code]['R'], $l['quantity'], 4),
                    'discard' => $byProduct[$code]['X'] = bcadd($byProduct[$code]['X'], $l['quantity'], 4),
                    default   => null,
                };
            }
        }

        if (empty($byProduct)) {
            return [[
                'rule_key'    => 'AUD-004',
                'subject_key' => 'case',
                'outcome'     => 'NOT_APPLICABLE',
                'severity'    => 'info',
                'explanation' => 'Sem recebimentos de custódia vinculados ao caso.',
            ]];
        }

        $results = [];
        foreach ($byProduct as $code => $m) {
            // delta = D - U - R - X (H = 0 quando o caso está encerrado/conciliado)
            $accounted = bcadd(bcadd($m['U'], $m['R'], 4), $m['X'], 4);
            $delta     = bcsub($m['D'], $accounted, 4);

            if (bccomp($delta, '0.0000', 4) !== 0) {
                $results[] = [
                    'rule_key'       => 'AUD-004',
                    'subject_key'    => "product:{$code}",
                    'outcome'        => 'FAIL',
                    'severity'       => 'critical',
                    'expected_value' => $m['D'],
                    'observed_value' => $accounted,
                    'delta_value'    => $delta,
                    'unit'           => 'EA',
                    'explanation'    => "Diferença de custódia para {$code}: D({$m['D']}) - U({$m['U']}) - R({$m['R']}) - X({$m['X']}) = {$delta}.",
                ];
            } else {
                $results[] = [
                    'rule_key'       => 'AUD-004',
                    'subject_key'    => "product:{$code}",
                    'outcome'        => 'PASS',
                    'severity'       => 'info',
                    'expected_value' => $m['D'],
                    'observed_value' => $accounted,
                    'delta_value'    => '0.0000',
                    'unit'           => 'EA',
                    'explanation'    => "Custódia reconciliada para {$code}: D({$m['D']}) - U({$m['U']}) - R({$m['R']}) - X({$m['X']}) = 0.",
                ];
            }
        }

        return $results;
    }

    /** AUD-005: Série duplicada em consumo confirmado */
    private function evaluateAud005(array $snap): array
    {
        $seen = [];
        $dups = [];

        foreach ($snap['custody_events'] as $ev) {
            if (!in_array($ev['event_type'], ['consume', 'discard'], true)) {
                continue;
            }
            foreach ($ev['lines'] as $l) {
                if (!$l['serial_number']) {
                    continue;
                }
                $key = $l['product_code'] . ':' . $l['serial_number'];
                if (isset($seen[$key])) {
                    $dups[] = $key;
                }
                $seen[$key] = true;
            }
        }

        if (!empty($dups)) {
            return [[
                'rule_key'    => 'AUD-005',
                'subject_key' => 'case',
                'outcome'     => 'FAIL',
                'severity'    => 'critical',
                'explanation' => 'Série duplicada detectada em eventos confirmados: ' . implode(', ', array_unique($dups)) . '.',
            ]];
        }

        return [[
            'rule_key'    => 'AUD-005',
            'subject_key' => 'case',
            'outcome'     => 'PASS',
            'severity'    => 'info',
            'explanation' => 'Nenhuma unidade serializada duplicada nos eventos confirmados.',
        ]];
    }

    /** AUD-006: Validade do dispositivo na data da ocorrência */
    private function evaluateAud006(array $snap): array
    {
        $expired = [];
        $unknown = [];

        foreach ($snap['custody_events'] as $ev) {
            if (!in_array($ev['event_type'], ['dispatch', 'consume'], true)) {
                continue;
            }
            $occDate = Carbon::parse($ev['occurred_at'])->startOfDay();
            foreach ($ev['lines'] as $l) {
                if ($l['expiry_date'] === null) {
                    if ($l['requer_lote']) {
                        $unknown[] = $l['product_code'];
                    }
                    continue;
                }
                if (Carbon::parse($l['expiry_date'])->startOfDay()->lt($occDate)) {
                    $expired[] = "{$l['product_code']} (lote {$l['lot_code']}, val {$l['expiry_date']})";
                }
            }
        }

        if (!empty($expired)) {
            return [[
                'rule_key'    => 'AUD-006',
                'subject_key' => 'case',
                'outcome'     => 'FAIL',
                'severity'    => 'critical',
                'explanation' => 'Uso/expedição de dispositivo vencido na data da ocorrência: ' . implode('; ', $expired) . '.',
            ]];
        }

        if (!empty($unknown)) {
            return [[
                'rule_key'       => 'AUD-006',
                'subject_key'    => 'case',
                'outcome'        => 'UNKNOWN',
                'severity'       => 'warning',
                'missing_inputs' => array_unique($unknown),
                'explanation'    => 'Data de validade ausente para lotes que requerem controle: ' . implode(', ', array_unique($unknown)) . '.',
            ]];
        }

        return [[
            'rule_key'    => 'AUD-006',
            'subject_key' => 'case',
            'outcome'     => 'PASS',
            'severity'    => 'info',
            'explanation' => 'Todos os dispositivos movimentados estavam dentro da validade na data do evento.',
        ]];
    }

    /** AUD-007: Evidência documental exigida pela política */
    private function evaluateAud007(array $snap, array $policy): array
    {
        if (!array_key_exists('require_evidence', $policy)) {
            return [[
                'rule_key'       => 'AUD-007',
                'subject_key'    => 'case',
                'outcome'        => 'UNKNOWN',
                'severity'       => 'warning',
                'missing_inputs' => ['documentary_policy'],
                'explanation'    => 'Política documental de evidências não definida.',
            ]];
        }

        if (!$policy['require_evidence']) {
            return [[
                'rule_key'    => 'AUD-007',
                'subject_key' => 'case',
                'outcome'     => 'NOT_APPLICABLE',
                'severity'    => 'info',
                'explanation' => 'Política não exige anexo de evidência para este caso.',
            ]];
        }

        if (empty($snap['evidence_links'])) {
            return [[
                'rule_key'       => 'AUD-007',
                'subject_key'    => 'case',
                'outcome'        => 'FAIL',
                'severity'       => 'warning',
                'missing_inputs' => ['case_evidence_link'],
                'explanation'    => 'Nenhuma evidência documental vinculada ao caso conforme exigido pela política.',
            ]];
        }

        return [[
            'rule_key'      => 'AUD-007',
            'subject_key'   => 'case',
            'outcome'       => 'PASS',
            'severity'      => 'info',
            'evidence_refs' => array_map(fn ($e) => 'evidence:' . $e['evidence_id'], $snap['evidence_links']),
            'explanation'   => count($snap['evidence_links']) . ' evidência(s) documental(is) vinculada(s) ao caso.',
        ]];
    }

    /** AUD-008: Mapeamento de produtos e conflitos de fontes */
    private function evaluateAud008(array $snap): array
    {
        $unmapped = [];
        $docCounts = [];

        foreach ($snap['billings'] as $b) {
            $docKey = $b['source_system'] . ':' . $b['external_document_ref'];
            $docCounts[$docKey] = ($docCounts[$docKey] ?? 0) + 1;
            foreach ($b['lines'] as $bl) {
                if ($bl['product_template_id'] === null) {
                    $unmapped[] = $bl['product_code'];
                }
            }
        }

        $conflicts = array_keys(array_filter($docCounts, fn ($c) => $c > 1));
        if (!empty($conflicts)) {
            return [[
                'rule_key'    => 'AUD-008',
                'subject_key' => 'case',
                'outcome'     => 'FAIL',
                'severity'    => 'high',
                'explanation' => 'Múltiplas versões confirmadas conflitantes para o mesmo documento externo: ' . implode(', ', $conflicts) . '.',
            ]];
        }

        if (!empty($unmapped)) {
            return [[
                'rule_key'       => 'AUD-008',
                'subject_key'    => 'case',
                'outcome'        => 'UNKNOWN',
                'severity'       => 'warning',
                'missing_inputs' => array_unique($unmapped),
                'explanation'    => 'Linhas sem mapeamento canônico de produto: ' . implode(', ', array_unique($unmapped)) . '.',
            ]];
        }

        return [[
            'rule_key'    => 'AUD-008',
            'subject_key' => 'case',
            'outcome'     => 'PASS',
            'severity'    => 'info',
            'explanation' => 'Sem conflitos de versões de fontes ou mapeamentos ambíguos.',
        ]];
    }

    /** AUD-009: Retorno e condição de inspeção */
    private function evaluateAud009(array $snap): array
    {
        $returnedQty  = '0.0000';
        $inspectedQty = '0.0000';
        $directToAvail = false;

        foreach ($snap['custody_events'] as $ev) {
            foreach ($ev['lines'] as $l) {
                if ($ev['event_type'] === 'return') {
                    $returnedQty = bcadd($returnedQty, $l['quantity'], 4);
                    if ($ev['to_state'] === 'available') {
                        $directToAvail = true;
                    }
                }
                if (in_array($ev['event_type'], ['inspect_approve', 'inspect_quarantine'], true)) {
                    $inspectedQty = bcadd($inspectedQty, $l['quantity'], 4);
                }
            }
        }

        if ($directToAvail) {
            return [[
                'rule_key'    => 'AUD-009',
                'subject_key' => 'case',
                'outcome'     => 'FAIL',
                'severity'    => 'critical',
                'explanation' => 'Item devolvido foi liberado diretamente para disponível sem passar por inspeção.',
            ]];
        }

        if (bccomp($returnedQty, '0.0000', 4) === 0) {
            return [[
                'rule_key'    => 'AUD-009',
                'subject_key' => 'case',
                'outcome'     => 'NOT_APPLICABLE',
                'severity'    => 'info',
                'explanation' => 'Nenhum retorno registrado para este caso.',
            ]];
        }

        if (bccomp($inspectedQty, $returnedQty, 4) < 0) {
            return [[
                'rule_key'       => 'AUD-009',
                'subject_key'    => 'case',
                'outcome'        => 'UNKNOWN',
                'severity'       => 'warning',
                'expected_value' => $returnedQty,
                'observed_value' => $inspectedQty,
                'missing_inputs' => ['return_inspection_result'],
                'explanation'    => "Retorno de {$returnedQty} EA ainda possui itens pendentes de inspeção ({$inspectedQty} inspecionados).",
            ]];
        }

        return [[
            'rule_key'       => 'AUD-009',
            'subject_key'    => 'case',
            'outcome'        => 'PASS',
            'severity'       => 'info',
            'expected_value' => $returnedQty,
            'observed_value' => $inspectedQty,
            'explanation'    => "Todos os {$returnedQty} itens devolvidos passaram por inspeção documentada.",
        ]];
    }

    /** AUD-010: Cobrança potencialmente duplicada */
    private function evaluateAud010(array $snap): array
    {
        $seenBizKeys = [];
        $dupBizKeys  = [];
        $seenSigs    = [];
        $ambiguous   = [];

        foreach ($snap['billings'] as $b) {
            foreach ($b['lines'] as $bl) {
                if ($bl['line_type'] !== 'charge') {
                    continue;
                }
                if ($bl['business_line_key']) {
                    if (isset($seenBizKeys[$bl['business_line_key']])) {
                        $dupBizKeys[] = $bl['business_line_key'];
                    }
                    $seenBizKeys[$bl['business_line_key']] = true;
                } else {
                    $sig = implode('|', [$bl['product_code'], $bl['quantity'], $bl['unit_price'] ?? 'null', $bl['currency']]);
                    if (isset($seenSigs[$sig])) {
                        $ambiguous[] = $bl['product_code'];
                    }
                    $seenSigs[$sig] = true;
                }
            }
        }

        if (!empty($dupBizKeys)) {
            return [[
                'rule_key'    => 'AUD-010',
                'subject_key' => 'case',
                'outcome'     => 'FAIL',
                'severity'    => 'high',
                'explanation' => 'Linhas de cobrança duplicadas com mesma identidade de negócio: ' . implode(', ', array_unique($dupBizKeys)) . '.',
            ]];
        }

        if (!empty($ambiguous)) {
            return [[
                'rule_key'       => 'AUD-010',
                'subject_key'    => 'case',
                'outcome'        => 'UNKNOWN',
                'severity'       => 'warning',
                'missing_inputs' => ['business_line_key_disambiguation'],
                'explanation'    => 'Suspeita ambígua de duplicidade em linhas sem chave de negócio distinta: ' . implode(', ', array_unique($ambiguous)) . '.',
            ]];
        }

        return [[
            'rule_key'    => 'AUD-010',
            'subject_key' => 'case',
            'outcome'     => 'PASS',
            'severity'    => 'info',
            'explanation' => 'Nenhuma duplicidade de cobrança detectada.',
        ]];
    }

    private function aggregateConsumedByProduct(array $snap): array
    {
        $consumed = [];
        foreach ($snap['custody_events'] as $ev) {
            if ($ev['event_type'] !== 'consume') {
                continue;
            }
            foreach ($ev['lines'] as $l) {
                $code = $l['product_code'];
                $consumed[$code] = bcadd($consumed[$code] ?? '0.0000', $l['quantity'], 4);
            }
        }
        return $consumed;
    }

    private function ensureRuleVersionsPublished(): void
    {
        foreach (self::RULE_CATALOG as $key => $description) {
            RuleVersion::firstOrCreate(
                ['rule_key' => $key, 'version' => self::RULE_SET_VERSION],
                [
                    'status'       => 'published',
                    'effective_at' => Carbon::parse('2027-01-01 00:00:00', 'UTC'),
                    'config_hash'  => hash('sha256', $key . ':' . self::RULE_SET_VERSION),
                    'spec'         => ['description' => $description],
                ]
            );
        }
    }
}
