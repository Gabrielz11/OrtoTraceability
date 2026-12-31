<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CaseCustodyWorkflowService;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use App\Modules\Traceability\Domain\Models\SerializedUnit;

/**
 * Cenário sintético mínimo de custódia: um tenant, um admin, locais, um produto, um lote e uma cirurgia.
 */
trait BuildsCustodyScenario
{
    protected Tenant $tenant;
    protected User $user;
    protected Location $warehouse;
    protected Location $transit;
    protected Location $hospital;
    protected Location $inspection;
    protected Location $quarantine;
    protected ProductTemplate $product;
    protected DeviceLot $lot;
    protected Surgery $surgery;
    protected CustodyLedgerService $ledger;
    protected CaseCustodyWorkflowService $workflow;

    protected function buildCustodyScenario(): void
    {
        $this->tenant = Tenant::ensureDefault();
        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'admin']);
        $this->actingAs($this->user);

        $org = Organization::create(['code' => 'SC-D1', 'name' => 'Distribuidor Demo', 'kind' => 'distributor']);

        foreach (['warehouse' => 'warehouse', 'transit' => 'transit', 'hospital' => 'hospital_case', 'inspection' => 'return_inspection', 'quarantine' => 'quarantine'] as $property => $kind) {
            $this->{$property} = Location::create(['organization_id' => $org->id, 'code' => 'SC-' . $property, 'name' => ucfirst($property), 'kind' => $kind]);
        }

        $this->product = ProductTemplate::create(['codigo' => 'SC-SCREW', 'nome' => 'Parafuso Demo', 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma']);
        $this->lot = DeviceLot::create(['product_template_id' => $this->product->id, 'lot_code' => 'SC-L1', 'expiry_date' => '2030-01-01']);
        $this->surgery = $this->makeSurgery();
        $this->ledger = app(CustodyLedgerService::class);
        $this->workflow = app(CaseCustodyWorkflowService::class);
    }

    protected function makeSurgery(): Surgery
    {
        return Surgery::factory()->create(['procedimento' => 'Procedimento Demo', 'status' => 'agendada']);
    }

    protected function makeUnit(string $serial): SerializedUnit
    {
        return SerializedUnit::create([
            'product_template_id' => $this->product->id,
            'device_lot_id'       => $this->lot->id,
            'namespace'           => 'manufacturer',
            'serial_number'       => $serial,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    protected function lines(int $quantity, array $extra = []): array
    {
        return [array_merge(['product_template_id' => $this->product->id, 'device_lot_id' => $this->lot->id, 'quantity' => $quantity], $extra)];
    }

    protected function unitLines(SerializedUnit $unit, array $extra = []): array
    {
        return $this->lines(1, array_merge(['serialized_unit_id' => $unit->id], $extra));
    }

    protected function stock(int $quantity): void
    {
        $this->ledger->recordReceipt($this->warehouse, $this->lines($quantity));
    }

    protected function sendToCase(Surgery $surgery, array $lines): void
    {
        $this->workflow->dispatchToCase($surgery, $this->warehouse, $this->transit, $lines);
        $this->workflow->receiveAtHospital($surgery, $this->transit, $this->hospital, $lines);
    }

    /** Soma do saldo do lote do cenário por estado (e, opcionalmente, por cirurgia). */
    protected function balance(string $state, ?Surgery $surgery = null): float
    {
        return (float) BalanceProjection::where('device_lot_id', $this->lot->id)
            ->where('custody_state', $state)
            ->when($surgery, fn ($query) => $query->where('surgery_id', $surgery->id))
            ->sum('quantity');
    }
}
