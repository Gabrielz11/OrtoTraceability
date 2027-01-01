<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Authorization\Domain\Models\AuthorizationItem;
use App\Modules\Evidence\Domain\Models\SecurityAuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\CatalogCodeIndex;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Aba Autorização: item do catálogo, descarte de rascunho e o que cada perfil vê. */
class AuthorizationScreenTest extends TestCase
{
    use RefreshDatabase;

    private Surgery $surgery;
    private AuthorizationService $service;
    private ProductTemplate $screw;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs('admin');
        $this->surgery = Surgery::factory()->create(['plano_saude' => 'Operadora Demo']);
        $this->service = app(AuthorizationService::class);
        $this->screw = ProductTemplate::create([
            'codigo' => 'GF-PARAF', 'nome' => 'Parafuso Demo', 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma',
        ]);
    }

    private function actAs(string $role): User
    {
        $user = User::factory()->create(['tenant_id' => Tenant::ensureDefault()->id, 'role' => $role]);
        $this->actingAs($user);

        return $user;
    }

    private function draft(array $items = [['descricao_produto' => 'Item livre', 'quantidade_autorizada' => 1]]): Authorization
    {
        return $this->service->store($this->surgery, ['plano_saude' => 'Operadora Demo', 'status' => 'recebida'], $items);
    }

    private function tab(): string
    {
        return $this->get(route('surgeries.show', ['surgery' => $this->surgery, 'tab' => 'authorization']))->assertOk()->getContent();
    }

    public function test_item_chosen_from_the_catalog_records_product_code_and_description(): void
    {
        $draft = $this->draft([]);

        $this->post(route('authorizations.add-item', $draft), ['product_template_id' => $this->screw->id, 'quantidade_autorizada' => 6, 'coberto' => 1])
            ->assertSessionHas('success');
        $this->post(route('authorizations.add-item', $draft), ['descricao_produto' => 'Cimento sem cadastro', 'quantidade_autorizada' => 1])
            ->assertSessionHas('success');
        $this->post(route('authorizations.add-item', $draft), ['quantidade_autorizada' => 1])
            ->assertSessionHasErrors('descricao_produto');

        [$mapped, $free] = AuthorizationItem::orderBy('id')->get()->all();
        $this->assertSame([$this->screw->id, 'GF-PARAF', 'Parafuso Demo'], [$mapped->product_template_id, $mapped->codigo_produto, $mapped->descricao_produto]);
        $this->assertNull($free->product_template_id);
        $this->assertSame(1, substr_count($this->tab(), 'data-unmapped'));
    }

    public function test_product_of_another_tenant_is_refused(): void
    {
        $draft = $this->draft([]);
        $tenantB = Tenant::create(['slug' => 'tenant-b-screen', 'name' => 'Tenant B', 'active' => true]);
        $foreign = ProductTemplate::withoutEvents(fn () => ProductTemplate::forceCreate([
            'tenant_id' => $tenantB->id, 'codigo' => 'B-1', 'nome' => 'Produto B', 'fabricante' => 'DemoMed', 'tipo' => 'consumivel', 'categoria' => 'trauma',
        ]));

        $this->post(route('authorizations.add-item', $draft), ['product_template_id' => $foreign->id, 'quantidade_autorizada' => 1])
            ->assertSessionHasErrors('product_template_id');
        $this->assertSame(0, AuthorizationItem::count());
    }

    public function test_complete_confirmation_requires_an_item(): void
    {
        $empty = $this->draft([]);

        $this->post(route('authorizations.confirm', $empty), ['completeness_status' => 'complete'])->assertSessionHas('error');
        $this->assertSame('draft', $empty->fresh()->document_state);

        // Guia só com itens não cobertos é válida.
        $notCovered = $this->draft([['descricao_produto' => 'Fora da cobertura', 'quantidade_autorizada' => 1, 'coberto' => false]]);
        $this->post(route('authorizations.confirm', $notCovered), ['completeness_status' => 'complete'])->assertSessionHas('success');

        $this->expectException(DomainException::class);
        $this->service->createRevision($notCovered->fresh(), [], [], 'Motivo');
    }

    public function test_draft_is_discarded_with_a_reason_and_leaves_the_flow(): void
    {
        $draft = $this->draft();

        $this->actAs('auditor');
        $this->post(route('authorizations.discard', $draft), ['reason' => 'Lançada em duplicidade'])->assertForbidden();

        $this->actAs('instrumentator');
        $this->post(route('authorizations.discard', $draft))->assertSessionHasErrors('reason');
        $this->post(route('authorizations.discard', $draft), ['reason' => 'Lançada em duplicidade'])->assertSessionHas('success');

        $this->assertSame('voided', $draft->fresh()->document_state);
        $this->assertNull($this->surgery->authorization()->first());
        $this->assertSame(1, Surgery::whereDoesntHave('authorization')->count());

        $event = SecurityAuditEvent::where('action', 'authorization.discarded')->sole();
        $this->assertStringNotContainsString('duplicidade', json_encode($event->getAttributes()));

        $this->actAs('admin');
        $this->post(route('authorizations.discard', $draft), ['reason' => 'De novo'])->assertSessionHas('error');
        $this->post(route('authorizations.confirm', $draft), ['completeness_status' => 'complete'])->assertSessionHas('error');
        $this->post(route('authorizations.add-item', $draft), ['descricao_produto' => 'X', 'quantidade_autorizada' => 1])->assertSessionHas('error');
        $this->assertSame(2, $this->draft()->revision);
        $this->assertStringContainsString('Descartada', $this->tab());
    }

    public function test_confirmed_authorization_is_not_discarded(): void
    {
        $confirmed = $this->service->confirm($this->draft(), 'complete');

        $this->post(route('authorizations.discard', $confirmed), ['reason' => 'Motivo'])->assertSessionHas('error');
        $this->assertSame('confirmed', $confirmed->fresh()->document_state);
    }

    public function test_tab_offers_actions_by_state_and_profile(): void
    {
        $draft = $this->draft();
        $html = $this->tab();
        $this->assertStringContainsString(route('authorizations.confirm', $draft), $html);
        $this->assertStringContainsString(route('authorizations.add-item', $draft), $html);

        $current = $this->service->confirm($draft, 'complete');
        $newer = $this->draft();
        $html = $this->tab();

        // A vigente fica em leitura, com revisão; o rascunho novo aparece ao lado, sem encobri-la.
        $this->assertStringContainsString(route('authorizations.revise', $current), $html);
        $this->assertStringNotContainsString(route('authorizations.add-item', $current), $html);
        $this->assertStringContainsString(route('authorizations.confirm', $newer), $html);

        $this->actAs('instrumentator');
        $html = $this->tab();
        $this->assertStringNotContainsString(route('authorizations.revise', $current), $html);
        $this->assertStringNotContainsString(route('authorizations.confirm', $newer), $html);
        $this->assertStringContainsString(route('authorizations.discard', $newer), $html);

        $this->actAs('auditor');
        $html = $this->tab();
        foreach (['authorizations.discard', 'authorizations.confirm', 'authorizations.add-item'] as $name) {
            $this->assertStringNotContainsString(route($name, $newer), $html);
        }
    }

    public function test_draft_older_than_the_current_one_can_only_be_discarded(): void
    {
        $older = $this->draft();
        $this->service->confirm($this->draft(), 'complete');

        $html = $this->tab();
        $this->assertStringNotContainsString(route('authorizations.confirm', $older), $html);
        $this->assertStringContainsString(route('authorizations.discard', $older), $html);
    }

    public function test_server_takes_code_and_description_from_the_catalog(): void
    {
        $plate = $this->product('GF-PLACA', 'Placa Demo');
        $current = $this->service->confirm($this->draft([['product_template_id' => $this->screw->id, 'quantidade_autorizada' => 1]]), 'complete');

        // O formulário ainda manda o código e a descrição do produto anterior.
        $this->revise($current, ['product_template_id' => $plate->id, 'codigo_produto' => 'GF-PARAF', 'descricao_produto' => 'Parafuso Demo'])
            ->assertSessionHas('success');

        $item = $this->surgery->authorization()->first()->items()->sole();
        $this->assertSame([$plate->id, 'GF-PLACA', 'Placa Demo'], [$item->product_template_id, $item->codigo_produto, $item->descricao_produto]);
    }

    public function test_catalog_code_without_the_product_is_refused(): void
    {
        $item = ['codigo_produto' => 'GF-PARAF', 'descricao_produto' => 'Texto livre', 'quantidade_autorizada' => 1];

        $draft = $this->draft([]);
        $this->post(route('authorizations.add-item', $draft), $item)->assertSessionHas('error');
        $this->assertSame(0, AuthorizationItem::count());

        $current = $this->service->confirm($this->draft(), 'complete');
        $this->revise($current, $item)->assertSessionHas('error');
        $this->assertSame('confirmed', $current->fresh()->document_state);
        $this->assertSame(0, AuthorizationItem::where('codigo_produto', 'GF-PARAF')->count());
    }

    public function test_catalog_code_is_compared_ignoring_case_and_outer_spaces(): void
    {
        $draft = $this->draft([]);
        $add = fn (string $code) => $this->service->addItem($draft, ['codigo_produto' => $code, 'descricao_produto' => 'Livre', 'quantidade_autorizada' => 1]);

        foreach (['gf-paraf', "  GF-Paraf\t", "\u{00A0}GF-PARAF"] as $code) {
            try {
                $add($code);
                $this->fail("Código aceito: {$code}");
            } catch (DomainException $e) {
                $this->assertStringContainsString('Escolha o produto na lista', $e->getMessage());
            }
        }

        // Acento distingue nos dois bancos.
        $this->assertNotNull($add('GF-PÁRAF')->id);
    }

    public function test_products_differing_only_by_case_are_not_guessed(): void
    {
        $upper = (new ProductTemplate)->forceFill(['id' => 1, 'codigo' => 'AB-1']);
        $lower = (new ProductTemplate)->forceFill(['id' => 2, 'codigo' => 'ab-1']);
        $index = new CatalogCodeIndex([$upper, $lower]);

        $this->assertSame($lower, $index->match('ab-1'));
        $this->assertNull($index->match('Ab-1'));
        $this->assertTrue($index->contains('Ab-1'));
        $this->assertFalse($index->contains(' '));
    }

    public function test_code_of_another_tenant_is_free_text(): void
    {
        $tenantB = Tenant::create(['slug' => 'tenant-b-code', 'name' => 'Tenant B', 'active' => true]);
        ProductTemplate::withoutEvents(fn () => ProductTemplate::forceCreate([
            'tenant_id' => $tenantB->id, 'codigo' => 'B-1', 'nome' => 'Produto B', 'fabricante' => 'DemoMed', 'tipo' => 'consumivel', 'categoria' => 'trauma',
        ]));

        $this->post(route('authorizations.add-item', $this->draft([])), ['codigo_produto' => 'B-1', 'descricao_produto' => 'Livre', 'quantidade_autorizada' => 1])
            ->assertSessionHas('success');
    }

    public function test_revision_form_preselects_the_product_of_an_old_item_with_its_code(): void
    {
        $this->screw->update(['ativo' => false]);
        $current = $this->service->confirm($this->draft(), 'complete');
        // Item gravado antes da regra: código do catálogo, sem produto.
        $legacy = $current->items()->sole();
        $legacy->update(['codigo_produto' => ' gf-paraf', 'descricao_produto' => 'Descrição antiga']);

        $html = $this->tab();

        $this->assertStringContainsString('\\u0022product_template_id\\u0022:'.$this->screw->id.',', $html);
        $this->assertNull($legacy->fresh()->product_template_id);
    }

    public function test_effective_date_requires_a_timezone_and_is_stored_in_utc(): void
    {
        Carbon::setTestNow('2027-01-01 15:00:00');
        $first = $this->draft();

        $this->post(route('authorizations.confirm', $first), ['completeness_status' => 'complete', 'effective_at' => '2027-01-01T11:00'])
            ->assertSessionHasErrors('effective_at');
        $this->assertSame('draft', $first->fresh()->document_state);

        $this->post(route('authorizations.confirm', $first), ['completeness_status' => 'complete', 'effective_at' => '2027-01-01T11:00-03:00'])
            ->assertSessionHas('success');
        $this->assertSame('2027-01-01 14:00:00', $first->fresh()->effective_at->format('Y-m-d H:i:s'));

        // Poucos minutos depois, "agora" no horário de São Paulo substitui a guia.
        Carbon::setTestNow('2027-01-01 15:05:00');
        $second = $this->draft();
        $this->post(route('authorizations.confirm', $second), [
            'completeness_status' => 'complete', 'effective_at' => '2027-01-01T12:05-03:00', 'revision_reason' => 'Complemento',
        ])->assertSessionHas('success');
        $this->assertSame('2027-01-01 15:05:00', $second->fresh()->effective_at->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('datetime="2027-01-01T15:05:00+00:00"', $this->tab());
    }

    private function product(string $code, string $name): ProductTemplate
    {
        return ProductTemplate::create([
            'codigo' => $code, 'nome' => $name, 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma',
        ]);
    }

    private function revise(Authorization $current, array $item): TestResponse
    {
        return $this->post(route('authorizations.revise', $current), [
            'revision_reason' => 'Troca', 'completeness_status' => 'complete', 'items' => [$item + ['quantidade_autorizada' => 1]],
        ]);
    }
}
