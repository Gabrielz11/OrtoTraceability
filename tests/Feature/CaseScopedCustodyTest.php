<?php

namespace Tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

class CaseScopedCustodyTest extends TestCase
{
    use BuildsCustodyScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustodyScenario();
    }

    /** #10 */
    public function test_surgery_cannot_consume_material_held_by_another_surgery(): void
    {
        $other = $this->makeSurgery();
        $this->stock(5);
        $this->sendToCase($this->surgery, $this->lines(5));

        $this->expectException(DomainException::class);
        $this->workflow->recordConsumption($other, $this->hospital, $this->lines(1, ['disposition' => 'used']));
    }

    /** D4 */
    public function test_case_scoped_state_requires_a_surgery(): void
    {
        $this->stock(5);

        $this->expectException(DomainException::class);
        $this->ledger->transfer($this->warehouse, 'available', $this->transit, 'in_transit', $this->lines(1), 'dispatch');
    }
}
