<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Traceability\Application\Services\LocationProvisioner;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class LocationProvisionerTest extends TestCase
{
    use RefreshDatabase;

    private LocationProvisioner $provisioner;
    private Tenant $tenant;
    private Tenant $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provisioner = app(LocationProvisioner::class);
        $this->tenant = Tenant::create(['slug' => 'loc-a', 'name' => 'Tenant A']);
        $this->other = Tenant::create(['slug' => 'loc-b', 'name' => 'Tenant B']);
    }

    public function test_base_locations_are_created_once_per_tenant(): void
    {
        $first = $this->provisioner->base($this->tenant->id);
        $second = $this->provisioner->base($this->tenant->id);
        $this->provisioner->base($this->other->id);

        $this->assertSame(['warehouse', 'transit', 'return_inspection', 'quarantine'], array_keys($first));
        $this->assertSame(
            array_map(fn (Location $location) => $location->id, $first),
            array_map(fn (Location $location) => $location->id, $second),
        );
        $this->assertSame(4, Location::forTenant($this->tenant->id)->count());
        $this->assertSame(4, Location::forTenant($this->other->id)->count());
    }

    public function test_an_existing_location_of_the_kind_is_reused(): void
    {
        $existing = Location::create(['tenant_id' => $this->tenant->id, 'code' => 'OT-WH', 'name' => 'Almoxarifado Central', 'kind' => 'warehouse']);

        $this->assertSame($existing->id, $this->provisioner->base($this->tenant->id)['warehouse']->id);
        $this->assertSame(4, Location::forTenant($this->tenant->id)->count());
    }

    public function test_a_hospital_has_one_organization_and_one_case_location(): void
    {
        $hospital = $this->provisioner->hospital($this->tenant->id, '  Hospital São Lucas ');
        $same = $this->provisioner->hospital($this->tenant->id, 'HOSPITAL SÃO LUCAS');

        $this->assertSame($hospital->id, $same->id);
        $this->assertSame(['Hospital São Lucas', 'hospital'], [$hospital->name, $hospital->kind]);
        $this->assertSame(
            [['hospital_case', $hospital->id]],
            Location::forTenant($this->tenant->id)->get()->map(fn ($l) => [$l->kind, $l->organization_id])->all(),
        );
    }

    public function test_similar_names_and_other_tenants_are_not_merged(): void
    {
        $ids = [
            $this->provisioner->hospital($this->tenant->id, 'Hospital São Lucas')->id,
            $this->provisioner->hospital($this->tenant->id, 'Hospital Sao Lucas')->id,
            $this->provisioner->hospital($this->tenant->id, 'Hospital  São Lucas')->id,
            $this->provisioner->hospital($this->other->id, 'Hospital São Lucas')->id,
        ];

        $this->assertCount(4, array_unique($ids));
        $this->assertSame($this->other->id, Organization::forTenant($this->other->id)->sole()->tenant_id);
    }

    public function test_a_hospital_registered_elsewhere_is_reused_by_name(): void
    {
        $seeded = Organization::create(['tenant_id' => $this->tenant->id, 'code' => 'OT-HOSP', 'name' => 'Hospital Demo', 'kind' => 'hospital']);
        Organization::create(['tenant_id' => $this->tenant->id, 'code' => 'OT-DIST', 'name' => 'Distribuidora Demo', 'kind' => 'distributor']);

        $this->assertSame($seeded->id, $this->provisioner->hospital($this->tenant->id, 'hospital demo')->id);
        $this->assertSame('hospital', $this->provisioner->hospital($this->tenant->id, 'Distribuidora Demo')->kind);
    }

    public function test_an_authenticated_user_cannot_provision_another_tenant(): void
    {
        $this->actingAs(User::factory()->create(['tenant_id' => $this->tenant->id]));

        $this->expectException(LogicException::class);
        $this->provisioner->hospital($this->other->id, 'Hospital Alheio');
    }
}
