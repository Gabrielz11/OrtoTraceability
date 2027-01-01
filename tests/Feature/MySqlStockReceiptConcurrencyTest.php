<?php

namespace Tests\Feature;

use App\Modules\Stock\Application\Services\StockReceiptService;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Traceability\Application\Services\LocationProvisioner;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\Concerns\RunsConcurrentProcesses;
use Tests\TestCase;

/** Entradas simultâneas pela tela. Sem RefreshDatabase: os filhos precisam ver os commits. */
class MySqlStockReceiptConcurrencyTest extends TestCase
{
    use BuildsCustodyScenario, RunsConcurrentProcesses;

    private bool $prepared = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDedicatedMysql();
        $this->prepared = true;
        $this->buildCustodyScenario();
        app(LocationProvisioner::class)->base($this->tenant->id);
    }

    protected function tearDown(): void
    {
        if ($this->prepared) {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            Artisan::call('migrate:fresh', ['--force' => true]);
        }

        parent::tearDown();
    }

    /**
     * Segura o tenant até todos os filhos estarem prontos, para que disputem de fato.
     *
     * @param array<int, array{0:array<string,mixed>, 1:string}> $entries dados e chave de cada pedido
     * @return array<int, string>
     */
    private function race(array $entries): array
    {
        $processes = array_map(fn (array $entry) => $this->child($this->user->id, sprintf(
            'echo "READY "; app(%s::class)->receive(%s::findOrFail(%d), json_decode(base64_decode("%s"), true), "%s"); echo "OK";',
            StockReceiptService::class, ProductTemplate::class, $this->product->id, base64_encode(json_encode($entry[0])), $entry[1]
        )), $entries);

        DB::beginTransaction();
        DB::table('tenants')->where('id', $this->tenant->id)->lockForUpdate()->get();
        foreach ($processes as $process) {
            $process->start();
        }
        foreach ($processes as $process) {
            $this->awaitReady($process);
        }
        sleep(1);
        DB::commit();
        foreach ($processes as $process) {
            $process->wait();
        }
        $this->assertTrue($this->ledger->reconstructBalances($this->tenant->id)['consistent']);

        return array_map(fn ($process) => $this->describe($process), $processes);
    }

    public function test_double_click_records_one_entry(): void
    {
        $entry = [['lote' => 'NOVO', 'numero_serie' => 'SN-1', 'validade' => '2030-01-01', 'quantidade' => 1], 'mesma-chave'];

        $this->assertSame(['READY OK', 'READY OK', 'READY OK'], $this->race([$entry, $entry, $entry]));
        $this->assertSame([1, 1, 1], [CustodyEvent::count(), StockItem::count(), SerializedUnit::count()]);
    }

    public function test_the_same_serial_in_two_forms_enters_once(): void
    {
        $data = ['lote' => 'NOVO', 'numero_serie' => 'SN-1', 'quantidade' => 1];
        $results = $this->race([[$data, 'chave-1'], [$data, 'chave-2']]);
        sort($results);

        $this->assertStringContainsString('já deu entrada', $results[0]);
        $this->assertSame('READY OK', $results[1]);
        $this->assertSame([1, 1], [CustodyEvent::count(), StockItem::count()]);
    }

    public function test_different_entries_of_a_new_lot_share_the_lot(): void
    {
        $entries = array_map(fn (int $i) => [['lote' => 'NOVO', 'numero_serie' => "SN-{$i}", 'validade' => '2030-01-01', 'quantidade' => 1], "chave-{$i}"], range(1, 4));

        $this->assertSame(array_fill(0, 4, 'READY OK'), $this->race($entries));
        $this->assertSame([1, 4, 4], [DeviceLot::where('lot_code', 'NOVO')->count(), SerializedUnit::count(), CustodyEvent::count()]);
    }
}
