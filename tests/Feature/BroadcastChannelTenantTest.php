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
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastingFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

class BroadcastChannelTenantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // O driver null autoriza qualquer assinatura sem chamar o callback do canal.
        config([
            'broadcasting.default'                   => 'reverb',
            'broadcasting.connections.reverb.key'    => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);

        require base_path('routes/channels.php');
    }

    private function subscribe(User $user, string $channel): TestResponse
    {
        return $this->actingAs($user)->post('/broadcasting/auth', [
            'channel_name' => $channel,
            'socket_id'    => '1234.5678',
        ]);
    }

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

        $audit = "private-tenant.{$tenantA->id}.audit";
        $operations = "private-tenant.{$tenantA->id}.operations";

        // O Laravel atende o driver reverb com o PusherBroadcaster (mesmo protocolo).
        $this->assertSame('reverb', config('broadcasting.default'));
        $this->assertInstanceOf(PusherBroadcaster::class, Broadcast::connection());

        $this->subscribe($auditorA, $audit)->assertOk()->assertJsonStructure(['auth']);
        $this->subscribe($auditorB, $audit)->assertForbidden();
        $this->subscribe($instrumentatorA, $audit)->assertForbidden();

        $this->subscribe($instrumentatorA, $operations)->assertOk();
        $this->subscribe($auditorB, $operations)->assertForbidden();
    }

    public function test_channels_deny_a_user_without_tenant(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        DB::table('users')->where('id', $user->id)->update(['tenant_id' => null]);
        $orphan = User::findOrFail($user->id);

        // (int) null === (int) "0": o canal do "tenant 0" é o caso que passava.
        $this->subscribe($orphan, 'private-tenant.0.audit')->assertForbidden();
        $this->subscribe($orphan, 'private-tenant.0.operations')->assertForbidden();
        $this->subscribe($orphan, 'private-tenant.'.Tenant::ensureDefault()->id.'.audit')->assertForbidden();
    }

    public function test_events_without_tenant_are_not_broadcast(): void
    {
        $manager = Mockery::mock(BroadcastingFactory::class);
        $manager->shouldNotReceive('connection');

        $events = [
            new DivergenceDetected(999999, null, 1, 'admin', now()->toISOString()),
            new KitDespachado(999999, 1, 1, 'admin', now()->toISOString()),
        ];

        foreach ($events as $event) {
            $this->assertSame([], $event->broadcastOn());
            (new BroadcastEvent($event))->handle($manager);
        }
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
