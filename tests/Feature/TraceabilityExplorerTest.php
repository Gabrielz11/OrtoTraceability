<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\AuditEngine\Application\Services\DeterministicAuditEngineService;
use App\Modules\Evidence\Application\Services\EvidenceService;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CaseCustodyWorkflowService;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TraceabilityExplorerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
     * AT-26: Busca direta e reversa por lote e número de série com saldos por bucket,
     * timeline cronológica, cirurgias impactadas, evidências, achados e isolamento total entre tenants.
     */
    public function test_at26_reverse_lookup_by_lot_and_serial_with_strict_tenant_isolation(): void
    {
        $tenantA = Tenant::ensureDefault();
        $tenantB = Tenant::create(['slug' => 'tenant-b-exp', 'name' => 'Tenant B Explorer', 'active' => true]);

        $userA = User::factory()->create(['tenant_id' => $tenantA->id, 'role' => 'auditor']);
        $userB = User::factory()->create(['tenant_id' => $tenantB->id, 'role' => 'admin']);

        $t0 = Carbon::parse('2026-12-19 09:00:00', 'UTC');

        // ── Setup Tenant A ───────────────────────────────────────
        $this->actingAs($userA);

        $distA = Organization::create(['code' => 'EXP-DA', 'name' => 'Distribuidor A', 'kind' => 'distributor']);
        $hospA = Organization::create(['code' => 'EXP-HA', 'name' => 'Hospital A', 'kind' => 'hospital']);

        $whA  = Location::create(['organization_id' => $distA->id, 'code' => 'WH-A', 'name' => 'Almoxarifado A', 'kind' => 'warehouse']);
        $trA  = Location::create(['organization_id' => $distA->id, 'code' => 'TR-A', 'name' => 'Trânsito A', 'kind' => 'transit']);
        $hcA  = Location::create(['organization_id' => $hospA->id, 'code' => 'HC-A', 'name' => 'Centro Cirúrgico A', 'kind' => 'hospital_case']);

        $prodA = ProductTemplate::create([
            'codigo'              => 'STEM-A',
            'nome'                => 'Haste Femoral A',
            'fabricante'          => 'DemoMed',
            'tipo'                => 'implante_esteril',
            'categoria'           => 'trauma',
            'requer_lote'         => true,
            'requer_numero_serie' => true,
        ]);

        $lotA = DeviceLot::create([
            'product_template_id' => $prodA->id,
            'lot_code'            => 'L-SHARED-001',
            'expiry_date'         => '2030-05-01',
        ]);

        $serialA = SerializedUnit::create([
            'product_template_id' => $prodA->id,
            'device_lot_id'       => $lotA->id,
            'namespace'           => 'manufacturer_serial',
            'serial_number'       => 'SN-SHARED-999',
        ]);

        $surgeryA = Surgery::factory()->create([
            'tenant_id'    => $tenantA->id,
            'paciente'     => 'P-TENANT-A',
            'procedimento' => 'Prótese de Quadril A',
            'hospital'     => 'Hospital A',
        ]);

        $ledger   = app(CustodyLedgerService::class);
        $workflow = app(CaseCustodyWorkflowService::class);
        $evSvc    = app(EvidenceService::class);

        $ledger->recordReceipt($whA, [[
            'product_template_id' => $prodA->id,
            'device_lot_id'       => $lotA->id,
            'serialized_unit_id'  => $serialA->id,
            'quantity'            => 1,
        ]], idempotencyKey: 'exp-a-rcpt', occurredAt: $t0);

        $workflow->dispatchToCase($surgeryA, $whA, $trA, [[
            'product_template_id' => $prodA->id,
            'device_lot_id'       => $lotA->id,
            'serialized_unit_id'  => $serialA->id,
            'quantity'            => 1,
        ]], occurredAt: $t0->copy()->addMinutes(10));

        $workflow->receiveAtHospital($surgeryA, $trA, $hcA, [[
            'product_template_id' => $prodA->id,
            'device_lot_id'       => $lotA->id,
            'serialized_unit_id'  => $serialA->id,
            'quantity'            => 1,
        ]], occurredAt: $t0->copy()->addMinutes(20));

        $workflow->recordConsumption($surgeryA, $hcA, [[
            'product_template_id' => $prodA->id,
            'device_lot_id'       => $lotA->id,
            'serialized_unit_id'  => $serialA->id,
            'quantity'            => 1,
            'disposition'         => 'used',
        ]], occurredAt: $t0->copy()->addMinutes(40));

        $evA = $evSvc->storeRawContent('Folha sala Tenant A', 'folha_a.txt', 'txt', 'text/plain');
        $evSvc->linkToEntity($evA, 'surgery', $surgeryA->id, 'surgical_sheet');

        // Executa auditoria para gerar achados (ex: UNKNOWN por falta de autorização)
        app(DeterministicAuditEngineService::class)->runForSurgery($surgeryA, $t0->copy()->addHour());

        // ── Setup Tenant B com MESMO lot_code e MESMO serial_number ──
        $this->actingAs($userB);

        $distB = Organization::create(['code' => 'EXP-DB', 'name' => 'Distribuidor B', 'kind' => 'distributor']);
        $whB   = Location::create(['organization_id' => $distB->id, 'code' => 'WH-B', 'name' => 'Almoxarifado B', 'kind' => 'warehouse']);

        $prodB = ProductTemplate::create([
            'codigo'              => 'STEM-B',
            'nome'                => 'Haste Femoral Confidencial B',
            'fabricante'          => 'OtherMed',
            'tipo'                => 'implante_esteril',
            'categoria'           => 'trauma',
            'requer_lote'         => true,
            'requer_numero_serie' => true,
        ]);

        $lotB = DeviceLot::create([
            'product_template_id' => $prodB->id,
            'lot_code'            => 'L-SHARED-001',
            'expiry_date'         => '2030-05-01',
        ]);

        $serialB = SerializedUnit::create([
            'product_template_id' => $prodB->id,
            'device_lot_id'       => $lotB->id,
            'namespace'           => 'manufacturer_serial',
            'serial_number'       => 'SN-SHARED-999',
        ]);

        $ledger->recordReceipt($whB, [[
            'product_template_id' => $prodB->id,
            'device_lot_id'       => $lotB->id,
            'serialized_unit_id'  => $serialB->id,
            'quantity'            => 1,
        ]], idempotencyKey: 'exp-b-rcpt', occurredAt: $t0);

        // ── 1. Tenant A busca por LOTE via API Sanctum ───────────
        Sanctum::actingAs($userA);
        $respLotA = $this->getJson('/api/traceability/explore?q=L-SHARED-001&type=lot')
            ->assertOk()
            ->assertJsonPath('found', true);

        $this->assertCount(1, $respLotA->json('lots'));
        $this->assertSame($lotA->id, $respLotA->json('lots.0.id'));
        $this->assertCount(1, $respLotA->json('impacted_surgeries'));
        $this->assertSame($surgeryA->id, $respLotA->json('impacted_surgeries.0.id'));
        $this->assertCount(4, $respLotA->json('timeline')); // receipt, dispatch, receive, consume
        $this->assertSame('1.0000', $respLotA->json('state_totals.consumed'));
        $this->assertCount(1, $respLotA->json('evidences'));
        $this->assertSame('folha_a.txt', $respLotA->json('evidences.0.original_filename'));
        $this->assertNotEmpty($respLotA->json('findings'));

        // Garante zero vazamento de Tenant B
        $this->assertStringNotContainsString('Confidencial B', $respLotA->getContent());
        $this->assertStringNotContainsString('Almoxarifado B', $respLotA->getContent());

        // ── 2. Tenant A busca por SÉRIE via UI Web ───────────────
        $this->actingAs($userA)
            ->get(route('traceability.explorer', ['q' => 'SN-SHARED-999', 'type' => 'serial']))
            ->assertOk()
            ->assertSee('SN-SHARED-999')
            ->assertSee('Prótese de Quadril A')
            ->assertSee('folha_a.txt')
            ->assertDontSee('Confidencial B')
            ->assertDontSee('Almoxarifado B');

        // ── 3. Tenant B busca o mesmo lote e vê apenas seus dados ─
        Sanctum::actingAs($userB);
        $respLotB = $this->getJson('/api/traceability/explore?q=L-SHARED-001&type=lot')
            ->assertOk()
            ->assertJsonPath('found', true);

        $this->assertCount(1, $respLotB->json('lots'));
        $this->assertSame($lotB->id, $respLotB->json('lots.0.id'));
        $this->assertCount(0, $respLotB->json('impacted_surgeries'));
        $this->assertCount(1, $respLotB->json('timeline'));
        $this->assertSame('1.0000', $respLotB->json('state_totals.available'));
        $this->assertStringNotContainsString('P-TENANT-A', $respLotB->getContent());
        $this->assertStringNotContainsString('folha_a.txt', $respLotB->getContent());

        // ── 4. Código inexistente retorna found = false ──────────
        $this->getJson('/api/traceability/explore?q=LOTE-INEXISTENTE-XYZ')
            ->assertOk()
            ->assertJsonPath('found', false);
    }
}
