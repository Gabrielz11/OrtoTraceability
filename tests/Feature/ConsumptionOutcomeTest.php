<?php

namespace Tests\Feature;

use App\Modules\Traceability\Domain\Exceptions\IdempotencyConflictException;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

class ConsumptionOutcomeTest extends TestCase
{
    use BuildsCustodyScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustodyScenario();
    }

    private function mixedLines(): array
    {
        return array_merge($this->lines(7, ['disposition' => 'used']), $this->lines(1, ['disposition' => 'discarded']));
    }

    /** #12 */
    public function test_consumption_refuses_mixed_dispositions(): void
    {
        $this->stock(10);
        $this->sendToCase($this->surgery, $this->lines(10));

        try {
            $this->workflow->recordConsumption($this->surgery, $this->hospital, $this->mixedLines());
            $this->fail('Disposições misturadas deveriam ser recusadas.');
        } catch (DomainException) {
            $this->assertSame(10.0, $this->balance('case_custody'));
            $this->assertSame(0.0, $this->balance('discarded'));
        }
    }

    /** #12 */
    public function test_outcome_records_used_and_discarded_separately_and_replays_as_a_whole(): void
    {
        $this->stock(10);
        $this->sendToCase($this->surgery, $this->lines(10));

        $events = $this->workflow->recordOutcome($this->surgery, $this->hospital, $this->mixedLines(), 'outcome-1');
        $replay = $this->workflow->recordOutcome($this->surgery, $this->hospital, $this->mixedLines(), 'outcome-1');

        $this->assertSame(['consume', 'discard'], array_map(fn ($event) => $event->event_type, $events));
        $this->assertSame(array_map(fn ($e) => $e->id, $events), array_map(fn ($e) => $e->id, $replay));
        $this->assertSame(7.0, $this->balance('consumed'));
        $this->assertSame(1.0, $this->balance('discarded'));

        // A mesma chave sem a linha descartada é outro pedido.
        $this->expectException(IdempotencyConflictException::class);
        $this->workflow->recordOutcome($this->surgery, $this->hospital, $this->lines(7, ['disposition' => 'used']), 'outcome-1');
    }

    /** #14 */
    public function test_reversing_a_consumption_leaves_the_unit_in_external_custody(): void
    {
        $unit = $this->makeUnit('SC-SN-1');
        $this->ledger->recordReceipt($this->warehouse, $this->unitLines($unit));
        $this->sendToCase($this->surgery, $this->unitLines($unit));
        $consume = $this->workflow->recordConsumption($this->surgery, $this->hospital, $this->unitLines($unit));

        $this->workflow->reverseEvent($consume, 'Registro no paciente errado');

        $this->assertSame('external_custody', $unit->fresh()->status);
    }

    public function test_unit_status_follows_every_movement(): void
    {
        $unit = $this->makeUnit('SC-SN-1');
        $line = $this->unitLines($unit);
        $this->ledger->recordReceipt($this->warehouse, $line);

        $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, $line);
        $this->assertSame('in_transit', $unit->fresh()->status);
        $this->workflow->receiveAtHospital($this->surgery, $this->transit, $this->hospital, $line);
        $this->assertSame('external_custody', $unit->fresh()->status);
        $this->workflow->recordReturn($this->surgery, $this->hospital, $this->inspection, $line);
        $this->assertSame('external_custody', $unit->fresh()->status);
        $this->workflow->inspectReturn($this->surgery, $this->inspection, $this->warehouse, $line, true, 'Íntegro');
        $this->assertSame('available', $unit->fresh()->status);
    }

    /** Lacuna E */
    public function test_failure_after_the_event_undoes_event_balance_and_unit_status(): void
    {
        $unit = $this->makeUnit('SC-SN-1');
        $this->ledger->recordReceipt($this->warehouse, $this->unitLines($unit));
        SerializedUnit::updated(fn () => throw new RuntimeException('Falha simulada ao gravar a série'));

        try {
            $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, $this->unitLines($unit), 'dispatch-1');
            $this->fail('O status da série deveria ser gravado dentro do movimento.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Falha simulada', $e->getMessage());
        }

        $this->assertSame(1, CustodyEvent::count());
        $this->assertSame(1.0, $this->balance('available'));
        $this->assertSame(0.0, $this->balance('in_transit'));
        $this->assertSame('available', $unit->fresh()->status);
    }
}
