<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CaseCustodyWorkflowService;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CaseCustodyAndReversalTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Location $warehouse;
    private Location $transit;
    private Location $hospitalCase;
    private Location $returnInspection;
    private Location $quarantine;
    private ProductTemplate $screw;
    private ProductTemplate $plate;
    private DeviceLot $lotScrew;
    private DeviceLot $lotPlate;
    private Surgery $surgery;
    private CustodyLedgerService $ledger;
    private CaseCustodyWorkflowService $workflow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::ensureDefault();
        $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'admin']);
        $this->actingAs($user);

        $dist = Organization::create(['code' => 'DEMO-D1', 'name' => 'Distribuidor Demo', 'kind' => 'distributor']);
        $hosp = Organization::create(['code' => 'DEMO-H1', 'name' => 'Hospital Demo', 'kind' => 'hospital']);

        $this->warehouse        = Location::create(['organization_id' => $dist->id, 'code' => 'WH-1', 'name' => 'Warehouse', 'kind' => 'warehouse']);
        $this->transit          = Location::create(['organization_id' => $dist->id, 'code' => 'TR-1', 'name' => 'Trânsito', 'kind' => 'transit']);
        $this->hospitalCase     = Location::create(['organization_id' => $hosp->id, 'code' => 'HC-1', 'name' => 'Caso Hospital', 'kind' => 'hospital_case']);
        $this->returnInspection = Location::create(['organization_id' => $dist->id, 'code' => 'RI-1', 'name' => 'Inspeção Retorno', 'kind' => 'return_inspection']);
        $this->quarantine       = Location::create(['organization_id' => $dist->id, 'code' => 'QR-1', 'name' => 'Quarentena', 'kind' => 'quarantine']);

        $this->screw = ProductTemplate::create(['codigo' => 'SCREW', 'nome' => 'Parafuso Demo', 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma']);
        $this->plate = ProductTemplate::create(['codigo' => 'PLATE', 'nome' => 'Placa Demo', 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma']);

        $this->lotScrew = DeviceLot::create(['product_template_id' => $this->screw->id, 'lot_code' => 'S001', 'expiry_date' => '2030-01-01']);
        $this->lotPlate = DeviceLot::create(['product_template_id' => $this->plate->id, 'lot_code' => 'P001', 'expiry_date' => '2030-01-01']);

        $this->surgery  = Surgery::factory()->create(['procedimento' => 'Osteossíntese Demo', 'status' => 'agendada']);
        $this->ledger   = app(CustodyLedgerService::class);
        $this->workflow = app(CaseCustodyWorkflowService::class);
    }

    /**
     * AT-10: Despacho de 10, recebimento parcial de 6 -> 4 permanecem em trânsito; consumo limitado aos 6 recebidos.
     */
    public function test_partial_receipt_keeps_remainder_in_transit_and_bounds_consumption(): void
    {
        $this->ledger->recordReceipt($this->warehouse, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 20],
        ]);

        $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 10],
        ]);

        $this->workflow->receiveAtHospital($this->surgery, $this->transit, $this->hospitalCase, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 6],
        ]);

        $trKey = BalanceProjection::makeBucketKey($this->tenant->id, $this->screw->id, $this->lotScrew->id, null, $this->transit->id, 'in_transit', $this->surgery->id);
        $hcKey = BalanceProjection::makeBucketKey($this->tenant->id, $this->screw->id, $this->lotScrew->id, null, $this->hospitalCase->id, 'case_custody', $this->surgery->id);

        $this->assertEquals('4.0000', BalanceProjection::where('bucket_key', $trKey)->value('quantity'));
        $this->assertEquals('6.0000', BalanceProjection::where('bucket_key', $hcKey)->value('quantity'));

        // Tentar consumir 7 quando só 6 foram recebidos -> rejeitado (BR-007 / AT-12)
        try {
            $this->workflow->recordConsumption($this->surgery, $this->hospitalCase, [
                ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 7, 'disposition' => 'used'],
            ]);
            $this->fail('Consumo acima da custódia recebida deveria falhar.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Saldo insuficiente', $e->getMessage());
        }
    }

    /**
     * AT-12: Série consumida duas vezes é rejeitada (BR-008).
     */
    public function test_serialized_unit_cannot_be_consumed_twice(): void
    {
        $unit = SerializedUnit::create([
            'product_template_id' => $this->plate->id,
            'device_lot_id'       => $this->lotPlate->id,
            'namespace'           => 'manufacturer',
            'serial_number'       => 'SN-PLATE-001',
        ]);

        $line = ['product_template_id' => $this->plate->id, 'device_lot_id' => $this->lotPlate->id, 'serialized_unit_id' => $unit->id, 'quantity' => 1];

        $this->ledger->recordReceipt($this->warehouse, [$line]);
        $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, [$line]);
        $this->workflow->receiveAtHospital($this->surgery, $this->transit, $this->hospitalCase, [$line]);
        $this->workflow->recordConsumption($this->surgery, $this->hospitalCase, [array_merge($line, ['disposition' => 'used'])]);

        $this->assertEquals('consumed', $unit->fresh()->status);

        $this->expectException(DomainException::class);
        $this->workflow->recordConsumption($this->surgery, $this->hospitalCase, [array_merge($line, ['disposition' => 'used'])]);
    }

    /**
     * AT-13: Retorno passa por inspeção; item aprovado volta ao warehouse (available), item danificado vai para quarentena.
     */
    public function test_return_inspection_routes_damaged_to_quarantine_and_approved_to_available(): void
    {
        $this->ledger->recordReceipt($this->warehouse, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 10],
        ]);
        $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 10],
        ]);
        $this->workflow->receiveAtHospital($this->surgery, $this->transit, $this->hospitalCase, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 10],
        ]);
        $this->workflow->recordConsumption($this->surgery, $this->hospitalCase, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 7, 'disposition' => 'used'],
        ]);

        // Retorno de 3 unidades vai para return_inspection (não disponível ainda!)
        $this->workflow->recordReturn($this->surgery, $this->hospitalCase, $this->returnInspection, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 3],
        ]);

        $whKey = BalanceProjection::makeBucketKey($this->tenant->id, $this->screw->id, $this->lotScrew->id, null, $this->warehouse->id, 'available');
        $qrKey = BalanceProjection::makeBucketKey($this->tenant->id, $this->screw->id, $this->lotScrew->id, null, $this->quarantine->id, 'quarantine');

        // Antes da inspeção, warehouse continua com 0
        $this->assertEquals('0.0000', BalanceProjection::where('bucket_key', $whKey)->value('quantity'));

        // 2 aprovadas voltam ao warehouse; 1 danificada vai para quarentena
        $this->workflow->inspectReturn($this->surgery, $this->returnInspection, $this->warehouse, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 2],
        ], true, 'Embalagem íntegra aprovada na inspeção.');

        $this->workflow->inspectReturn($this->surgery, $this->returnInspection, $this->quarantine, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 1],
        ], false, 'Embalagem violada/danificada — quarentena.');

        $this->assertEquals('2.0000', BalanceProjection::where('bucket_key', $whKey)->value('quantity'));
        $this->assertEquals('1.0000', BalanceProjection::where('bucket_key', $qrKey)->value('quantity'));

        $check = $this->ledger->reconstructBalances($this->tenant->id);
        $this->assertTrue($check['consistent']);
    }

    /**
     * AT-14: Cancelamento após despacho preserva custódia e sinaliza pendência de retorno.
     */
    public function test_cancellation_after_dispatch_preserves_custody_and_flags_pending_return(): void
    {
        $this->ledger->recordReceipt($this->warehouse, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 5],
        ]);
        $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 5],
        ]);

        $result = $this->workflow->cancelSurgeryPreservingCustody($this->surgery, 'Condição clínica do paciente.');

        $this->assertEquals('cancelada', $result['surgery']->status);
        $this->assertTrue($result['has_pending_custody']);
        $this->assertEquals(5.0, $result['pending_in_transit']);
    }

    /**
     * AT-15: Reversão compensatória cria evento reversal sem alterar original e bloqueia reversão se efeito posterior consumiu o saldo.
     */
    public function test_compensating_reversal_preserves_history_and_blocks_incompatible_subsequent_effects(): void
    {
        $this->ledger->recordReceipt($this->warehouse, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 10],
        ]);

        $dispatch = $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 4],
        ]);

        // Reversão válida antes de recebimento: devolve 4 do trânsito para warehouse
        $reversal = $this->workflow->reverseEvent($dispatch, 'Expedição registrada para caso errado.');
        $this->assertEquals('reversal', $reversal->event_type);
        $this->assertEquals($dispatch->id, $reversal->reversal_of_event_id);

        $whKey = BalanceProjection::makeBucketKey($this->tenant->id, $this->screw->id, $this->lotScrew->id, null, $this->warehouse->id, 'available');
        $this->assertEquals('10.0000', BalanceProjection::where('bucket_key', $whKey)->value('quantity'));

        // Dupla reversão do mesmo evento deve ser rejeitada
        try {
            $this->workflow->reverseEvent($dispatch, 'Tentativa de reverter novamente.');
            $this->fail('Dupla reversão deveria falhar.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('já possui uma reversão', $e->getMessage());
        }

        // Novo despacho seguido de recebimento: tentar reverter o despacho agora deve falhar (saldo não está mais em trânsito!)
        $dispatch2 = $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 3],
        ]);
        $this->workflow->receiveAtHospital($this->surgery, $this->transit, $this->hospitalCase, [
            ['product_template_id' => $this->screw->id, 'device_lot_id' => $this->lotScrew->id, 'quantity' => 3],
        ]);

        try {
            $this->workflow->reverseEvent($dispatch2, 'Tentativa incompatível após recebimento.');
            $this->fail('Reversão incompatível após efeito posterior deveria falhar.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Saldo insuficiente', $e->getMessage());
        }

        $check = $this->ledger->reconstructBalances($this->tenant->id);
        $this->assertTrue($check['consistent']);
    }
}
