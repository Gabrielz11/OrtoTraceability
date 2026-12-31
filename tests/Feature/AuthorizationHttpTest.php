<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Evidence\Domain\Models\SecurityAuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Confirmação e revisão da guia pelas rotas, por perfil. Recusa de negócio é mensagem, nunca erro 500. */
class AuthorizationHttpTest extends TestCase
{
    use RefreshDatabase;

    private Surgery $surgery;
    private AuthorizationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs('admin');
        $this->surgery = Surgery::factory()->create(['plano_saude' => 'Operadora Demo']);
        $this->service = app(AuthorizationService::class);
    }

    private function actAs(string $role): User
    {
        $user = User::factory()->create(['tenant_id' => Tenant::ensureDefault()->id, 'role' => $role]);
        $this->actingAs($user);

        return $user;
    }

    private function draft(int $quantity = 1): Authorization
    {
        return $this->service->store($this->surgery, ['plano_saude' => 'Operadora Demo', 'status' => 'recebida'], [
            ['codigo_produto' => 'SCREW', 'descricao_produto' => 'Parafuso Demo', 'quantidade_autorizada' => $quantity],
        ]);
    }

    private function revisionPayload(array $extra = []): array
    {
        return $extra + [
            'revision_reason'     => 'Complemento aprovado',
            'completeness_status' => 'complete',
            'items'               => [['codigo_produto' => 'SCREW', 'descricao_produto' => 'Parafuso Demo', 'quantidade_autorizada' => 7, 'coberto' => 1]],
        ];
    }

    public function test_first_confirmation_by_profile(): void
    {
        $draft = $this->draft();

        $this->actAs('auditor');
        $this->post(route('authorizations.confirm', $draft), ['completeness_status' => 'complete'])->assertForbidden();
        $this->assertSame('draft', $draft->fresh()->document_state);

        $this->actAs('instrumentator');
        $this->post(route('authorizations.confirm', $draft))->assertSessionHasErrors('completeness_status');
        $this->post(route('authorizations.confirm', $draft), ['completeness_status' => 'complete'])->assertSessionHas('success');
        $this->assertSame('confirmed', $draft->fresh()->document_state);

        // Repetir o envio não confirma de novo nem quebra a página.
        $this->post(route('authorizations.confirm', $draft), ['completeness_status' => 'complete'])->assertSessionHas('error');
        $this->assertSame(1, SecurityAuditEvent::where('action', 'authorization.confirmed')->count());
    }

    public function test_replacing_the_current_authorization_by_profile(): void
    {
        $v1 = $this->service->confirm($this->draft(6), 'complete');
        $draft = $this->draft();
        $confirmation = ['completeness_status' => 'complete', 'revision_reason' => 'Complemento aprovado'];

        foreach (['instrumentator', 'auditor'] as $role) {
            $this->actAs($role);
            $this->post(route('authorizations.revise', $v1), $this->revisionPayload())->assertForbidden();
            $this->post(route('authorizations.confirm', $draft), $confirmation)->assertForbidden();
        }
        $this->assertSame('confirmed', $v1->fresh()->document_state);

        $this->actAs('admin');
        $this->post(route('authorizations.confirm', $draft), ['completeness_status' => 'complete'])->assertSessionHas('error');
        $this->post(route('authorizations.confirm', $draft), $confirmation)->assertSessionHas('success');
        $this->post(route('authorizations.revise', $draft), $this->revisionPayload())->assertSessionHas('success');

        $current = $this->surgery->authorization()->first();
        $this->assertSame(3, $current->revision);
        $this->assertSame($draft->id, $current->supersedes_id);
        $this->assertSame('Operadora Demo', $current->plano_saude);
        $this->assertSame(7, $current->items->sole()->quantidade_autorizada);
        $this->assertSame(1, Authorization::where('document_state', 'confirmed')->count());
    }

    public function test_revision_input_is_validated(): void
    {
        $v1 = $this->service->confirm($this->draft(), 'complete');
        $tenantB = Tenant::create(['slug' => 'tenant-b-auth', 'name' => 'Tenant B', 'active' => true]);
        $foreignProduct = ProductTemplate::withoutEvents(fn () => ProductTemplate::forceCreate([
            'tenant_id' => $tenantB->id, 'codigo' => 'B-1', 'nome' => 'Produto B', 'fabricante' => 'DemoMed', 'tipo' => 'consumivel', 'categoria' => 'trauma',
        ]));

        $this->post(route('authorizations.revise', $v1), $this->revisionPayload(['revision_reason' => ' ']))->assertSessionHasErrors('revision_reason');
        $this->post(route('authorizations.revise', $v1), $this->revisionPayload(['items' => []]))->assertSessionHasErrors('items');
        $this->post(route('authorizations.revise', $v1), $this->revisionPayload(['plano_saude' => '']))->assertSessionHasErrors('plano_saude');
        $this->post(route('authorizations.revise', $v1), $this->revisionPayload([
            'items' => [['product_template_id' => $foreignProduct->id, 'descricao_produto' => 'X', 'quantidade_autorizada' => 1]],
        ]))->assertSessionHasErrors('items.0.product_template_id');

        $this->assertSame(1, Authorization::count());
    }

    public function test_changing_a_confirmed_authorization_shows_a_message(): void
    {
        $confirmed = $this->service->confirm($this->draft(), 'complete');
        $item = $confirmed->items->sole();
        $calls = [
            ['PUT', route('authorizations.update', $confirmed), ['plano_saude' => 'Outra', 'status' => 'recebida']],
            ['POST', route('authorizations.add-item', $confirmed), ['descricao_produto' => 'Extra', 'quantidade_autorizada' => 1]],
            ['DELETE', route('authorizations.remove-item', [$confirmed, $item]), []],
        ];

        foreach ($calls as [$method, $url, $data]) {
            $this->call($method, $url, $data)->assertRedirect()->assertSessionHas('error');
            $this->json($method, $url, $data)->assertStatus(422)->assertJsonStructure(['message']);
        }

        $this->assertSame('Operadora Demo', $confirmed->fresh()->plano_saude);
        $this->assertSame([$item->id], $confirmed->items()->pluck('id')->all());
    }

    public function test_authorization_of_another_tenant_is_not_found(): void
    {
        $draft = $this->draft();
        $tenantB = Tenant::create(['slug' => 'tenant-b-auth', 'name' => 'Tenant B', 'active' => true]);
        $this->actingAs(User::factory()->create(['tenant_id' => $tenantB->id, 'role' => 'admin']));

        $this->post(route('authorizations.confirm', $draft->id), ['completeness_status' => 'complete'])->assertNotFound();
        $this->post(route('authorizations.revise', $draft->id), $this->revisionPayload())->assertNotFound();
    }
}
