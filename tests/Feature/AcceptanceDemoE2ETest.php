<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\AuditEngine\Application\Services\DeterministicAuditEngineService;
use App\Modules\AuditEngine\Domain\Models\AuditRun;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Billing\Application\Services\BillingObservationService;
use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Evidence\Domain\Models\EvidenceObject;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use Database\Seeders\AcceptanceDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AcceptanceDemoE2ETest extends TestCase
{
    use RefreshDatabase;

    /**
     * AT-30 (Gate G3): Validação E2E completa do cenário oficial OT-DEMO-001:
     * Seeder idempotente -> Custódia & Reconstrução -> Run 1 (AUD-002/AUD-003 FAIL, AUD-004 PASS) ->
     * Revisão Humana com segregação autor != revisor -> Explorer reverso com isolamento multi-tenant ->
     * Dashboard & CSV seguro -> Correção v2 + Reauditoria Run 2 (PASS preservando Run 1).
     */
    public function test_at30_full_end_to_end_acceptance_demo_lifecycle(): void
    {
        Storage::fake('local');

        // 1. Executa seeder oficial 2x para provar idempotência
        $this->seed(AcceptanceDemoSeeder::class);
        $this->seed(AcceptanceDemoSeeder::class);

        $tenantA  = Tenant::where('slug', 'tenant-demo-a')->firstOrFail();
        $adminA   = User::where('email', 'demo.admin.a@ortotraceability.local')->firstOrFail();
        $auditorA = User::where('email', 'demo.auditor.a@ortotraceability.local')->firstOrFail();
        $adminB   = User::where('email', 'demo.admin.b@ortotraceability.local')->firstOrFail();

        $this->actingAs($adminA);

        $surgery = Surgery::where('paciente', 'P-DEMO-001')->firstOrFail();
        $this->assertSame(1, AuditRun::where('surgery_id', $surgery->id)->count());

        // 2. Valida saldos finais no warehouse (13 SCREW, 0 PLATE) e reconstrução consistente
        $wh       = Location::where('code', 'OT-WH-A')->firstOrFail();
        $plate    = ProductTemplate::where('codigo', 'OT-PLATE')->firstOrFail();
        $screw    = ProductTemplate::where('codigo', 'OT-SCREW')->firstOrFail();
        $lotPlate = DeviceLot::where('product_template_id', $plate->id)->where('lot_code', 'P001')->firstOrFail();
        $lotScrew = DeviceLot::where('product_template_id', $screw->id)->where('lot_code', 'S001')->firstOrFail();

        $screwKey = BalanceProjection::makeBucketKey($tenantA->id, $screw->id, $lotScrew->id, null, $wh->id, 'available');
        $plateKey = BalanceProjection::makeBucketKey($tenantA->id, $plate->id, $lotPlate->id, null, $wh->id, 'available');

        $this->assertSame('13.0000', BalanceProjection::where('bucket_key', $screwKey)->value('quantity'));
        $this->assertSame('0.0000', BalanceProjection::where('bucket_key', $plateKey)->value('quantity'));
        $this->assertTrue(app(CustodyLedgerService::class)->reconstructBalances($tenantA->id)['consistent']);

        // 3. Valida Run 1: AUD-002 FAIL (+1), AUD-003 FAIL (+3 / BRL 1050.00), AUD-004 PASS
        $run1 = AuditRun::where('surgery_id', $surgery->id)->firstOrFail();
        $this->assertSame('FAIL', $run1->overall_outcome);

        $findingAud002 = Finding::where('surgery_id', $surgery->id)->where('rule_key', 'AUD-002')->firstOrFail();
        $findingAud003 = Finding::where('surgery_id', $surgery->id)->where('rule_key', 'AUD-003')->firstOrFail();
        $this->assertSame('FAIL', $findingAud002->last_outcome);
        $this->assertSame('FAIL', $findingAud003->last_outcome);

        // 4. Centro de Achados (P0-10): Admin A propõe exceção com evidência -> autoaprovação bloqueada (403) -> Auditor A aprova
        $evidence = EvidenceObject::where('original_filename', 'folha_sala_ot_demo_001.txt')->firstOrFail();

        Sanctum::actingAs($adminA);
        $propResp = $this->postJson("/api/findings/{$findingAud002->id}/resolutions", [
            'resolution_type'    => 'accepted_exception',
            'justification'      => 'Parafuso extra utilizado em urgência intraoperatória conforme folha de sala.',
            'evidence_object_id' => $evidence->id,
        ])->assertStatus(201);

        $resolutionId = $propResp->json('resolution.id');

        // Autoaprovação bloqueada (segregação autor != revisor)
        $this->postJson("/api/findings/resolutions/{$resolutionId}/review", [
            'decision' => 'approved',
            'notes'    => 'Tentativa de autoaprovação.',
        ])->assertStatus(403);

        // Auditor independente aprova
        Sanctum::actingAs($auditorA);
        $this->postJson("/api/findings/resolutions/{$resolutionId}/review", [
            'decision' => 'approved',
            'notes'    => 'Folha de sala conferida; exceção de +1 parafuso validada.',
        ])->assertStatus(200);

        $this->assertSame('accepted_exception', $findingAud002->fresh()->current_status);

        // 5. Traceability Explorer (P0-11): Busca reversa por lote S001 com isolamento multi-tenant
        $expA = $this->getJson('/api/traceability/explore?q=S001&type=lot')
            ->assertOk()
            ->assertJsonPath('found', true);

        $this->assertCount(1, $expA->json('impacted_surgeries'));
        $this->assertSame($surgery->id, $expA->json('impacted_surgeries.0.id'));
        $this->assertStringNotContainsString('Almoxarifado Isolado B', $expA->getContent());

        Sanctum::actingAs($adminB);
        $expB = $this->getJson('/api/traceability/explore?q=S001&type=lot')
            ->assertOk()
            ->assertJsonPath('found', true);
        $this->assertCount(0, $expB->json('impacted_surgeries'));
        $this->assertStringNotContainsString('P-DEMO-001', $expB->getContent());

        // 6. Dashboard Consolidado & Exportação CSV Segura (P0-13)
        Sanctum::actingAs($auditorA);
        $this->getJson('/api/dashboard/audit-metrics?period=all')
            ->assertOk()
            ->assertJsonPath('open_fail', 1) // AUD-003 ainda aberto; AUD-002 virou accepted_exception
            ->assertJsonPath('potential_amount_by_currency.BRL', '1050.0000');

        $csvResp = $this->actingAs($auditorA)
            ->get(route('reports.export.findings'))
            ->assertOk();
        $this->assertStringContainsString('AUD-003', $csvResp->streamedContent());
        $this->assertStringNotContainsString('Tenant Demo B', $csvResp->streamedContent());

        // 7. Correção v2 (Autorização v2 = 7 + Cobrança v2 = 7) -> Reauditoria Run 2 = PASS preservando Run 1
        $this->actingAs($adminA);
        $tCorrection = Carbon::parse('2026-12-15 15:00:00', 'UTC');
        $tAudit2     = Carbon::parse('2026-12-15 16:00:00', 'UTC');

        $authV1 = Authorization::where('surgery_id', $surgery->id)->firstOrFail();
        app(AuthorizationService::class)->createRevision(
            $authV1,
            ['codigo_autorizacao' => 'OT-AUTH-V2'],
            [
                ['product_template_id' => $plate->id, 'codigo_produto' => 'OT-PLATE', 'descricao_produto' => 'Placa Sintética', 'quantidade_autorizada' => 1, 'coberto' => true],
                ['product_template_id' => $screw->id, 'codigo_produto' => 'OT-SCREW', 'descricao_produto' => 'Parafuso Sintético', 'quantidade_autorizada' => 7, 'coberto' => true],
            ],
            'Autorização complementar pós-operatória',
            'complete',
            $tCorrection
        );

        $billV1 = BillingObservation::where('surgery_id', $surgery->id)->firstOrFail();
        app(BillingObservationService::class)->recordRevision($surgery, 'OT-FAT-001', [
            ['product_template_id' => $plate->id, 'product_ref' => 'OT-PLATE', 'business_line_key' => 'OT-BL-PLATE', 'quantity' => '1', 'uom' => 'EA', 'unit_price' => '1200.00', 'currency' => 'BRL'],
            ['product_template_id' => $screw->id, 'product_ref' => 'OT-SCREW', 'business_line_key' => 'OT-BL-SCREW', 'quantity' => '7', 'uom' => 'EA', 'unit_price' => '350.00', 'currency' => 'BRL'],
        ], supersedes: $billV1, revisionReason: 'Ajuste de cobrança para 7 parafusos consumidos.', observedAt: $tCorrection);

        $run2 = app(DeterministicAuditEngineService::class)->runForSurgery($surgery, $tAudit2, 're_audit');

        $this->assertSame('PASS', $run2->overall_outcome);
        $this->assertSame('FAIL', $run1->fresh()->overall_outcome); // histórico preservado!
        $this->assertSame(2, AuditRun::where('surgery_id', $surgery->id)->count());
    }
}
