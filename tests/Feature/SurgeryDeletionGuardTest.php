<?php

namespace Tests\Feature;

use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

class SurgeryDeletionGuardTest extends TestCase
{
    use BuildsCustodyScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustodyScenario();
    }

    /** Lacuna D */
    public function test_surgery_with_custody_events_cannot_be_deleted(): void
    {
        $this->stock(1);
        $this->sendToCase($this->surgery, $this->lines(1));

        $this->from(route('surgeries.show', $this->surgery))
            ->delete(route('surgeries.destroy', $this->surgery))
            ->assertRedirect(route('surgeries.show', $this->surgery))
            ->assertSessionHas('error');

        $this->assertNotSoftDeleted($this->surgery);
    }

    public function test_surgery_without_events_can_still_be_deleted(): void
    {
        $this->delete(route('surgeries.destroy', $this->surgery))->assertRedirect(route('surgeries.index'));

        $this->assertSoftDeleted($this->surgery);
    }

    /** #11 */
    public function test_cancellation_reports_only_the_pending_custody_of_that_surgery(): void
    {
        $other = $this->makeSurgery();
        $this->stock(5);
        $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, $this->lines(2));
        $this->workflow->dispatchToCase($other, $this->warehouse, $this->transit, $this->lines(3));

        $result = $this->workflow->cancelSurgeryPreservingCustody($this->surgery, 'Motivo clínico');

        $this->assertSame(2.0, $result['pending_in_transit']);
        $this->assertSame(0.0, $result['pending_in_case_custody']);
        $this->assertSame('cancelada', Surgery::find($this->surgery->id)->status);
    }
}
