<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\AuditEngine\Application\Services\DeterministicAuditEngineService;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Billing\Application\Services\BillingObservationService;
use App\Modules\Evidence\Application\Services\EvidenceService;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CaseCustodyWorkflowService;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DeterministicAuditEngineIntegratedTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Location $warehouse;
    private Location $transit;
    private Location $hospitalCase;
    private Location $returnInspection;
    private ProductTemplate $plate;
    private ProductTemplate $screw;
    private DeviceLot $lotPlate;
    private DeviceLot $lotScrew;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->tenant = Tenant::ensureDefault();
        $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'admin']);
        $this->actingAs($user);

        $dist = Organization::create(['code' => 'DEMO-D1', 'name' => 'Distribuidor Demo', 'kind' => 'distributor']);
        $hosp = Organization::create(['code' => 'DEMO-H1', 'name' => 'Hospital Demo', 'kind' => 'hospital']);

        $this->warehouse        = Location::create(['organization_id' => $dist->id, 'code' => 'WH-DEMO', 'name' => 'Warehouse', 'kind' => 'warehouse']);
        $this->transit          = Location::create(['organization_id' => $dist->id, 'code' => 'TR-DEMO', 'name' => 'Transit', 'kind' => 'transit']);
        $this->hospitalCase     = Location::create(['organization_id' => $hosp->id, 'code' => 'HC-DEMO', 'name' => 'Hospital Case', 'kind' => 'hospital_case']);
        $this->returnInspection = Location::create(['organization_id' => $dist->id, 'code' => 'RI-DEMO', 'name' => 'Return Inspection', 'kind' => 'return_inspection']);

        $this->plate = ProductTemplate::create([
            'codigo'              => 'PLATE',
            'nome'                => 'Placa Ortopédica Demo',
            'fabricante'          => 'DemoMed',
            'tipo'                => 'implante_esteril',
            'categoria'           => 'trauma',
            'requer_lote'         => true,
            'requer_numero_serie' => false,
        ]);

        $this->screw = ProductTemplate::create([
            'codigo'              => 'SCREW',
            'nome'                => 'Parafuso Ortopédico Demo',
            'fabricante'          => 'DemoMed',
            'tipo'                => 'implante_esteril',
            'categoria'           => 'trauma',
            'requer_lote'         => true,
            'requer_numero_serie' => false,
        ]);

        $this->lotPlate = DeviceLot::create(['product_template_id' => $this->plate->id, 'lot_code' => 'P001', 'expiry_date' => '2030-01-01']);
        $this->lotScrew = DeviceLot::create(['product_template_id' => $this->screw->id, 'lot_code' => 'S001', 'expiry_date' => '2030-01-01']);
    }

    /**
     * AT-19 & AT-21: Cenário completo de 08-acceptance-demo.md (OT-DEMO-001):
     * Divergência (AUD-002 +1, AUD-003 +3 / BRL 1050.00, AUD-004 PASS) -> Reexecução idempotente ->
     * Correção v2 -> Reauditoria PASS preservando histórico.
     */
    public function test_at19_at21_full_acceptance_demo_scenario_determinism_and_reaudit(): void
    {
        $tEvent = Carbon::parse('2026-12-15 10:00:00', 'UTC');
        $tAudit1 = Carbon::parse('2026-12-15 12:00:00', 'UTC');
        $tCorrection = Carbon::parse('2026-12-15 15:00:00', 'UTC');
        $tAudit2 = Carbon::parse('2026-12-15 16:00:00', 'UTC');

        $surgery = Surgery::factory()->create([
            'paciente'     => 'P-DEMO-001',
            'procedimento' => 'OT-DEMO-001 Osteossíntese Sintética',
            'plano_saude'  => 'Convênio Demo',
            'status'       => 'realizada',
            'data_hora'    => $tEvent,
        ]);

        $ledger   = app(CustodyLedgerService::class);
        $workflow = app(CaseCustodyWorkflowService::class);
        $authSvc  = app(AuthorizationService::class);
        $billSvc  = app(BillingObservationService::class);
        $evSvc    = app(EvidenceService::class);
        $engine   = app(DeterministicAuditEngineService::class);

        // 1) Entrada no warehouse: 1 PLATE, 20 SCREW
        $ledger->recordReceipt($this->warehouse, [
            ['product_template_id' => $this->plate->id, 'device_lot_id' => $this->lotPlate->id, 'quantity' => 1],
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 20],
        ], idempotencyKey: 'demo-rcpt-1', occurredAt: $tEvent->copy()->subDays(2));

        // 2) Autorização v1: 1 PLATE, 6 SCREW
        $authV1 = $authSvc->store($surgery, ['plano_saude' => 'Convênio Demo', 'codigo_autorizacao' => 'AUTH-V1', 'status' => 'recebida'], [
            ['product_template_id' => $this->plate->id, 'codigo_produto' => 'PLATE', 'descricao_produto' => 'Placa Demo', 'quantidade_autorizada' => 1, 'coberto' => true],
            ['product_template_id' => $this->screw->id, 'codigo_produto' => 'SCREW', 'descricao_produto' => 'Parafuso Demo', 'quantidade_autorizada' => 6, 'coberto' => true],
        ]);
        $authSvc->confirm($authV1, 'complete', $tEvent->copy()->subDay());

        // 3) Expedição (1 PLATE, 10 SCREW) + Recebimento hospital (1 PLATE, 10 SCREW)
        $workflow->dispatchToCase($surgery, $this->warehouse, $this->transit, [
            ['product_template_id' => $this->plate->id, 'device_lot_id' => $this->lotPlate->id, 'quantity' => 1],
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 10],
        ], occurredAt: $tEvent->copy()->subHours(3));

        $workflow->receiveAtHospital($surgery, $this->transit, $this->hospitalCase, [
            ['product_template_id' => $this->plate->id, 'device_lot_id' => $this->lotPlate->id, 'quantity' => 1],
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 10],
        ], occurredAt: $tEvent->copy()->subHours(2));

        // 4) Consumo confirmado (1 PLATE, 7 SCREW)
        $workflow->recordConsumption($surgery, $this->hospitalCase, [
            ['product_template_id' => $this->plate->id, 'device_lot_id' => $this->lotPlate->id, 'quantity' => 1, 'disposition' => 'used'],
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 7, 'disposition' => 'used'],
        ], occurredAt: $tEvent);

        // 5) Devolução (3 SCREW) + Inspeção aprovada (3 SCREW)
        $workflow->recordReturn($surgery, $this->hospitalCase, $this->returnInspection, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 3],
        ], occurredAt: $tEvent->copy()->addMinutes(30));

        $workflow->inspectReturn($surgery, $this->returnInspection, $this->warehouse, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 3],
        ], true, 'Inspeção aprovada — embalagem íntegra.', occurredAt: $tEvent->copy()->addMinutes(45));

        // Confere saldos finais esperados: warehouse 13 SCREW / 0 PLATE, reconstrução consistente
        $whScrewKey = BalanceProjection::makeBucketKey($this->tenant->id, $this->screw->id, $this->lotScrew->id, null, $this->warehouse->id, 'available');
        $whPlateKey = BalanceProjection::makeBucketKey($this->tenant->id, $this->plate->id, $this->lotPlate->id, null, $this->warehouse->id, 'available');
        $this->assertSame('13.0000', BalanceProjection::where('bucket_key', $whScrewKey)->value('quantity'));
        $this->assertSame('0.0000', BalanceProjection::where('bucket_key', $whPlateKey)->value('quantity'));
        $this->assertTrue($ledger->reconstructBalances($this->tenant->id)['consistent']);

        // 6) Cobrança observada v1: 1 PLATE (1200.00) e 10 SCREW (350.00) em BRL
        $billV1 = $billSvc->recordRevision($surgery, 'FAT-DEMO-001', [
            ['product_template_id' => $this->plate->id, 'product_ref' => 'PLATE', 'business_line_key' => 'BL-PLATE-1', 'quantity' => '1', 'uom' => 'EA', 'unit_price' => '1200.00', 'currency' => 'BRL'],
            ['product_template_id' => $this->screw->id, 'product_ref' => 'SCREW', 'business_line_key' => 'BL-SCREW-1', 'quantity' => '10', 'uom' => 'EA', 'unit_price' => '350.00', 'currency' => 'BRL'],
        ], observedAt: $tEvent->copy()->addHour());

        // 7) Evidência privada vinculada ao caso
        $ev = $evSvc->storeRawContent('Folha de sala sintética OT-DEMO-001', 'folha_sala.txt', 'txt', 'text/plain');
        $evSvc->linkToEntity($ev, 'surgery', $surgery->id, 'consumption_sheet');

        // 8) Execução Auditoria Run 1
        $run1 = $engine->runForSurgery($surgery, $tAudit1, 'on_demand');
        $this->assertSame('FAIL', $run1->overall_outcome);

        $aud002Screw = $run1->occurrences->first(fn ($o) => $o->rule_key === 'AUD-002' && $o->subject_key === 'product:SCREW');
        $aud003Screw = $run1->occurrences->first(fn ($o) => $o->rule_key === 'AUD-003' && $o->subject_key === 'product:SCREW');
        $aud004Screw = $run1->occurrences->first(fn ($o) => $o->rule_key === 'AUD-004' && $o->subject_key === 'product:SCREW');
        $aud007      = $run1->occurrences->firstWhere('rule_key', 'AUD-007');
        $aud009      = $run1->occurrences->firstWhere('rule_key', 'AUD-009');

        $this->assertSame('FAIL', $aud002Screw->outcome);
        $this->assertSame('1.0000', $aud002Screw->delta_value);

        $this->assertSame('FAIL', $aud003Screw->outcome);
        $this->assertSame('3.0000', $aud003Screw->delta_value);
        $this->assertSame('1050.0000', (string) $aud003Screw->potential_amount);
        $this->assertSame('BRL', $aud003Screw->currency);

        $this->assertSame('PASS', $aud004Screw->outcome);
        $this->assertSame('0.0000', $aud004Screw->delta_value);
        $this->assertSame('PASS', $aud007->outcome);
        $this->assertSame('PASS', $aud009->outcome);

        // AT-21: Reexecução com mesmo snapshot/referência é 100% determinística e não duplica Findings
        $findingsBefore = Finding::count();
        $run1Replay = $engine->runForSurgery($surgery, $tAudit1, 're_audit');
        $this->assertSame($run1->input_snapshot_hash, $run1Replay->input_snapshot_hash);
        $this->assertSame($findingsBefore, Finding::count());

        // 9) Correção: Autorização v2 (7 SCREW) + Cobrança v2 (7 SCREW) -> Reauditoria PASS
        $authSvc->createRevision($authV1, ['codigo_autorizacao' => 'AUTH-V2'], [
            ['product_template_id' => $this->plate->id, 'codigo_produto' => 'PLATE', 'descricao_produto' => 'Placa Demo', 'quantidade_autorizada' => 1, 'coberto' => true],
            ['product_template_id' => $this->screw->id, 'codigo_produto' => 'SCREW', 'descricao_produto' => 'Parafuso Demo', 'quantidade_autorizada' => 7, 'coberto' => true],
        ], 'Autorização complementar v2 com evidência.', 'complete', $tCorrection);

        $billSvc->recordRevision($surgery, 'FAT-DEMO-001', [
            ['product_template_id' => $this->plate->id, 'product_ref' => 'PLATE', 'business_line_key' => 'BL-PLATE-1', 'quantity' => '1', 'uom' => 'EA', 'unit_price' => '1200.00', 'currency' => 'BRL'],
            ['product_template_id' => $this->screw->id, 'product_ref' => 'SCREW', 'business_line_key' => 'BL-SCREW-1', 'quantity' => '7', 'uom' => 'EA', 'unit_price' => '350.00', 'currency' => 'BRL'],
        ], supersedes: $billV1, revisionReason: 'Ajuste de cobrança para 7 parafusos consumidos.', observedAt: $tCorrection);

        $run2 = $engine->runForSurgery($surgery, $tAudit2, 're_audit');
        $this->assertSame('PASS', $run2->overall_outcome);
        $this->assertSame('PASS', $run2->occurrences->first(fn ($o) => $o->rule_key === 'AUD-002' && $o->subject_key === 'product:SCREW')->outcome);
        $this->assertSame('PASS', $run2->occurrences->first(fn ($o) => $o->rule_key === 'AUD-003' && $o->subject_key === 'product:SCREW')->outcome);

        // Histórico do Run 1 preservado intacto
        $this->assertSame('FAIL', $run1->fresh()->overall_outcome);
    }

    /**
     * AT-20 & AT-23: Cenário com informações insuficientes (UNKNOWN), cenário NOT_APPLICABLE
     * e regras AUD-008 / AUD-010 (mapeamento ausente e duplicidade de cobrança).
     */
    public function test_at20_at23_unknown_not_applicable_and_additional_rules(): void
    {
        $engine  = app(DeterministicAuditEngineService::class);
        $authSvc = app(AuthorizationService::class);
        $billSvc = app(BillingObservationService::class);
        $refTime = Carbon::parse('2026-12-16 12:00:00', 'UTC');

        // 1) Cenário com informações insuficientes (sem autorização + retorno incompleto) -> UNKNOWN
        $incompleteCase = Surgery::factory()->create(['procedimento' => 'Caso Incompleto', 'status' => 'realizada']);
        $runUnknown = $engine->runForSurgery($incompleteCase, $refTime, 'on_demand', [
            'return_complete'  => false,
            'require_evidence' => false,
        ]);

        $this->assertSame('UNKNOWN', $runUnknown->occurrences->firstWhere('rule_key', 'AUD-002')->outcome);
        $this->assertSame('UNKNOWN', $runUnknown->occurrences->firstWhere('rule_key', 'AUD-004')->outcome);
        $this->assertNotEmpty($runUnknown->occurrences->firstWhere('rule_key', 'AUD-004')->missing_inputs);

        // 2) Cenário com regras NOT_APPLICABLE (particular sem convênio, sem cobrança e sem evidência exigida)
        $naCase = Surgery::factory()->create(['procedimento' => 'Caso Particular N/A', 'status' => 'realizada']);
        $authNa = $authSvc->store($naCase, ['plano_saude' => 'Particular', 'status' => 'nao_recebida']);
        $authSvc->confirm($authNa, 'not_applicable', $refTime->copy()->subHour());

        $runNa = $engine->runForSurgery($naCase, $refTime, 'on_demand', [
            'billing_applicable' => false,
            'require_evidence'   => false,
        ]);

        $this->assertSame('NOT_APPLICABLE', $runNa->occurrences->firstWhere('rule_key', 'AUD-002')->outcome);
        $this->assertSame('NOT_APPLICABLE', $runNa->occurrences->firstWhere('rule_key', 'AUD-003')->outcome);
        $this->assertSame('NOT_APPLICABLE', $runNa->occurrences->firstWhere('rule_key', 'AUD-007')->outcome);
        $this->assertSame('NOT_APPLICABLE', $runNa->occurrences->firstWhere('rule_key', 'AUD-009')->outcome);

        // 3) AUD-008 (produto não mapeado -> UNKNOWN) e AUD-010 (business_line_key duplicado -> FAIL)
        $dupBillCase = Surgery::factory()->create(['procedimento' => 'Caso Cobrança Duplicada', 'status' => 'realizada']);
        $billSvc->recordRevision($dupBillCase, 'FAT-DUP-01', [
            ['product_template_id' => null, 'product_ref' => 'UNMAPPED-SKU', 'business_line_key' => 'DUP-KEY-1', 'quantity' => '1', 'uom' => 'EA', 'unit_price' => '100.00', 'currency' => 'BRL'],
            ['product_template_id' => null, 'product_ref' => 'UNMAPPED-SKU', 'business_line_key' => 'DUP-KEY-1', 'quantity' => '1', 'uom' => 'EA', 'unit_price' => '100.00', 'currency' => 'BRL'],
        ], observedAt: $refTime->copy()->subMinutes(10));

        $runDup = $engine->runForSurgery($dupBillCase, $refTime, 'on_demand', ['require_evidence' => false]);
        $this->assertSame('UNKNOWN', $runDup->occurrences->firstWhere('rule_key', 'AUD-008')->outcome);
        $this->assertSame('FAIL', $runDup->occurrences->firstWhere('rule_key', 'AUD-010')->outcome);
    }
}
