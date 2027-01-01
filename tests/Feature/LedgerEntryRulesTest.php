<?php

namespace Tests\Feature;

use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use Closure;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

/** O ledger confere cada linha por conta própria, seja qual for o serviço que o chama. */
class LedgerEntryRulesTest extends TestCase
{
    use BuildsCustodyScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustodyScenario();
    }

    private function assertRefused(string $message, Closure $action): void
    {
        $before = CustodyEvent::count();
        try {
            $action();
            $this->fail("Deveria recusar: {$message}");
        } catch (DomainException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame($before, CustodyEvent::count());
        $this->assertTrue($this->ledger->reconstructBalances($this->tenant->id)['consistent']);
    }

    public function test_lot_and_serial_of_another_product_are_refused_in_every_path(): void
    {
        $other = ProductTemplate::create(['codigo' => 'SC-OUTRO', 'nome' => 'Outro', 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma']);
        $otherLot = DeviceLot::create(['product_template_id' => $other->id, 'lot_code' => 'OUTRO']);
        $unit = $this->makeUnit('SN-1');
        $this->stock(5);

        $wrongLot = [['product_template_id' => $other->id, 'device_lot_id' => $this->lot->id, 'quantity' => 1]];
        $this->assertRefused('não pertence ao produto', fn () => $this->ledger->recordReceipt($this->warehouse, $wrongLot));
        $this->assertRefused('não pertence ao produto', fn () => $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, $wrongLot));

        $wrongSerial = [['product_template_id' => $other->id, 'device_lot_id' => $otherLot->id, 'serialized_unit_id' => $unit->id, 'quantity' => 1]];
        $this->assertRefused('não pertence ao produto', fn () => $this->ledger->recordReceipt($this->warehouse, $wrongSerial));

        $sibling = DeviceLot::create(['product_template_id' => $this->product->id, 'lot_code' => 'SC-L2']);
        $this->assertRefused('não pertence ao lote', fn () => $this->ledger->recordReceipt($this->warehouse, $this->unitLines($unit, ['device_lot_id' => $sibling->id])));
    }

    public function test_lot_of_another_tenant_is_refused(): void
    {
        auth()->forgetUser();
        $tenantB = Tenant::create(['slug' => 'ledger-b', 'name' => 'B']);
        $productB = new ProductTemplate(['codigo' => 'B', 'nome' => 'B', 'fabricante' => 'B', 'tipo' => 'implante_esteril', 'categoria' => 'trauma']);
        $productB->tenant_id = $tenantB->id;
        $productB->save();
        $lotB = DeviceLot::create(['tenant_id' => $tenantB->id, 'product_template_id' => $productB->id, 'lot_code' => 'B']);
        $this->actingAs($this->user);

        $this->assertRefused('Lote não encontrado', fn () => $this->ledger->recordReceipt($this->warehouse, [
            ['product_template_id' => $productB->id, 'device_lot_id' => $lotB->id, 'quantity' => 1],
        ]));
    }

    public function test_a_serial_enters_once_until_its_entry_is_reversed(): void
    {
        $unit = $this->makeUnit('SN-1');
        $line = $this->unitLines($unit);
        $this->assertRefused('mais de uma vez', fn () => $this->ledger->recordReceipt($this->warehouse, [...$line, ...$line]));

        $entry = $this->ledger->recordReceipt($this->warehouse, $line);
        $this->assertRefused('já deu entrada', fn () => $this->ledger->recordReceipt($this->warehouse, $line));

        $this->workflow->reverseEvent($entry, 'Entrada indevida');
        $this->assertSame(0.0, $this->balance('available'));
        $again = $this->ledger->recordReceipt($this->warehouse, $line);
        $this->assertSame(1.0, $this->balance('available'));

        // Em caso ou consumida, a série continua tendo entrado.
        $this->sendToCase($this->surgery, $line);
        $this->assertRefused('já deu entrada', fn () => $this->ledger->recordReceipt($this->warehouse, $line));
        $this->assertRefused('Saldo insuficiente', fn () => $this->workflow->reverseEvent($again, 'Tarde demais'));
        $this->workflow->recordConsumption($this->surgery, $this->hospital, $line);
        $this->assertRefused('já deu entrada', fn () => $this->ledger->recordReceipt($this->warehouse, $line));
        $this->assertSame('consumed', SerializedUnit::sole()->status);
    }

    public function test_an_entry_is_reversed_once_and_repeats_by_key(): void
    {
        $entry = $this->ledger->recordReceipt($this->warehouse, $this->lines(5));
        $reversal = $this->workflow->reverseEvent($entry, 'Quantidade errada', 'rev-1');
        $this->assertSame($reversal->id, $this->workflow->reverseEvent($entry, 'Quantidade errada', 'rev-1')->id);
        $this->assertRefused('já possui uma reversão', fn () => $this->workflow->reverseEvent($entry, 'De novo'));
        $this->assertSame(0.0, $this->balance('available'));
    }
}
