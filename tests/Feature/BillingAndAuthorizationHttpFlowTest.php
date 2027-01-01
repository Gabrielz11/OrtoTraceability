<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Cobrança com várias linhas pela tela e passos 4, 11 e 13 do fluxo de ouro. */
class BillingAndAuthorizationHttpFlowTest extends TestCase
{
    use RefreshDatabase;

    private Surgery $surgery;
    private ProductTemplate $screw;
    private ProductTemplate $plate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs('instrumentator');
        $this->surgery = Surgery::factory()->create(['plano_saude' => 'Operadora Demo']);
        $this->screw = $this->product('GF-PARAF', 'Parafuso Demo');
        $this->plate = $this->product('GF-PLACA', 'Placa Demo');
    }

    private function actAs(string $role): void
    {
        $this->actingAs(User::factory()->create(['tenant_id' => Tenant::ensureDefault()->id, 'role' => $role]));
    }

    private function product(string $code, string $name): ProductTemplate
    {
        return ProductTemplate::create([
            'codigo' => $code, 'nome' => $name, 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma',
        ]);
    }

    private function invoice(array $extra = [], string $screws = '8'): array
    {
        return $extra + [
            'document_ref' => 'GF-FAT-1',
            'lines'        => [
                ['product_template_id' => $this->screw->id, 'business_line_key' => 'L1', 'quantity' => $screws, 'unit_price' => '350.00', 'currency' => 'brl', 'line_type' => 'charge'],
                ['product_template_id' => $this->plate->id, 'business_line_key' => 'L2', 'quantity' => '1', 'unit_price' => '1200.00', 'currency' => 'BRL', 'line_type' => 'charge'],
            ],
        ];
    }

    private function bill(array $payload)
    {
        return $this->post(route('surgeries.billing.store', $this->surgery), $payload);
    }

    public function test_golden_flow_steps_4_11_and_13(): void
    {
        // Passo 4: guia com 6 parafusos e 1 placa, confirmada como completa.
        $this->post(route('authorizations.store', $this->surgery), ['plano_saude' => 'Operadora Demo', 'status' => 'recebida'])->assertSessionHas('success');
        $draft = Authorization::sole();
        foreach ([[$this->screw, 6], [$this->plate, 1]] as [$product, $quantity]) {
            $this->post(route('authorizations.add-item', $draft), ['product_template_id' => $product->id, 'quantidade_autorizada' => $quantity, 'coberto' => 1])
                ->assertSessionHas('success');
        }
        $this->post(route('authorizations.confirm', $draft), ['completeness_status' => 'complete'])->assertSessionHas('success');
        $this->assertSame([1, 'confirmed'], [$draft->fresh()->revision, $draft->fresh()->document_state]);

        // Passo 11: fatura com duas linhas em uma revisão.
        $this->actAs('auditor');
        $this->bill($this->invoice())->assertSessionHas('success');
        $observation = BillingObservation::with('lines')->sole();
        $this->assertSame([1, 2], [$observation->revision, $observation->lines->count()]);
        $this->assertSame(['2800.0000', '1200.0000'], $observation->lines->sortBy('id')->pluck('total_amount')->values()->all());
        $this->assertSame('GF-PARAF', $observation->lines->sortBy('id')->first()->product_ref);

        // Passo 13: o admin revisa a guia para 7 parafusos.
        $this->actAs('admin');
        $this->post(route('authorizations.revise', $draft), [
            'revision_reason'     => 'Complemento aprovado',
            'completeness_status' => 'complete',
            'items'               => [
                ['product_template_id' => $this->screw->id, 'quantidade_autorizada' => 7, 'coberto' => 1],
                ['product_template_id' => $this->plate->id, 'quantidade_autorizada' => 1, 'coberto' => 1],
            ],
        ])->assertSessionHas('success');
        $this->assertSame('superseded', $draft->fresh()->document_state);
        $this->assertSame(7, $this->surgery->authorization()->first()->items->firstWhere('codigo_produto', 'GF-PARAF')->quantidade_autorizada);
    }

    public function test_repeating_a_submission_does_not_create_another_revision(): void
    {
        $this->actAs('auditor');
        $this->bill($this->invoice())->assertSessionHas('success');
        $this->bill($this->invoice())->assertSessionHas('success');
        $this->bill($this->invoice(['revision_reason' => 'Reenvio']))->assertSessionHas('success');

        $this->assertSame(1, BillingObservation::count());
    }

    public function test_changed_document_needs_a_reason_and_supersedes_the_previous_one(): void
    {
        $this->actAs('auditor');
        $this->bill($this->invoice());
        $first = BillingObservation::sole();

        $this->bill($this->invoice(screws: '7'))->assertSessionHas('error');
        $this->assertSame(1, BillingObservation::count());

        $this->get(route('surgeries.show', ['surgery' => $this->surgery, 'tab' => 'evidence', 'corrigir' => $first->id]))
            ->assertOk()
            ->assertSee('name="supersedes_id" value="' . $first->id . '"', false)
            ->assertSee('8.0000')
            ->assertSee('1200.0000');

        $correction = ['supersedes_id' => $first->id, 'revision_reason' => 'Quantidade corrigida'];
        $this->bill($this->invoice($correction, '7'))->assertSessionHas('success');
        $this->assertSame('superseded', $first->fresh()->document_state);
        $this->assertSame($first->id, BillingObservation::where('revision', 2)->sole()->supersedes_id);

        // Formulário aberto antes da correção não sobrescreve a revisão atual.
        $this->bill($this->invoice($correction, '6'))->assertSessionHas('error');
        $this->assertSame(2, BillingObservation::count());
    }

    public function test_decimals_are_text_and_invalid_input_records_nothing(): void
    {
        $this->actAs('auditor');

        $this->bill($this->invoice(screws: '350,00'))->assertSessionHasErrors('lines.0.quantity');
        $this->bill($this->invoice(screws: '1e3'))->assertSessionHasErrors('lines.0.quantity');
        $this->bill(['document_ref' => 'X', 'lines' => []])->assertSessionHasErrors('lines');
        $this->assertSame(0, BillingObservation::count());

        $this->bill($this->invoice(screws: '0.3333'))->assertSessionHas('success');
        $this->assertSame('116.6550', BillingObservation::sole()->lines()->where('business_line_key', 'L1')->sole()->total_amount);
    }

    public function test_correction_of_another_case_is_refused(): void
    {
        $this->actAs('auditor');
        $this->bill($this->invoice());
        $first = BillingObservation::sole();
        $other = Surgery::factory()->create();

        $this->post(route('surgeries.billing.store', $other), $this->invoice(['supersedes_id' => $first->id, 'revision_reason' => 'X']))
            ->assertSessionHas('error');
        $this->assertSame(1, BillingObservation::count());
    }
}
