<?php

namespace Tests\Feature;

use App\Modules\Traceability\Domain\Exceptions\IdempotencyConflictException;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\IdempotencyRecord;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

class LedgerIdempotencyTest extends TestCase
{
    use BuildsCustodyScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustodyScenario();
    }

    private function dispatch(int $quantity, ?string $key = null)
    {
        return $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, $this->lines($quantity), $key);
    }

    /** #13 */
    public function test_repeating_a_serialized_consumption_returns_the_original_event(): void
    {
        $unit = $this->makeUnit('SC-SN-1');
        $this->ledger->recordReceipt($this->warehouse, $this->unitLines($unit));
        $this->sendToCase($this->surgery, $this->unitLines($unit));

        $first = $this->workflow->recordConsumption($this->surgery, $this->hospital, $this->unitLines($unit), 'consume-1');
        $second = $this->workflow->recordConsumption($this->surgery, $this->hospital, $this->unitLines($unit), 'consume-1');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1.0, $this->balance('consumed'));
    }

    /** Lacuna A: lote bloqueado depois da expedição. */
    public function test_replay_is_answered_before_the_lot_is_validated(): void
    {
        $this->stock(5);
        $first = $this->dispatch(2, 'dispatch-1');
        $this->lot->update(['status' => 'blocked']);

        $this->assertSame($first->id, $this->dispatch(2, 'dispatch-1')->id);
    }

    /** Lacuna A: cirurgia cancelada depois da expedição. */
    public function test_replay_is_answered_before_the_surgery_status_is_validated(): void
    {
        $this->stock(5);
        $first = $this->dispatch(2, 'dispatch-1');
        $this->surgery->update(['status' => 'cancelada']);

        $this->assertSame($first->id, $this->dispatch(2, 'dispatch-1')->id);
    }

    /** Lacuna A: evento já revertido. */
    public function test_replay_of_a_reversal_returns_the_original_reversal(): void
    {
        $this->stock(5);
        $dispatch = $this->dispatch(2);

        $first = $this->workflow->reverseEvent($dispatch, 'Caso errado', 'reverse-1');
        $second = $this->workflow->reverseEvent($dispatch, 'Caso errado', 'reverse-1');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, CustodyEvent::where('event_type', 'reversal')->count());
    }

    public function test_reversal_key_reused_on_a_similar_event_is_a_conflict(): void
    {
        $this->stock(5);
        $first = $this->dispatch(2);
        $second = $this->dispatch(2);
        $this->workflow->reverseEvent($first, 'Caso errado', 'reverse-1');

        $this->expectException(IdempotencyConflictException::class);
        $this->workflow->reverseEvent($second, 'Caso errado', 'reverse-1');
    }

    /** Ajuste 3c */
    public function test_failed_operation_leaves_no_record_and_the_key_works_after_the_fix(): void
    {
        $this->stock(1);

        try {
            $this->dispatch(2, 'dispatch-1');
            $this->fail('Expedição sem saldo deveria falhar.');
        } catch (DomainException) {
            $this->assertSame(0, IdempotencyRecord::where('idempotency_key', 'dispatch-1')->count());
        }

        $this->stock(1);

        $this->assertSame('dispatch', $this->dispatch(2, 'dispatch-1')->event_type);
        $this->assertSame(2.0, $this->balance('in_transit'));
    }

    /** Ajuste 3a: a criação da linha zerada não toca em saldo existente. */
    public function test_locking_a_bucket_keeps_the_quantity_already_there(): void
    {
        $this->stock(7);
        $this->dispatch(2);
        $this->dispatch(3);

        $this->assertSame(2.0, $this->balance('available'));
        $this->assertSame(5.0, $this->balance('in_transit'));
    }
}
