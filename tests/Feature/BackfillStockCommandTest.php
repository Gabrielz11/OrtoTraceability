<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\IdempotencyRecord;
use App\Modules\Traceability\Domain\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BackfillStockCommandTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;
    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Tenant::ensureDefault();
        $this->b = Tenant::create(['slug' => 'carga-b', 'name' => 'B']);
    }

    private function product(Tenant $tenant, string $code, bool $lot = true, bool $serial = false): ProductTemplate
    {
        $product = new ProductTemplate([
            'codigo' => $code, 'nome' => $code, 'fabricante' => 'Demo', 'tipo' => 'implante_esteril', 'categoria' => 'trauma',
            'requer_lote' => $lot, 'requer_numero_serie' => $serial,
        ]);
        $product->tenant_id = $tenant->id;
        $product->save();

        return $product;
    }

    private function item(ProductTemplate $product, array $data = []): StockItem
    {
        $item = new StockItem($data + ['product_template_id' => $product->id, 'lote' => 'L-1', 'quantidade' => 1, 'status' => 'em_estoque']);
        $item->tenant_id = $product->tenant_id;
        $item->save();

        return $item;
    }

    private function load(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('custody:backfill-stock', $options));

        return Artisan::output();
    }

    private function available(Tenant $tenant): float
    {
        return (float) BalanceProjection::where('tenant_id', $tenant->id)->where('custody_state', 'available')->sum('quantity');
    }

    public function test_loads_each_tenant_once(): void
    {
        $screw = $this->product($this->a, 'PARAF');
        $first = $this->item($screw, ['quantidade' => 20, 'validade' => '2030-01-01']);
        $this->item($screw, ['quantidade' => 2, 'status' => 'reservado', 'validade' => '2030-01-01']);
        $this->item($screw, ['quantidade' => 50, 'status' => 'consumido']);
        $this->item($this->product($this->b, 'PLACA', serial: true), ['numero_serie' => 'SN-1']);

        $this->load(['--tenant' => $this->b->id]);
        $this->assertSame([0.0, 1.0], [$this->available($this->a), $this->available($this->b)]);

        $this->load();
        // A quantidade do item pode mudar depois da carga; ele não entra de novo.
        $first->update(['quantidade' => 3]);
        $this->load();

        $this->assertSame([22.0, 1.0], [$this->available($this->a), $this->available($this->b)]);
        $this->assertSame(3, CustodyEvent::where('source_system', 'backfill')->count());
        $this->assertTrue(IdempotencyRecord::where('idempotency_key', "backfill-stock-item-{$first->id}")->where('tenant_id', $this->a->id)->exists());
        $this->assertSame($this->b->id, (int) DeviceLot::where('tenant_id', $this->b->id)->sole()->tenant_id);
        foreach ([$this->a, $this->b] as $tenant) {
            $this->assertTrue(app(CustodyLedgerService::class)->reconstructBalances($tenant->id)['consistent']);
        }
    }

    public function test_lists_and_skips_incomplete_items_without_inventing_data(): void
    {
        $serial = $this->product($this->a, 'PLACA', serial: true);
        $screw = $this->product($this->a, 'PARAF');
        $skipped = [
            $this->item($screw, ['quantidade' => 0]),
            $this->item($screw, ['lote' => null]),
            $this->item($serial),
            $this->item($serial, ['lote' => null, 'numero_serie' => 'SN-1']),
            $this->item($serial, ['numero_serie' => 'SN-2', 'quantidade' => 2]),
        ];
        $orphan = $this->item($screw);
        DB::table('stock_items')->where('id', $orphan->id)->update(['tenant_id' => null]);
        $this->item($screw, ['lote' => 'L-OK', 'quantidade' => 4, 'validade' => '2030-01-01']);
        $skipped[] = $this->item($screw, ['lote' => 'L-OK', 'quantidade' => 4, 'validade' => '2031-01-01']);

        $output = $this->load();

        foreach ([...$skipped, $orphan] as $item) {
            $this->assertStringContainsString("Item {$item->id} ignorado", $output);
        }
        $this->assertSame([4.0, 1, 1], [$this->available($this->a), CustodyEvent::count(), DeviceLot::count()]);
    }

    public function test_dry_run_reports_and_writes_nothing(): void
    {
        $this->item($this->product($this->a, 'PARAF'), ['quantidade' => 7]);
        $output = $this->load(['--dry-run' => true]);

        $this->assertStringContainsString('1 entrada(s) a registrar', $output);
        $this->assertSame(0, CustodyEvent::count() + DeviceLot::count() + BalanceProjection::count() + IdempotencyRecord::count() + Location::count());
    }

    public function test_an_item_entered_on_screen_is_not_loaded_again(): void
    {
        $product = $this->product($this->a, 'PARAF');
        $this->actingAs(User::factory()->create(['tenant_id' => $this->a->id, 'role' => 'admin']))
            ->post(route('stock.items.store', $product), ['lote' => 'L-1', 'quantidade' => 5])->assertSessionHasNoErrors();
        auth()->forgetUser();

        $this->load();
        $this->assertSame(5.0, $this->available($this->a));
    }

    public function test_unknown_tenant_is_refused(): void
    {
        $this->assertSame(1, Artisan::call('custody:backfill-stock', ['--tenant' => 999]));
    }
}
