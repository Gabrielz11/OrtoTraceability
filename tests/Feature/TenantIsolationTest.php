<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Validation\Domain\Models\Divergence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Tenant $tenantB;
    private User $userA;
    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = Tenant::ensureDefault();
        $this->tenantB = Tenant::create([
            'slug'   => 'tenant-demo-b',
            'name'   => 'Tenant B — Demo',
            'active' => true,
        ]);

        $this->userA = User::factory()->create([
            'tenant_id' => $this->tenantA->id,
            'role'      => 'admin',
        ]);

        $this->userB = User::factory()->create([
            'tenant_id' => $this->tenantB->id,
            'role'      => 'admin',
        ]);
    }

    /**
     * AT-01: Usuário sem sessão não acessa dados nem telas protegidas.
     */
    public function test_unauthenticated_user_is_redirected_from_protected_routes(): void
    {
        foreach (['/', '/surgeries', '/stock', '/materials', '/divergences', '/audit'] as $uri) {
            $this->get($uri)->assertRedirect(route('login'));
        }
    }

    /**
     * AT-02: Tenant B conhece ID de caso/material/produto do Tenant A e tenta ler/escrever/deletar.
     */
    public function test_tenant_b_cannot_read_or_mutate_tenant_a_records(): void
    {
        $this->actingAs($this->userA);

        $surgeryA = Surgery::factory()->create([
            'paciente'     => 'Paciente Exclusivo A',
            'procedimento' => 'Prótese Quadril A',
            'status'       => 'agendada',
        ]);

        $materialA = Material::factory()->create([
            'nome'   => 'Implante Exclusivo A',
            'status' => 'em_estoque',
        ]);

        $productA = ProductTemplate::create([
            'codigo'     => 'ONLY-TENANT-A',
            'nome'       => 'Produto Exclusivo Tenant A',
            'fabricante' => 'OrtoFicta',
            'tipo'       => 'implante_esteril',
            'categoria'  => 'protese_quadril',
        ]);

        $stockA = StockItem::create([
            'product_template_id' => $productA->id,
            'lote'                => 'LOT-TENANT-A',
            'validade'            => now()->addYear(),
            'quantidade'          => 5,
            'status'              => 'em_estoque',
        ]);

        Divergence::create([
            'material_id' => $materialA->id,
            'surgery_id'  => $surgeryA->id,
            'rule_name'   => 'MaterialNotExpiredRule',
            'severity'    => 'critical',
            'message'     => 'Divergência Exclusiva A',
            'status'      => 'open',
            'occurred_at' => now(),
        ]);

        // Troca para Tenant B
        $this->actingAs($this->userB);

        // Acesso direto por ID deve retornar 404 (sem vazar existência)
        $this->get(route('surgeries.show', $surgeryA->id))->assertNotFound();
        $this->get(route('materials.show', $materialA->id))->assertNotFound();
        $this->get(route('stock.products.show', $productA->id))->assertNotFound();

        // Tentativa de mutação em recurso do Tenant A deve retornar 404
        $this->put(route('surgeries.update', $surgeryA->id), [
            'paciente'  => 'Tentativa Hijack',
            'data_hora' => now()->addDay()->format('Y-m-d\TH:i'),
            'hospital'  => 'Hospital B',
            'medico'    => 'Dr. B',
            'status'    => 'agendada',
        ])->assertNotFound();

        $this->delete(route('surgeries.destroy', $surgeryA->id))->assertNotFound();

        // Listagens do Tenant B não vazam dados do Tenant A
        $this->get(route('surgeries.index'))->assertOk()->assertDontSee('Paciente Exclusivo A');
        $this->get(route('materials.index'))->assertOk()->assertDontSee('Implante Exclusivo A');
        $this->get(route('stock.index'))->assertOk()->assertDontSee('Produto Exclusivo Tenant A');
        $this->get(route('divergences.index'))->assertOk()->assertDontSee('Divergência Exclusiva A');

        // Queries Eloquent diretas também respeitam isolamento
        $this->assertEquals(0, Surgery::count());
        $this->assertEquals(0, Material::count());
        $this->assertEquals(0, StockItem::where('id', $stockA->id)->count());
    }

    /**
     * BR-001: Tenant é sempre derivado da identidade autenticada, nunca de campo confiado do cliente.
     */
    public function test_client_cannot_spoof_tenant_id_on_creation(): void
    {
        $this->actingAs($this->userB);

        $this->post(route('surgeries.store'), [
            'tenant_id'    => $this->tenantA->id, // tentativa de spoofing
            'procedimento' => 'Haste de Tíbia',
            'paciente'     => 'Paciente Tenant B',
            'data_hora'    => now()->addDays(2)->format('Y-m-d\TH:i'),
            'hospital'     => 'Hospital B',
            'plano_saude'  => 'Operadora Demo',
            'medico'       => 'Dr. B',
            'status'       => 'agendada',
        ])->assertRedirect();

        $this->assertDatabaseHas('surgeries', [
            'paciente'  => 'Paciente Tenant B',
            'tenant_id' => $this->tenantB->id,
        ]);

        $this->assertDatabaseMissing('surgeries', [
            'paciente'  => 'Paciente Tenant B',
            'tenant_id' => $this->tenantA->id,
        ]);
    }
}
