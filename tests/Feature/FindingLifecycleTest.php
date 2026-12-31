<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\AuditEngine\Application\Services\DeterministicAuditEngineService;
use App\Modules\AuditEngine\Application\Services\FindingReviewService;
use App\Modules\AuditEngine\Domain\Models\AuditRun;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\AuditEngine\Domain\Models\FindingOccurrence;
use App\Modules\AuditEngine\Domain\Models\FindingResolution;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Billing\Application\Services\BillingObservationService;
use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Evidence\Application\Services\EvidenceService;
use App\Modules\Evidence\Domain\Models\SecurityAuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CaseCustodyWorkflowService;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Ciclo de vida do achado entre reauditorias: a impressão digital não depende do reference_time
 * e o sujeito que deixa de ser avaliado sai de FAIL/UNKNOWN.
 */
class FindingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $author;
    private User $reviewer;
    private Location $warehouse;
    private Location $transit;
    private Location $hospitalCase;

    /** @var array<string, array{product: ProductTemplate, lot: DeviceLot}> */
    private array $catalog = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-18 08:00:00', 'UTC'));

        $tenant = Tenant::ensureDefault();
        $this->author   = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);
        $this->reviewer = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'auditor']);
        $this->actingAs($this->author);

        $dist = Organization::create(['code' => 'FL-D', 'name' => 'Distribuidor FL', 'kind' => 'distributor']);
        $hosp = Organization::create(['code' => 'FL-H', 'name' => 'Hospital FL', 'kind' => 'hospital']);
        $this->warehouse    = Location::create(['organization_id' => $dist->id, 'code' => 'FL-WH', 'name' => 'Almoxarifado', 'kind' => 'warehouse']);
        $this->transit      = Location::create(['organization_id' => $dist->id, 'code' => 'FL-TR', 'name' => 'Trânsito', 'kind' => 'transit']);
        $this->hospitalCase = Location::create(['organization_id' => $hosp->id, 'code' => 'FL-HC', 'name' => 'Sala', 'kind' => 'hospital_case']);

        foreach (['SCREW', 'EXTRA'] as $code) {
            $product = ProductTemplate::create([
                'codigo'              => $code,
                'nome'                => "Produto {$code}",
                'fabricante'          => 'DemoMed',
                'tipo'                => 'implante_esteril',
                'categoria'           => 'trauma',
                'requer_lote'         => true,
                'requer_numero_serie' => false,
            ]);
            $lot = DeviceLot::create(['product_template_id' => $product->id, 'lot_code' => "L-{$code}", 'expiry_date' => '2030-01-01']);
            $this->catalog[$code] = ['product' => $product, 'lot' => $lot];

            app(CustodyLedgerService::class)->recordReceipt(
                $this->warehouse,
                [$this->line($code, 50)],
                idempotencyKey: "fl-receipt-{$code}",
            );
        }
    }

    public static function closedByReview(): array
    {
        return [
            'exceção aceita' => ['accepted_exception', 'accepted_exception'],
            'descarte'       => ['dismissed_false_positive', 'dismissed'],
        ];
    }

    #[DataProvider('closedByReview')]
    public function test_reaudit_at_a_later_time_without_new_facts_does_not_reopen(string $type, string $status): void
    {
        $surgery = $this->caseWithUnauthorizedConsumption();
        $run1    = $this->audit($surgery);
        $finding = $this->finding($surgery, 'AUD-002', 'product:EXTRA');
        $this->close($finding, $type);

        $this->travel(3)->hours();
        $run2 = $this->audit($surgery);

        $finding->refresh();
        $this->assertSame($status, $finding->current_status);
        $this->assertSame(0, $finding->reopened_count);
        $this->assertSame('FAIL', $finding->last_outcome);
        $this->assertSame($run2->id, $finding->last_run_id);
        $this->assertSame('approved', FindingResolution::where('finding_id', $finding->id)->value('status'));
        $this->assertFalse(SecurityAuditEvent::where('action', 'finding.reopened')->exists());

        // O snapshot gravado e o hash da execução continuam registrando o reference_time.
        $this->assertSame('2026-12-18T08:00:00Z', $run1->fresh()->input_snapshot['reference_time']);
        $this->assertSame('2026-12-18T11:00:00Z', $run2->fresh()->input_snapshot['reference_time']);
        $this->assertNotSame($run1->input_snapshot_hash, $run2->input_snapshot_hash);
    }

    #[DataProvider('closedByReview')]
    public function test_reaudit_with_a_new_fact_still_reopens(string $type, string $status): void
    {
        $surgery = $this->caseWithUnauthorizedConsumption();
        $this->audit($surgery);
        $finding = $this->finding($surgery, 'AUD-002', 'product:EXTRA');
        $this->close($finding, $type);
        $this->assertSame($status, $finding->fresh()->current_status);

        $this->travel(3)->hours();
        $this->useAtHospital($surgery, 'EXTRA', 1);
        $this->audit($surgery);

        $finding->refresh();
        $this->assertSame('open', $finding->current_status);
        $this->assertSame(1, $finding->reopened_count);
    }

    public function test_finding_closed_with_the_old_fingerprint_reopens_only_once(): void
    {
        $surgery = $this->caseWithUnauthorizedConsumption();
        $this->audit($surgery);
        $finding = $this->finding($surgery, 'AUD-002', 'product:EXTRA');
        $this->close($finding, 'accepted_exception');

        // Impressão gravada antes desta correção: não coincide com a atual.
        $old = hash('sha256', 'formato antigo');
        FindingResolution::where('finding_id', $finding->id)->update(['input_fingerprint' => $old]);
        $finding->update(['last_input_fingerprint' => $old]);

        $this->travel(1)->hours();
        $this->audit($surgery);
        $this->assertSame('open', $finding->fresh()->current_status);
        $this->assertSame(1, $finding->fresh()->reopened_count);

        $this->close($finding->fresh(), 'accepted_exception');
        $this->travel(1)->hours();
        $this->audit($surgery);
        $this->assertSame('accepted_exception', $finding->fresh()->current_status);
        $this->assertSame(1, $finding->fresh()->reopened_count);
    }

    public function test_case_subject_leaves_unknown_after_authorization_exists(): void
    {
        $surgery = $this->surgery();
        $this->useAtHospital($surgery, 'SCREW', 2);

        $run1 = $this->audit($surgery);
        $this->assertSame('UNKNOWN', $run1->overall_outcome);
        $finding = $this->finding($surgery, 'AUD-002', 'case');
        $this->assertSame('UNKNOWN', $finding->last_outcome);
        $this->assertPanel(openFail: 0, openUnknown: 1);

        $this->travel(1)->hours();
        $this->authorizeCase($surgery);
        $run2 = $this->audit($surgery);

        $finding->refresh();
        $this->assertSame('NOT_APPLICABLE', $finding->last_outcome);
        $this->assertSame('open', $finding->current_status);
        $this->assertSame($run2->id, $finding->last_run_id);
        $this->assertPanel(openFail: 0, openUnknown: 0);

        $occurrence = FindingOccurrence::where('audit_run_id', $run2->id)->where('finding_id', $finding->id)->sole();
        $this->assertSame('NOT_APPLICABLE', $occurrence->outcome);
        $this->assertSame('info', $occurrence->severity);
        $this->assertSame('AUD-002', $occurrence->rule_key);
        $this->assertSame('case', $occurrence->subject_key);
        $this->assertSame('1.0.0', $occurrence->rule_version);
        $this->assertSame($finding->last_input_fingerprint, $occurrence->input_fingerprint);
        $this->assertStringContainsString('deixou de ser avaliado', $occurrence->explanation);

        // Não altera o resultado geral nem a versão das regras.
        $this->assertSame('PASS', $run2->overall_outcome);
        $this->assertSame('1.0.0', $run2->rule_set_version);

        // A trilha conta todas as ocorrências gravadas.
        $trail = SecurityAuditEvent::where('action', 'audit_run.completed')->where('subject_id', (string) $run2->id)->sole();
        $this->assertSame($run2->occurrences->count(), $trail->payload['occurrences_count']);
    }

    public function test_product_with_reversed_consumption_leaves_fail(): void
    {
        $surgery = $this->caseWithUnauthorizedConsumption();
        $this->audit($surgery);
        $finding = $this->finding($surgery, 'AUD-002', 'product:EXTRA');
        $this->assertPanel(openFail: 1, openUnknown: 0);

        $this->travel(1)->hours();
        $this->reverseCase($surgery, 'EXTRA');
        $run = $this->audit($surgery);

        $finding->refresh();
        $this->assertSame('NOT_APPLICABLE', $finding->last_outcome);
        $this->assertSame('open', $finding->current_status);
        $this->assertSame(1, $run->occurrences->where('finding_id', $finding->id)->count());
        $this->assertSame('PASS', $run->overall_outcome);
        $this->assertPanel(openFail: 0, openUnknown: 0);
    }

    public function test_billed_product_stays_in_fail_while_the_next_invoice_is_incomplete(): void
    {
        $billing = ['billing_applicable' => true];
        $surgery = $this->surgery();
        $this->authorizeCase($surgery);
        $this->useAtHospital($surgery, 'SCREW', 2);
        $v1 = $this->bill($surgery, 'SCREW', '5');
        $this->audit($surgery, $billing);

        $product = $this->finding($surgery, 'AUD-003', 'product:SCREW');
        $this->assertSame('FAIL', $product->last_outcome);
        $this->assertPanel(openFail: 1, openUnknown: 0, amounts: ['BRL' => '300.0000']);

        // Fatura seguinte incompleta: a regra não concluiu, então o produto não é tocado.
        $this->travel(1)->hours();
        $v2  = $this->bill($surgery, 'SCREW', '5', $v1, 'incomplete');
        $run = $this->audit($surgery, $billing);

        $this->assertUntouched($product, $run);
        $case = $this->finding($surgery, 'AUD-003', 'case');
        $this->assertSame('UNKNOWN', $case->last_outcome);
        $this->assertSame('FAIL', $product->fresh()->last_outcome);
        $this->assertPanel(openFail: 1, openUnknown: 1, amounts: ['BRL' => '300.0000']);

        // Dados completos e sem divergência.
        $this->travel(1)->hours();
        $this->bill($surgery, 'SCREW', '2', $v2);
        $run = $this->audit($surgery, $billing);

        $this->assertSame('PASS', $product->fresh()->last_outcome);
        $this->assertSame('NOT_APPLICABLE', $case->fresh()->last_outcome);
        $this->assertSame('PASS', $run->overall_outcome);
        $this->assertPanel(openFail: 0, openUnknown: 0, amounts: []);
    }

    public function test_consumed_product_stays_in_fail_while_consumption_is_incomplete(): void
    {
        $surgery = $this->surgery();
        $this->authorizeCase($surgery);
        $this->useAtHospital($surgery, 'SCREW', 6);
        $this->audit($surgery);
        $product = $this->finding($surgery, 'AUD-002', 'product:SCREW');
        $this->assertSame('FAIL', $product->last_outcome);

        $this->travel(1)->hours();
        $run = $this->audit($surgery, ['consumption_complete' => false]);

        $this->assertUntouched($product, $run);
        $case = $this->finding($surgery, 'AUD-002', 'case');
        $this->assertSame('UNKNOWN', $case->last_outcome);
        $this->assertSame('UNKNOWN', $run->overall_outcome);
        // UNKNOWN de "case" em AUD-002 e AUD-004.
        $this->assertPanel(openFail: 1, openUnknown: 2);

        $this->travel(1)->hours();
        $this->authorizeCase($surgery, 6);
        $run = $this->audit($surgery);

        $this->assertSame('PASS', $product->fresh()->last_outcome);
        $this->assertSame('NOT_APPLICABLE', $case->fresh()->last_outcome);
        $this->assertSame('PASS', $run->overall_outcome);
        $this->assertPanel(openFail: 0, openUnknown: 0);
    }

    public function test_product_in_unknown_is_also_kept_while_the_rule_has_no_data(): void
    {
        $billing = ['billing_applicable' => true];
        $surgery = $this->surgery();
        $this->authorizeCase($surgery);
        $this->useAtHospital($surgery, 'SCREW', 2);
        $v1 = $this->bill($surgery, 'SCREW', '1', currencies: ['BRL', 'USD']);
        $this->audit($surgery, $billing);
        $product = $this->finding($surgery, 'AUD-003', 'product:SCREW');
        $this->assertSame('UNKNOWN', $product->last_outcome);

        $this->travel(1)->hours();
        $this->bill($surgery, 'SCREW', '1', $v1, 'incomplete');
        $run = $this->audit($surgery, $billing);

        $this->assertUntouched($product, $run);
    }

    public function test_rule_not_applicable_to_the_case_releases_its_products(): void
    {
        $surgery = $this->caseWithUnauthorizedConsumption();
        $this->bill($surgery, 'EXTRA', '3');
        $this->audit($surgery, ['billing_applicable' => true]);
        $product = $this->finding($surgery, 'AUD-003', 'product:EXTRA');
        $this->assertSame('FAIL', $product->last_outcome);

        $this->travel(1)->hours();
        $this->audit($surgery, ['billing_applicable' => false]);

        $this->assertSame('NOT_APPLICABLE', $product->fresh()->last_outcome);
    }

    public function test_subject_no_longer_evaluated_keeps_the_review_status(): void
    {
        $surgery = $this->caseWithUnauthorizedConsumption();
        $this->audit($surgery);
        $finding = $this->finding($surgery, 'AUD-002', 'product:EXTRA');
        $this->close($finding, 'accepted_exception');

        $this->travel(1)->hours();
        $this->reverseCase($surgery, 'EXTRA');
        $this->audit($surgery);

        $finding->refresh();
        $this->assertSame('NOT_APPLICABLE', $finding->last_outcome);
        $this->assertSame('accepted_exception', $finding->current_status);
        $this->assertSame(0, $finding->reopened_count);

        // Voltou a falhar com fato novo: reabre o mesmo achado.
        $this->travel(1)->hours();
        $this->useAtHospital($surgery, 'EXTRA', 1);
        $this->audit($surgery);

        $finding->refresh();
        $this->assertSame('FAIL', $finding->last_outcome);
        $this->assertSame('open', $finding->current_status);
        $this->assertSame(1, $finding->reopened_count);
    }

    public function test_subject_that_fails_again_updates_the_same_finding(): void
    {
        $surgery = $this->caseWithUnauthorizedConsumption();
        $this->audit($surgery);
        $finding = $this->finding($surgery, 'AUD-002', 'product:EXTRA');

        $this->travel(1)->hours();
        $this->reverseCase($surgery, 'EXTRA');
        $this->audit($surgery);
        $this->assertSame('NOT_APPLICABLE', $finding->fresh()->last_outcome);

        $this->travel(1)->hours();
        $this->useAtHospital($surgery, 'EXTRA', 3);
        $run = $this->audit($surgery);

        $this->assertTrue($finding->is($this->finding($surgery, 'AUD-002', 'product:EXTRA')));
        $finding->refresh();
        $this->assertSame('FAIL', $finding->last_outcome);
        $this->assertSame($run->id, $finding->last_run_id);
        $this->assertSame(3, $finding->occurrences()->count());
        $this->assertPanel(openFail: 1, openUnknown: 0);
    }

    public function test_potential_amount_leaves_the_panel_with_the_subject(): void
    {
        $surgery = $this->caseWithUnauthorizedConsumption();
        $v1 = $this->bill($surgery, 'EXTRA', '3');
        $this->audit($surgery, ['billing_applicable' => true]);

        $finding = $this->finding($surgery, 'AUD-003', 'product:EXTRA');
        $this->assertSame('FAIL', $finding->last_outcome);
        $this->assertPanel(openFail: 2, openUnknown: 0, amounts: ['BRL' => '200.0000']);

        $this->travel(1)->hours();
        $this->bill($surgery, 'SCREW', '2', $v1);
        $this->audit($surgery, ['billing_applicable' => true]);

        $this->assertSame('NOT_APPLICABLE', $finding->fresh()->last_outcome);
        $this->assertPanel(openFail: 1, openUnknown: 0, amounts: []);
    }

    public function test_audit_of_one_surgery_does_not_touch_findings_of_another(): void
    {
        $other = $this->caseWithUnauthorizedConsumption();
        $otherRun = $this->audit($other);
        $finding = $this->finding($other, 'AUD-002', 'product:EXTRA');

        $surgery = $this->surgery();
        $this->authorizeCase($surgery);
        $this->audit($surgery);

        $finding->refresh();
        $this->assertSame('FAIL', $finding->last_outcome);
        $this->assertSame($otherRun->id, $finding->last_run_id);
    }

    private function line(string $code, int $quantity): array
    {
        return [
            'product_template_id' => $this->catalog[$code]['product']->id,
            'device_lot_id'       => $this->catalog[$code]['lot']->id,
            'quantity'            => $quantity,
        ];
    }

    private function surgery(): Surgery
    {
        return Surgery::factory()->create(['paciente' => 'P-FL', 'procedimento' => 'Osteossíntese Sintética', 'plano_saude' => 'Convênio Demo']);
    }

    /** Guia de SCREW; EXTRA consumido sem autorização (AUD-002 FAIL em product:EXTRA). */
    private function caseWithUnauthorizedConsumption(): Surgery
    {
        $surgery = $this->surgery();
        $this->authorizeCase($surgery);
        $this->useAtHospital($surgery, 'SCREW', 2);
        $this->useAtHospital($surgery, 'EXTRA', 1);

        return $surgery;
    }

    private function authorizeCase(Surgery $surgery, int $quantity = 4): void
    {
        $service = app(AuthorizationService::class);
        $auth = $service->store($surgery, [
            'plano_saude'        => 'Convênio Demo',
            'codigo_autorizacao' => "GUIA-FL-{$surgery->id}",
            'status'             => 'recebida',
        ], [[
            'product_template_id'   => $this->catalog['SCREW']['product']->id,
            'codigo_produto'        => 'SCREW',
            'descricao_produto'     => 'Produto SCREW',
            'quantidade_autorizada' => $quantity,
            'coberto'               => true,
        ]]);
        $service->confirm($auth, 'complete', now()->utc(), 'Complemento da guia');
    }

    private function useAtHospital(Surgery $surgery, string $code, int $quantity): void
    {
        $workflow = app(CaseCustodyWorkflowService::class);
        $workflow->dispatchToCase($surgery, $this->warehouse, $this->transit, [$this->line($code, $quantity)]);
        $workflow->receiveAtHospital($surgery, $this->transit, $this->hospitalCase, [$this->line($code, $quantity)]);
        $workflow->recordConsumption($surgery, $this->hospitalCase, [$this->line($code, $quantity) + ['disposition' => 'used']]);
    }

    /** Estorna consumo, recebimento e expedição do produto, do último para o primeiro. */
    private function reverseCase(Surgery $surgery, string $code): void
    {
        $events = CustodyEvent::where('surgery_id', $surgery->id)
            ->whereHas('lines', fn ($q) => $q->where('product_template_id', $this->catalog[$code]['product']->id))
            ->orderByDesc('id')
            ->get();

        foreach ($events as $event) {
            app(CaseCustodyWorkflowService::class)->reverseEvent($event, 'Registro lançado na cirurgia errada.');
        }
    }

    /** @param list<string> $currencies uma linha de cobrança por moeda */
    private function bill(
        Surgery $surgery,
        string $code,
        string $quantity,
        ?BillingObservation $supersedes = null,
        string $completeness = 'complete',
        array $currencies = ['BRL'],
    ): BillingObservation {
        $lines = array_map(fn (string $currency) => [
            'product_template_id' => $this->catalog[$code]['product']->id,
            'product_ref'         => $code,
            'business_line_key'   => "BL-{$code}-{$currency}",
            'quantity'            => $quantity,
            'uom'                 => 'EA',
            'unit_price'          => '100.00',
            'currency'            => $currency,
        ], $currencies);

        return app(BillingObservationService::class)->recordRevision(
            $surgery,
            "FAT-FL-{$surgery->id}",
            $lines,
            completenessStatus: $completeness,
            supersedes: $supersedes,
            revisionReason: $supersedes ? 'Revisão da fatura.' : null,
            observedAt: now()->utc(),
        );
    }

    /** O achado continua como estava antes da execução, sem ocorrência nela. */
    private function assertUntouched(Finding $before, AuditRun $run): void
    {
        $fields = ['current_status', 'last_outcome', 'severity', 'last_run_id', 'last_input_fingerprint', 'reopened_count'];
        $this->assertSame($before->only($fields), $before->fresh()->only($fields));
        $this->assertFalse(FindingOccurrence::where('audit_run_id', $run->id)->where('finding_id', $before->id)->exists());
    }

    private function audit(Surgery $surgery, array $policy = []): AuditRun
    {
        return app(DeterministicAuditEngineService::class)->runForSurgery(
            surgery: $surgery,
            trigger: 're_audit',
            policy: $policy + ['require_evidence' => false, 'billing_applicable' => false],
        );
    }

    private function finding(Surgery $surgery, string $rule, string $subject): Finding
    {
        return Finding::where('surgery_id', $surgery->id)->where('rule_key', $rule)->where('subject_key', $subject)->sole();
    }

    private function close(Finding $finding, string $resolutionType): void
    {
        $evidence = app(EvidenceService::class)->storeRawContent(
            "%PDF-1.4 Evidencia sintetica {$finding->id}-{$finding->reopened_count}",
            'justificativa.pdf',
            'pdf',
            'application/pdf',
        );
        $service = app(FindingReviewService::class);
        $resolution = $service->proposeResolution($finding, $this->author, $resolutionType, 'Justificativa sintética documentada.', $evidence);
        $service->reviewResolution($resolution, $this->reviewer, 'approved', 'Conferido pela auditoria.');
    }

    /** Os contadores do painel e os da tela de Achados precisam concordar. */
    private function assertPanel(int $openFail, int $openUnknown, ?array $amounts = null): void
    {
        Sanctum::actingAs($this->reviewer);

        $metrics = $this->getJson('/api/dashboard/audit-metrics?period=all')
            ->assertOk()
            ->assertJsonPath('open_fail', $openFail)
            ->assertJsonPath('open_unknown', $openUnknown);
        if ($amounts !== null) {
            $this->assertSame($amounts, $metrics->json('potential_amount_by_currency'));
        }

        $this->getJson('/api/findings')
            ->assertOk()
            ->assertJsonPath('summary.open_fail', $openFail)
            ->assertJsonPath('summary.open_unknown', $openUnknown);

        $this->actingAs($this->author);
    }
}
