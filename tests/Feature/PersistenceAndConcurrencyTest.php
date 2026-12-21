<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PersistenceAndConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private Location $warehouse;
    private Location $transit;
    private ProductTemplate $product;
    private DeviceLot $lot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::ensureDefault();
        $this->user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'admin',
        ]);
        $this->actingAs($this->user);

        $org = Organization::create([
            'code' => 'ORG-PERSIST',
            'name' => 'Distribuidor Persistência',
            'kind' => 'distributor',
        ]);

        $this->warehouse = Location::create([
            'organization_id' => $org->id,
            'code'            => 'WH-PERSIST',
            'name'            => 'Warehouse Persistência',
            'kind'            => 'warehouse',
        ]);

        $this->transit = Location::create([
            'organization_id' => $org->id,
            'code'            => 'TR-PERSIST',
            'name'            => 'Transit Persistência',
            'kind'            => 'transit',
        ]);

        $this->product = ProductTemplate::create([
            'codigo'     => 'PERSIST-01',
            'nome'       => 'Implante Persistência',
            'fabricante' => 'DemoMed',
            'tipo'       => 'implante_esteril',
            'categoria'  => 'trauma',
        ]);

        $this->lot = DeviceLot::create([
            'product_template_id' => $this->product->id,
            'lot_code'            => 'LOT-PERSIST-1',
            'expiry_date'         => '2030-01-01',
        ]);
    }

    /**
     * AT-17 (persistência): Triggers SQL bloqueiam UPDATE/DELETE mesmo via Query Builder direto.
     */
    public function test_database_triggers_block_raw_updates_and_deletes_on_append_only_tables(): void
    {
        $service = app(CustodyLedgerService::class);
        $event = $service->recordReceipt(
            toLocation: $this->warehouse,
            lines: [['product_template_id' => $this->product->id, 'device_lot_id' => $this->lot->id, 'quantity' => 5]]
        );

        // Tentativa de UPDATE direto via Query Builder em custody_events
        try {
            DB::table('custody_events')->where('id', $event->id)->update(['reason' => 'Adulterado via SQL']);
            $this->fail('Trigger deveria bloquear UPDATE direto em custody_events.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Append-only violation', $e->getMessage());
        }

        // Tentativa de DELETE direto via Query Builder em custody_events
        try {
            DB::table('custody_events')->where('id', $event->id)->delete();
            $this->fail('Trigger deveria bloquear DELETE direto em custody_events.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Append-only violation', $e->getMessage());
        }

        // Tentativa de UPDATE direto em audit_logs
        $audit = AuditEvent::create([
            'actor_user_id' => $this->user->id,
            'action'        => 'test.event',
            'entity_type'   => 'material',
            'entity_id'     => 1,
        ]);

        try {
            DB::table('audit_logs')->where('id', $audit->id)->update(['action' => 'tampered']);
            $this->fail('Trigger deveria bloquear UPDATE direto em audit_logs.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Append-only violation', $e->getMessage());
        }

        // Tentativa de saldo negativo direto em balance_projections (BR-004)
        $bp = BalanceProjection::first();
        try {
            DB::table('balance_projections')->where('id', $bp->id)->update(['quantity' => -1]);
            $this->fail('Trigger deveria bloquear saldo negativo em balance_projections.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('cannot be negative', $e->getMessage());
        }
    }
}
