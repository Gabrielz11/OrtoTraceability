<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Material\Domain\Models\MaterialLifecycleEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RbacAndApiSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Tenant $tenantB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantA = Tenant::ensureDefault();
        $this->tenantB = Tenant::create([
            'slug'   => 'tenant-b-sec',
            'name'   => 'Tenant B Sec',
            'active' => true,
        ]);
    }

    /**
     * Validação da matriz RBAC e segregação de funções entre perfis.
     */
    public function test_rbac_matrix_enforces_least_privilege_between_roles(): void
    {
        $instrumentator = User::factory()->create(['tenant_id' => $this->tenantA->id, 'role' => 'instrumentator']);
        $auditor        = User::factory()->create(['tenant_id' => $this->tenantA->id, 'role' => 'auditor']);

        // Instrumentador acessa operação, mas NÃO acessa auditoria/divergências
        $this->actingAs($instrumentator);
        $this->get(route('surgeries.index'))->assertOk();
        $this->get(route('stock.index'))->assertOk();
        $this->get(route('audit.index'))->assertForbidden();
        $this->get(route('divergences.index'))->assertForbidden();

        // Auditor acessa auditoria/divergências, mas NÃO acessa rotas operacionais de escrita/estoque
        $this->actingAs($auditor);
        $this->get(route('audit.index'))->assertOk();
        $this->get(route('divergences.index'))->assertOk();
        $this->get(route('surgeries.index'))->assertOk(); // leitura (Fase 1)
        $this->get(route('surgeries.create'))->assertForbidden();
        $this->post(route('surgeries.store'), [])->assertForbidden();
        $this->get(route('stock.index'))->assertForbidden();
    }

    /**
     * API Sanctum: rejeita não autenticados (401) e isola estritamente dados por tenant.
     */
    public function test_sanctum_api_enforces_authentication_and_tenant_isolation(): void
    {
        $this->getJson('/api/materials')->assertUnauthorized();

        $userA = User::factory()->create(['tenant_id' => $this->tenantA->id, 'role' => 'admin']);
        $userB = User::factory()->create(['tenant_id' => $this->tenantB->id, 'role' => 'admin']);

        Sanctum::actingAs($userA);
        $matA = Material::factory()->create(['nome' => 'Implante API Tenant A', 'status' => 'em_estoque']);

        Sanctum::actingAs($userB);
        $matB = Material::factory()->create(['nome' => 'Implante API Tenant B', 'status' => 'em_estoque']);

        $this->getJson('/api/materials')
            ->assertOk()
            ->assertJsonFragment(['nome' => 'Implante API Tenant B'])
            ->assertJsonMissing(['nome' => 'Implante API Tenant A']);

        // Tentativa de ler material do Tenant A por ID na API retorna 404
        $this->getJson("/api/materials/{$matA->id}")->assertNotFound();
        $this->getJson("/api/materials/{$matB->id}")->assertOk();
    }

    /**
     * Comando Artisan materials:check-expirations isola alertas e auditoria por tenant.
     */
    public function test_artisan_expiration_command_isolates_events_by_tenant(): void
    {
        User::factory()->create(['tenant_id' => $this->tenantA->id, 'role' => 'admin']);
        User::factory()->create(['tenant_id' => $this->tenantB->id, 'role' => 'admin']);

        $matA = Material::factory()->nearExpiry(5)->create([
            'tenant_id' => $this->tenantA->id,
            'status'    => 'em_estoque',
        ]);
        $matB = Material::factory()->nearExpiry(5)->create([
            'tenant_id' => $this->tenantB->id,
            'status'    => 'em_estoque',
        ]);

        Artisan::call('materials:check-expirations');

        $this->assertDatabaseHas('material_lifecycle_events', [
            'material_id' => $matA->id,
            'tenant_id'   => $this->tenantA->id,
            'event_type'  => 'expiry_warning',
        ]);

        $this->assertDatabaseHas('material_lifecycle_events', [
            'material_id' => $matB->id,
            'tenant_id'   => $this->tenantB->id,
            'event_type'  => 'expiry_warning',
        ]);

        $this->assertEquals(1, AuditEvent::forTenant($this->tenantA->id)->where('action', 'system.expiry_check')->count());
        $this->assertEquals(1, AuditEvent::forTenant($this->tenantB->id)->where('action', 'system.expiry_check')->count());
    }
}
