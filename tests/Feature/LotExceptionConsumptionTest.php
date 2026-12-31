<?php

namespace Tests\Feature;

use App\Modules\Traceability\Domain\Exceptions\IdempotencyConflictException;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

class LotExceptionConsumptionTest extends TestCase
{
    use BuildsCustodyScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustodyScenario();
        $this->stock(10);
        $this->sendToCase($this->surgery, $this->lines(10));
    }

    public static function lotExceptions(): array
    {
        return [
            'bloqueado'     => [['status' => 'blocked']],
            'em quarentena' => [['status' => 'quarantined']],
            'vencido'       => [['expiry_date' => '2020-01-01']],
        ];
    }

    private function consume(array $extra = [], ?string $key = null)
    {
        return $this->workflow->recordConsumption($this->surgery, $this->hospital, $this->lines(1, $extra), $key);
    }

    /** Lacuna B */
    #[DataProvider('lotExceptions')]
    public function test_consumption_with_justification_records_the_lot_as_it_was(array $change): void
    {
        $this->lot->update($change);
        $this->lot->refresh();
        $expected = [$this->lot->status, $this->lot->expiry_date->toDateString()];

        $event = $this->consume(['justification' => 'Único implante do tamanho disponível']);
        $this->lot->update(['status' => 'active', 'expiry_date' => '2031-01-01']);

        $this->assertSame('Único implante do tamanho disponível', $event->lines->first()->justification);
        $recorded = $event->fresh()->metadata['lines'][0];
        $this->assertSame($expected, [$recorded['lot_status'], $recorded['lot_expiry_date']]);
        $this->assertSame('case_custody', $event->metadata['from_state']);
    }

    #[DataProvider('lotExceptions')]
    public function test_consumption_without_justification_asks_for_it(array $change): void
    {
        $this->lot->update($change);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('justificativa');
        $this->consume(['justification' => '  ']);
    }

    public function test_justification_is_part_of_the_request_hash_and_append_only(): void
    {
        $this->lot->update(['status' => 'blocked']);
        $event = $this->consume(['justification' => 'Motivo A'], 'consume-1');

        try {
            DB::table('movement_lines')->where('custody_event_id', $event->id)->update(['justification' => 'Outro']);
            $this->fail('Trigger deveria bloquear a alteração.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Append-only violation', $e->getMessage());
        }

        $this->expectException(IdempotencyConflictException::class);
        $this->consume(['justification' => 'Motivo B'], 'consume-1');
    }

    /** Ajuste 1 */
    #[DataProvider('lotExceptions')]
    public function test_blocked_lot_returns_freely_but_can_only_go_to_quarantine(array $change): void
    {
        $this->lot->update($change);
        $this->workflow->recordReturn($this->surgery, $this->hospital, $this->inspection, $this->lines(2));

        try {
            $this->workflow->inspectReturn($this->surgery, $this->inspection, $this->warehouse, $this->lines(2), true, 'Aprovação');
            $this->fail('Lote bloqueado não pode voltar para available.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('quarentena', $e->getMessage());
        }

        $this->workflow->inspectReturn($this->surgery, $this->inspection, $this->quarantine, $this->lines(2), false, 'Retido');

        $this->assertSame(2.0, $this->balance('quarantine'));
        $this->assertSame(0.0, $this->balance('available'));
    }

    /** O lote também chega ao hospital depois de bloqueado. */
    public function test_blocked_lot_can_still_be_received(): void
    {
        $this->ledger->recordReceipt($this->warehouse, $this->lines(1));
        $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, $this->lines(1));
        $this->lot->update(['status' => 'blocked']);

        $this->assertSame('receive', $this->workflow->receiveAtHospital($this->surgery, $this->transit, $this->hospital, $this->lines(1))->event_type);
    }

    public function test_informed_occurrence_time_is_kept(): void
    {
        $occurredAt = Carbon::parse('2026-12-10 14:35:00', 'UTC');

        $event = $this->workflow->recordConsumption($this->surgery, $this->hospital, $this->lines(1), occurredAt: $occurredAt);

        $this->assertSame('2026-12-10 14:35:00', $event->fresh()->occurred_at->format('Y-m-d H:i:s'));
        $this->assertSame('14:35:00', $occurredAt->format('H:i:s'));
    }
}
