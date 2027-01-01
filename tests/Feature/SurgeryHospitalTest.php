<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\LocationProvisioner;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SurgeryHospitalTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Organization $hospital;
    private Organization $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $tenant = Tenant::create(['slug' => 'hosp-a', 'name' => 'Tenant A']);
        $other = Tenant::create(['slug' => 'hosp-b', 'name' => 'Tenant B']);
        $provisioner = app(LocationProvisioner::class);
        $this->hospital = $provisioner->hospital($tenant->id, 'Hospital Sintético Norte');
        $this->foreign = $provisioner->hospital($other->id, 'Hospital Alheio');
        $this->user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'instrumentator']);
    }

    private function payload(array $hospital): array
    {
        return $hospital + [
            'data_hora' => '2030-01-10 08:00', 'procedimento' => 'Artroplastia', 'plano_saude' => 'Operadora Demo',
            'medico' => 'Dr. Demo', 'paciente' => 'Paciente Demo', 'status' => 'agendada',
        ];
    }

    public function test_the_form_lists_only_the_hospitals_of_the_tenant(): void
    {
        $this->actingAs($this->user)->get(route('surgeries.create'))
            ->assertOk()
            ->assertSee('name="hospital_organization_id"', false)
            ->assertSee('Hospital Sintético Norte')
            ->assertDontSee('Hospital Alheio');
    }

    public function test_a_surgery_takes_the_name_of_the_chosen_hospital(): void
    {
        $this->actingAs($this->user)
            ->post(route('surgeries.store'), $this->payload(['hospital_organization_id' => $this->hospital->id]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $surgery = Surgery::sole();
        $this->assertSame([$this->hospital->id, 'Hospital Sintético Norte'], [$surgery->hospital_organization_id, $surgery->hospital]);
    }

    public function test_a_hospital_can_be_registered_with_the_surgery(): void
    {
        foreach (['Hospital Novo', ' hospital novo '] as $name) {
            $this->actingAs($this->user)
                ->post(route('surgeries.store'), $this->payload(['hospital_organization_id' => '', 'hospital' => $name]))
                ->assertSessionHasNoErrors();
        }

        $new = Organization::where('name', 'Hospital Novo')->sole();
        $this->assertSame([$new->id, $new->id], Surgery::pluck('hospital_organization_id')->all());
        $this->assertSame(['Hospital Novo', 'Hospital Novo'], Surgery::pluck('hospital')->all());
    }

    public function test_exactly_one_way_of_informing_the_hospital_is_accepted(): void
    {
        $distributor = Organization::create(['tenant_id' => $this->user->tenant_id, 'code' => 'D', 'name' => 'Distribuidora', 'kind' => 'distributor']);

        $cases = [
            [[], 'hospital'],
            [['hospital_organization_id' => $this->hospital->id, 'hospital' => 'Outro'], 'hospital'],
            [['hospital_organization_id' => $this->foreign->id], 'hospital_organization_id'],
            [['hospital_organization_id' => $distributor->id], 'hospital_organization_id'],
        ];

        foreach ($cases as [$hospital, $field]) {
            $this->actingAs($this->user)
                ->post(route('surgeries.store'), $this->payload($hospital))
                ->assertSessionHasErrors($field);
        }

        $this->assertSame(0, Surgery::count());
        $this->assertSame(0, Organization::where('name', 'Outro')->count());
    }

    public function test_editing_can_change_the_hospital_and_status_change_keeps_it(): void
    {
        $this->actingAs($this->user)
            ->post(route('surgeries.store'), $this->payload(['hospital_organization_id' => $this->hospital->id]));
        $surgery = Surgery::sole();

        $this->get(route('surgeries.edit', $surgery))->assertOk()
            ->assertSee('value="' . $this->hospital->id . '" selected', false);

        $this->put(route('surgeries.update', $surgery), $this->payload(['hospital' => 'Hospital Sul']))
            ->assertSessionHasNoErrors();
        $this->post(route('surgeries.change_status', $surgery), ['status' => 'realizada']);

        $surgery->refresh();
        $this->assertSame('Hospital Sul', $surgery->hospital);
        $this->assertSame(Organization::where('name', 'Hospital Sul')->value('id'), $surgery->hospital_organization_id);
    }

    public function test_a_surgery_without_a_registered_hospital_offers_its_name_for_registration(): void
    {
        $this->actingAs($this->user);
        $surgery = Surgery::factory()->create(['hospital' => 'Hospital Legado']);

        $this->get(route('surgeries.edit', $surgery))->assertOk()->assertSee('value="Hospital Legado"', false);
    }

    public function test_an_auditor_cannot_register_a_hospital(): void
    {
        $auditor = User::factory()->create(['tenant_id' => $this->user->tenant_id, 'role' => 'auditor']);

        $this->actingAs($auditor)
            ->post(route('surgeries.store'), $this->payload(['hospital' => 'Hospital do Auditor']))
            ->assertForbidden();
        $this->assertSame(0, Organization::where('name', 'Hospital do Auditor')->count());
    }
}
