<?php

namespace Tests\Feature;

use App\Modules\Traceability\Domain\Models\BalanceProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

class RebuildProjectionsTest extends TestCase
{
    use BuildsCustodyScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustodyScenario();
    }

    private function legacyKey(int $locationId, string $state, ?int $serialId = null): string
    {
        return sprintf('t:%d|p:%d|l:%d|s:%s|loc:%d|st:%s', $this->tenant->id, $this->product->id, $this->lot->id, $serialId ?? 'null', $locationId, $state);
    }

    private function legacyRow(int $locationId, string $state, int $quantity, ?int $serialId = null): void
    {
        DB::table('balance_projections')->insert([
            'tenant_id' => $this->tenant->id, 'bucket_key' => $this->legacyKey($locationId, $state, $serialId),
            'product_template_id' => $this->product->id, 'device_lot_id' => $this->lot->id, 'serialized_unit_id' => $serialId,
            'location_id' => $locationId, 'custody_state' => $state, 'quantity' => $quantity, 'version' => 1,
        ]);
    }

    /** Ajuste 4d: parte de projeções no formato antigo (sem cirurgia) e confere quantidades, chaves e status. */
    public function test_rebuild_converts_legacy_projections_and_resyncs_serial_status(): void
    {
        $other = $this->makeSurgery();
        $unit = $this->makeUnit('SC-SN-1');
        $untouched = $this->makeUnit('SC-SN-2');

        $this->stock(10);
        $this->sendToCase($this->surgery, $this->lines(3));
        $this->sendToCase($other, $this->lines(2));
        $this->workflow->recordConsumption($this->surgery, $this->hospital, $this->lines(1));
        $this->workflow->recordConsumption($other, $this->hospital, $this->lines(2));
        $this->ledger->recordReceipt($this->warehouse, $this->unitLines($unit));
        $this->sendToCase($this->surgery, $this->unitLines($unit));

        // Estado de um banco anterior à Fase 2: uma linha por local, sem cirurgia, e status de série defasado.
        DB::table('balance_projections')->delete();
        $this->legacyRow($this->warehouse->id, 'available', 5);
        $this->legacyRow($this->transit->id, 'in_transit', 0);
        $this->legacyRow($this->hospital->id, 'case_custody', 2);
        $this->legacyRow($this->hospital->id, 'consumed', 3);
        $this->legacyRow($this->hospital->id, 'case_custody', 1, $unit->id);
        DB::table('serialized_units')->where('id', $unit->id)->update(['status' => 'available']);
        DB::table('serialized_units')->where('id', $untouched->id)->update(['status' => 'quarantined']);

        $this->artisan('custody:rebuild-projections')->assertSuccessful();

        $quantity = fn (string $key) => BalanceProjection::where('bucket_key', $key)->value('quantity');

        // Chaves sem escopo de caso continuam idênticas.
        $this->assertSame('5.0000', $quantity($this->legacyKey($this->warehouse->id, 'available')));
        // Os saldos de caso passam a ser um por cirurgia.
        $hospital = $this->hospital->id;
        $this->assertSame('2.0000', $quantity($this->legacyKey($hospital, 'case_custody') . "|c:{$this->surgery->id}"));
        $this->assertSame('1.0000', $quantity($this->legacyKey($hospital, 'consumed') . "|c:{$this->surgery->id}"));
        $this->assertSame('2.0000', $quantity($this->legacyKey($hospital, 'consumed') . "|c:{$other->id}"));
        $this->assertNull($quantity($this->legacyKey($hospital, 'consumed')));

        $this->assertSame('external_custody', $unit->fresh()->status);
        $this->assertSame('quarantined', $untouched->fresh()->status, 'Série sem eventos não é alterada.');
        $this->assertTrue($this->ledger->reconstructBalances($this->tenant->id)['consistent']);
    }

    /** Ajuste 4c */
    public function test_data_migration_does_nothing_without_events(): void
    {
        $this->legacyRow($this->warehouse->id, 'available', 7);

        (require database_path('migrations/2026_12_31_100004_rebuild_balance_projections.php'))->up();

        $this->assertSame(1, BalanceProjection::count());
        $this->assertSame(7.0, $this->balance('available'));
    }
}
