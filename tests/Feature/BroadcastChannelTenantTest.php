<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Kit\Domain\Events\KitDespachado;
use App\Modules\Kit\Domain\Models\KitTemplate;
use App\Modules\Kit\Domain\Models\SurgeryKit;
use App\Modules\Material\Domain\Events\DivergenceDetected;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Tests\TestCase;

class BroadcastChannelTenantTest extends TestCase
{
    use RefreshDatabase;

    private function otherTenant(): Tenant
    {
        return Tenant::create(['slug' => 'tenant-b-channels', 'name' => 'Tenant B Channels', 'active' => true]);
    }

    public function test_private_channels_are_restricted_to_the_tenant_and_role(): void
    {
        $tenantA = Tenant::ensureDefault();
        $tenantB = $this->otherTenant();

        $channels = Broadcast::getChannels();
        $this->assertArrayNotHasKey('audit', $channels->all());
        $this->assertArrayNotHasKey('operations', $channels->all());

        $auditorA = User::factory()->create(['tenant_id' => $tenantA->id, 'role' => 'auditor']);
        $auditorB = User::factory()->create(['tenant_id' => $tenantB->id, 'role' => 'auditor']);
        $instrumentatorA = User::factory()->create(['tenant_id' => $tenantA->id, 'role' => 'instrumentator']);

        $audit = $channels['tenant.{tenantId}.audit'];
        $operations = $channels['tenant.{tenantId}.operations'];

        $this->assertTrue($audit($auditorA, (string) $tenantA->id));
        $this->assertFalse($audit($auditorB, (string) $tenantA->id));
        $this->assertFalse($audit($instrumentatorA, (string) $tenantA->id));

        $this->assertTrue($operations($instrumentatorA, (string) $tenantA->id));
        $this->assertFalse($operations($auditorB, (string) $tenantA->id));
    }

    public function test_events_broadcast_on_the_channel_of_the_record_tenant(): void
    {
        $tenantB = $this->otherTenant();
        $userB = User::factory()->create(['tenant_id' => $tenantB->id, 'role' => 'admin']);
        $this->actingAs($userB);

        $material = Material::factory()->create();
        $surgery = Surgery::factory()->create();
        $template = KitTemplate::create([
            'nome' => 'Kit Canal', 'fabricante' => 'OrtoFicta', 'procedimento' => 'Teste', 'tipo_kit' => 'implante',
        ]);
        $kit = SurgeryKit::create([
            'surgery_id' => $surgery->id, 'kit_template_id' => $template->id,
            'created_by' => $userB->id, 'status' => 'conferido',
        ]);

        // A fila não tem usuário autenticado: o tenant vem do registro.
        auth()->logout();

        $divergence = new DivergenceDetected($material->id, $surgery->id, $userB->id, 'admin', now()->toISOString());
        $dispatched = new KitDespachado($kit->id, $surgery->id, $userB->id, 'admin', now()->toISOString());

        $this->assertSame(
            ["private-tenant.{$tenantB->id}.audit", "private-tenant.{$tenantB->id}.operations"],
            array_map(fn ($channel) => $channel->name, $divergence->broadcastOn()),
        );
        $this->assertSame(
            ["private-tenant.{$tenantB->id}.operations"],
            array_map(fn ($channel) => $channel->name, $dispatched->broadcastOn()),
        );
    }
}
