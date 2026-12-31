<?php

namespace Tests\Feature;

use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Identity\Domain\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\Concerns\RunsConcurrentProcesses;
use Tests\TestCase;

/**
 * Locks e idempotência do ledger com concorrência real. Sem RefreshDatabase: os filhos precisam ver os commits.
 */
class MySqlLedgerConcurrencyTest extends TestCase
{
    use BuildsCustodyScenario, RunsConcurrentProcesses;

    private bool $prepared = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDedicatedMysql();
        $this->prepared = true;
        $this->buildCustodyScenario();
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

    private function lockBalance(int $locationId, string $state): void
    {
        DB::beginTransaction();
        BalanceProjection::where('location_id', $locationId)->where('custody_state', $state)->lockForUpdate()->get();
    }

    private function receiptCall(string $key): string
    {
        return sprintf(
            '$to = App\Modules\Traceability\Domain\Models\Location::find(%d); '
            . '$event = $ledger->recordReceipt($to, [["product_template_id" => %d, "device_lot_id" => %d, "quantity" => 5]], "%s"); echo "OK:" . $event->id;',
            $this->warehouse->id, $this->product->id, $this->lot->id, $key
        );
    }

    public function test_concurrent_calls_with_the_same_key_return_the_same_event(): void
    {
        $this->stock(1);
        $this->lockBalance($this->warehouse->id, 'available');

        $first = $this->child($this->user->id, $this->receiptCall('same-key'));
        $second = $this->child($this->user->id, $this->receiptCall('same-key'));
        $first->start();
        $second->start();
        sleep(3);
        DB::commit();
        $first->wait();
        $second->wait();

        $this->assertStringStartsWith('OK:', $first->getOutput(), $this->describe($first));
        $this->assertSame($first->getOutput(), $second->getOutput(), $this->describe($second));
        $this->assertSame(6.0, $this->balance('available'));
    }

    /** Ajuste 3b: a transação externa já tem um snapshot anterior ao commit do registro. */
    public function test_replay_inside_an_older_snapshot_reads_the_committed_record(): void
    {
        $this->stock(1);

        $late = $this->child($this->user->id,
            'Illuminate\Support\Facades\DB::transaction(function () use ($ledger) { '
            . 'App\Modules\Traceability\Domain\Models\CustodyEvent::count(); echo "READY "; sleep(3); '
            . $this->receiptCall('late-key') . ' });'
        );
        $late->start();
        $late->waitUntil(fn ($type, $output) => str_contains($output, 'READY'));

        $event = $this->ledger->recordReceipt($this->warehouse, $this->lines(5), 'late-key');
        $late->wait();

        $this->assertSame("READY OK:{$event->id}", $late->getOutput(), $this->describe($late));
    }

    public function test_two_reversals_of_the_same_event_cannot_both_succeed(): void
    {
        $this->stock(10);
        $dispatch = $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, $this->lines(2));
        $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, $this->lines(2));
        $this->lockBalance($this->transit->id, 'in_transit');

        $reverse = fn (string $key) => $this->child($this->user->id, sprintf(
            '$event = App\Modules\Traceability\Domain\Models\CustodyEvent::find(%d); '
            . 'echo "OK:" . $workflow->reverseEvent($event, "Teste", "%s")->id;', $dispatch->id, $key
        ));
        $first = $reverse('rev-1');
        $second = $reverse('rev-2');
        $first->start();
        $second->start();
        sleep(3);
        DB::commit();
        $first->wait();
        $second->wait();

        $this->assertSame(1, CustodyEvent::where('reversal_of_event_id', $dispatch->id)->count(), $this->describe($first) . ' | ' . $this->describe($second));
        $this->assertSame(2.0, $this->balance('in_transit'));
    }

    public function test_multi_line_events_in_opposite_order_do_not_fail(): void
    {
        $other = DeviceLot::create(['product_template_id' => $this->product->id, 'lot_code' => 'SC-L2', 'expiry_date' => '2030-01-01']);
        $this->stock(100);
        $this->ledger->recordReceipt($this->warehouse, [['product_template_id' => $this->product->id, 'device_lot_id' => $other->id, 'quantity' => 100]]);
        $barrier = storage_path('framework/testing/ledger-barrier');
        @unlink($barrier);

        $worker = function (array $lotIds) use ($barrier) {
            $lines = implode(', ', array_map(
                fn (int $id) => sprintf('["product_template_id" => %d, "device_lot_id" => %d, "quantity" => 1]', $this->product->id, $id), $lotIds
            ));

            return $this->child($this->user->id, sprintf(
                '$surgery = App\Modules\Surgery\Domain\Models\Surgery::find(%d); '
                . '$from = App\Modules\Traceability\Domain\Models\Location::find(%d); $to = App\Modules\Traceability\Domain\Models\Location::find(%d); '
                . 'echo "READY "; while (!file_exists(%s)) { usleep(1000); } '
                . 'for ($i = 0; $i < 40; $i++) { $workflow->dispatchToCase($surgery, $from, $to, [%s]); } echo "OK";',
                $this->surgery->id, $this->warehouse->id, $this->transit->id, var_export($barrier, true), $lines
            ));
        };

        $first = $worker([$this->lot->id, $other->id]);
        $second = $worker([$other->id, $this->lot->id]);
        foreach ([$first, $second] as $process) {
            $process->start();
            $process->waitUntil(fn ($type, $output) => str_contains($output, 'READY'));
        }
        touch($barrier);
        $first->wait();
        $second->wait();
        @unlink($barrier);

        $this->assertSame('READY OK', $first->getOutput(), $this->describe($first));
        $this->assertSame('READY OK', $second->getOutput(), $this->describe($second));
        $this->assertTrue($this->ledger->reconstructBalances($this->tenant->id)['consistent']);
    }

    /** Ajuste 3d: exclusão e cancelamento esperam o movimento em andamento e enxergam o que ele gravou. */
    public function test_delete_and_cancel_wait_for_a_running_movement_and_see_it(): void
    {
        $this->stock(5);
        $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, $this->lines(1));

        $run = function (string $action) {
            $surgery = $this->makeSurgery();
            $this->lockBalance($this->warehouse->id, 'available');

            $movement = $this->child($this->user->id, sprintf(
                '$surgery = App\Modules\Surgery\Domain\Models\Surgery::find(%d); '
                . '$from = App\Modules\Traceability\Domain\Models\Location::find(%d); $to = App\Modules\Traceability\Domain\Models\Location::find(%d); '
                . '$workflow->dispatchToCase($surgery, $from, $to, [["product_template_id" => %d, "device_lot_id" => %d, "quantity" => 1]]); echo "OK";',
                $surgery->id, $this->warehouse->id, $this->transit->id, $this->product->id, $this->lot->id
            ));
            $other = $this->child($this->user->id, "\$surgery = App\\Modules\\Surgery\\Domain\\Models\\Surgery::find({$surgery->id}); {$action}");

            $movement->start();
            sleep(2);
            $other->start();
            sleep(2);
            DB::commit();
            $movement->wait();
            $other->wait();
            $this->assertSame('OK', $movement->getOutput(), $this->describe($movement));

            return [$surgery, $other];
        };

        [$surgery, $delete] = $run('app(App\Modules\Surgery\Application\Services\SurgeryService::class)->delete($surgery); echo "OK";');
        $this->assertStringStartsWith('ERR:DomainException', $delete->getOutput(), $this->describe($delete));
        $this->assertNull(Surgery::find($surgery->id)->deleted_at);

        [, $cancel] = $run('echo "OK:" . $workflow->cancelSurgeryPreservingCustody($surgery, "Teste")["pending_in_transit"];');
        $this->assertSame('OK:1', $cancel->getOutput(), $this->describe($cancel));
    }

    /** Ajuste 4a: enquanto a reconstrução segura o tenant, nenhum movimento entra. */
    public function test_movement_waits_while_the_tenant_row_is_locked(): void
    {
        DB::beginTransaction();
        Tenant::whereKey($this->tenant->id)->lockForUpdate()->first();

        $movement = $this->child($this->user->id, $this->receiptCall('during-rebuild'));
        $movement->start();
        sleep(3);
        $this->assertTrue($movement->isRunning(), $this->describe($movement));
        DB::commit();
        $movement->wait();

        $this->assertStringStartsWith('OK:', $movement->getOutput(), $this->describe($movement));
    }
}
