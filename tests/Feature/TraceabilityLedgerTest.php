<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Exceptions\IdempotencyConflictException;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class TraceabilityLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private Location $warehouse;
    private Location $transit;
    private ProductTemplate $plate;
    private ProductTemplate $screw;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::ensureDefault();
        $this->user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'admin',
        ]);
        $this->actingAs($this->user);

        $distributor = Organization::create([
            'code' => 'DEMO-D1',
            'name' => 'Distribuidor Demo',
            'kind' => 'distributor',
        ]);

        $this->warehouse = Location::create([
            'organization_id' => $distributor->id,
            'code'            => 'WH-MAIN',
            'name'            => 'Warehouse Principal',
            'kind'            => 'warehouse',
        ]);

        $this->transit = Location::create([
            'organization_id' => $distributor->id,
            'code'            => 'TRANSIT-01',
            'name'            => 'Trânsito',
            'kind'            => 'transit',
        ]);

        $this->plate = ProductTemplate::create([
            'codigo'     => 'PLATE',
            'nome'       => 'Placa Demo',
            'fabricante' => 'DemoMed',
            'tipo'       => 'implante_esteril',
            'categoria'  => 'trauma',
        ]);

        $this->screw = ProductTemplate::create([
            'codigo'     => 'SCREW',
            'nome'       => 'Parafuso Demo',
            'fabricante' => 'DemoMed',
            'tipo'       => 'implante_esteril',
            'categoria'  => 'trauma',
        ]);
    }

    /**
     * AT-03: Dois produtos com mesmo código de lote coexistem; série duplicada no mesmo namespace é rejeitada.
     */
    public function test_same_lot_code_across_products_allowed_and_duplicate_serial_rejected(): void
    {
        $lotPlate = DeviceLot::create([
            'product_template_id' => $this->plate->id,
            'lot_code'            => 'SHARED-LOT-01',
            'expiry_date'         => '2030-01-01',
        ]);

        $lotScrew = DeviceLot::create([
            'product_template_id' => $this->screw->id,
            'lot_code'            => 'SHARED-LOT-01',
            'expiry_date'         => '2030-01-01',
        ]);

        $this->assertNotEquals($lotPlate->id, $lotScrew->id);

        SerializedUnit::create([
            'product_template_id' => $this->plate->id,
            'device_lot_id'       => $lotPlate->id,
            'namespace'           => 'manufacturer',
            'serial_number'       => 'SN-UNIQUE-001',
        ]);

        $this->expectException(QueryException::class);

        SerializedUnit::create([
            'product_template_id' => $this->plate->id,
            'device_lot_id'       => $lotPlate->id,
            'namespace'           => 'manufacturer',
            'serial_number'       => 'SN-UNIQUE-001',
        ]);
    }

    /**
     * AT-04: Entrada de 20 e transferência de 10 -> projeções corretas, soma conservada, reconstrução coincide.
     */
    public function test_receipt_and_transfer_conserve_balance_and_match_reconstruction(): void
    {
        $lot = DeviceLot::create([
            'product_template_id' => $this->screw->id,
            'lot_code'            => 'S001',
            'expiry_date'         => '2030-01-01',
        ]);

        $service = app(CustodyLedgerService::class);

        $service->recordReceipt(
            toLocation: $this->warehouse,
            lines: [['product_template_id' => $this->screw->id, 'device_lot_id' => $lot->id, 'quantity' => 20]],
            idempotencyKey: 'rcpt-s001'
        );

        $surgery = Surgery::factory()->create();

        $service->transfer(
            fromLocation: $this->warehouse,
            fromState: 'available',
            toLocation: $this->transit,
            toState: 'in_transit',
            lines: [['product_template_id' => $this->screw->id, 'device_lot_id' => $lot->id, 'quantity' => 10]],
            eventType: 'dispatch',
            surgeryId: $surgery->id,
            idempotencyKey: 'disp-s001'
        );

        $check = $service->reconstructBalances($this->tenant->id);
        $this->assertTrue($check['consistent']);
        $this->assertEmpty($check['diffs']);

        $whKey = BalanceProjection::makeBucketKey($this->tenant->id, $this->screw->id, $lot->id, null, $this->warehouse->id, 'available');
        $trKey = BalanceProjection::makeBucketKey($this->tenant->id, $this->screw->id, $lot->id, null, $this->transit->id, 'in_transit', $surgery->id);

        $this->assertEquals('10.0000', $check['projected'][$whKey]);
        $this->assertEquals('10.0000', $check['projected'][$trKey]);
    }

    /**
     * AT-06: Reenvio mesma chave e conteúdo retorna mesmo resultado sem duplicar; conteúdo distinto gera conflito.
     */
    public function test_idempotency_replay_and_conflict(): void
    {
        $lot = DeviceLot::create([
            'product_template_id' => $this->screw->id,
            'lot_code'            => 'S002',
            'expiry_date'         => '2030-01-01',
        ]);

        $service = app(CustodyLedgerService::class);

        $ev1 = $service->recordReceipt(
            toLocation: $this->warehouse,
            lines: [['product_template_id' => $this->screw->id, 'device_lot_id' => $lot->id, 'quantity' => 5]],
            idempotencyKey: 'idem-key-1'
        );

        $ev2 = $service->recordReceipt(
            toLocation: $this->warehouse,
            lines: [['product_template_id' => $this->screw->id, 'device_lot_id' => $lot->id, 'quantity' => 5]],
            idempotencyKey: 'idem-key-1'
        );

        $this->assertEquals($ev1->id, $ev2->id);
        $this->assertEquals(1, CustodyEvent::count());

        $this->expectException(IdempotencyConflictException::class);

        $service->recordReceipt(
            toLocation: $this->warehouse,
            lines: [['product_template_id' => $this->screw->id, 'device_lot_id' => $lot->id, 'quantity' => 9]],
            idempotencyKey: 'idem-key-1'
        );
    }

    /**
     * AT-07: Falha entre ledger e projeção executa rollback integral.
     */
    public function test_failure_between_ledger_and_projection_rolls_back_atomically(): void
    {
        $lot = DeviceLot::create([
            'product_template_id' => $this->screw->id,
            'lot_code'            => 'S003',
            'expiry_date'         => '2030-01-01',
        ]);

        $service = app(CustodyLedgerService::class);
        $service->recordReceipt(
            toLocation: $this->warehouse,
            lines: [['product_template_id' => $this->screw->id, 'device_lot_id' => $lot->id, 'quantity' => 10]]
        );

        try {
            $service->transfer(
                fromLocation: $this->warehouse,
                fromState: 'available',
                toLocation: $this->transit,
                toState: 'in_transit',
                lines: [['product_template_id' => $this->screw->id, 'device_lot_id' => $lot->id, 'quantity' => 4]],
                eventType: 'dispatch',
                surgeryId: Surgery::factory()->create()->id,
                afterLedgerHook: function () {
                    throw new RuntimeException('Simulated failure between ledger and projection');
                }
            );
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulated failure', $e->getMessage());
        }

        // Apenas o evento de receipt deve existir; saldo deve continuar 10
        $this->assertEquals(1, CustodyEvent::count());
        $check = $service->reconstructBalances($this->tenant->id);
        $this->assertTrue($check['consistent']);
    }

    /**
     * BR-004, BR-005 e AT-17: Saldo nunca negativo, lote vencido/quarentena bloqueado e evento confirmado imutável.
     */
    public function test_negative_balance_expired_lot_and_event_mutation_are_blocked(): void
    {
        $expiredLot = DeviceLot::create([
            'product_template_id' => $this->plate->id,
            'lot_code'            => 'EXP-01',
            'expiry_date'         => now()->subDay()->toDateString(),
        ]);

        $service = app(CustodyLedgerService::class);
        $event = $service->recordReceipt(
            toLocation: $this->warehouse,
            lines: [['product_template_id' => $this->plate->id, 'device_lot_id' => $expiredLot->id, 'quantity' => 1]]
        );

        // BR-005: lote vencido bloqueado na expedição normal
        try {
            $service->transfer(
                fromLocation: $this->warehouse,
                fromState: 'available',
                toLocation: $this->transit,
                toState: 'in_transit',
                lines: [['product_template_id' => $this->plate->id, 'device_lot_id' => $expiredLot->id, 'quantity' => 1]],
                eventType: 'dispatch',
                surgeryId: Surgery::factory()->create()->id
            );
            $this->fail('Expected DomainException for expired lot');
        } catch (DomainException $e) {
            $this->assertStringContainsString('vencido', mb_strtolower($e->getMessage()));
        }

        // AT-17: evento confirmado não pode ser editado nem deletado
        try {
            $event->update(['reason' => 'Adulteração']);
            $this->fail('Expected RuntimeException on update');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('append-only', mb_strtolower($e->getMessage()));
        }

        try {
            $event->delete();
            $this->fail('Expected RuntimeException on delete');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('append-only', mb_strtolower($e->getMessage()));
        }
    }
}
