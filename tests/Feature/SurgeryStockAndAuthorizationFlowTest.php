<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Authorization\Domain\Models\AuthorizationItem;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Surgery\Application\Services\SurgeryMaterialService;
use App\Modules\Surgery\Domain\Models\Surgery;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SurgeryStockAndAuthorizationFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->user);
    }

    public function test_can_create_surgery_with_procedimento_and_plano_saude(): void
    {
        $response = $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->post(route('surgeries.store'), [
            'procedimento' => 'Cirurgia de Prótese de Quadril',
            'paciente'     => 'Paciente Teste Fluxo',
            'data_hora'    => now()->addDays(2)->format('Y-m-d\TH:i'),
            'hospital'     => 'Hospital São Lucas',
            'plano_saude'  => 'Operadora Demo',
            'medico'       => 'Dr. Carlos Mendes',
            'status'       => 'agendada',
            'observacoes'  => 'Kit completo solicitado.',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('surgeries', [
            'procedimento' => 'Cirurgia de Prótese de Quadril',
            'plano_saude'  => 'Operadora Demo',
            'paciente'     => 'Paciente Teste Fluxo',
        ]);
    }

    public function test_linking_and_unlinking_from_stock_adjusts_stock_quantity(): void
    {
        $surgery = Surgery::factory()->create([
            'status'       => 'agendada',
            'procedimento' => 'Prótese Total de Quadril',
            'plano_saude'  => 'Saúde Fictícia',
        ]);

        $product = ProductTemplate::create([
            'codigo'     => 'TEST-QUAD-54',
            'nome'       => 'Componente Acetabular 54mm',
            'fabricante' => 'OrtoFicta',
            'tipo'       => 'implante_esteril',
            'categoria'  => 'protese_quadril',
        ]);

        $stockItem = StockItem::create([
            'product_template_id' => $product->id,
            'lote'                => 'LOT-TEST-01',
            'validade'            => now()->addMonths(12),
            'tamanho'             => '54mm',
            'quantidade'          => 3,
            'status'              => 'em_estoque',
        ]);

        $service  = app(SurgeryMaterialService::class);
        $material = $service->linkFromStock($surgery, $stockItem);

        $this->assertEquals(2, $stockItem->fresh()->quantidade);
        $this->assertDatabaseHas('surgery_material', [
            'surgery_id'       => $surgery->id,
            'material_item_id' => $material->id,
            'stock_item_id'    => $stockItem->id,
            'acao'             => 'reservado',
        ]);

        // Unlinking returns the unit back to stock
        $service->unlinkMaterial($surgery, $material);
        $this->assertEquals(3, $stockItem->fresh()->quantidade);
    }

    public function test_using_material_outside_authorization_requires_medical_disclaimer(): void
    {
        $surgery = Surgery::factory()->create([
            'status'       => 'agendada',
            'procedimento' => 'Prótese Total de Quadril',
            'plano_saude'  => 'Plano Demo Verde',
        ]);

        $authorization = Authorization::create([
            'surgery_id'         => $surgery->id,
            'plano_saude'        => 'Plano Demo Verde',
            'codigo_autorizacao' => 'GUIA-9988',
            'status'             => 'recebida',
        ]);

        AuthorizationItem::create([
            'authorization_id'      => $authorization->id,
            'codigo_produto'        => 'AUTH-ITEM-01',
            'descricao_produto'     => 'Componente Acetabular Autorizado',
            'quantidade_autorizada' => 1,
            'coberto'               => true,
        ]);

        $extraProduct = ProductTemplate::create([
            'codigo'     => 'EXTRA-ITEM-99',
            'nome'       => 'Âncora de Emergência 3.1mm',
            'fabricante' => 'SuturaFicta',
            'tipo'       => 'implante_esteril',
            'categoria'  => 'trauma',
        ]);

        $stockItem = StockItem::create([
            'product_template_id' => $extraProduct->id,
            'lote'                => 'LOT-EXTRA-01',
            'validade'            => now()->addMonths(12),
            'quantidade'          => 2,
            'status'              => 'em_estoque',
        ]);

        $service  = app(SurgeryMaterialService::class);
        $material = $service->linkFromStock($surgery, $stockItem);

        $this->assertDatabaseHas('surgery_material', [
            'surgery_id'         => $surgery->id,
            'material_item_id'   => $material->id,
            'dentro_autorizacao' => 0,
        ]);

        // Attempting to confirm use without disclaimer throws DomainException
        try {
            $service->markAsUsed($surgery, $material);
            $this->fail('Expected DomainException when disclaimer is missing.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('disclaimer', mb_strtolower($e->getMessage()));
        }

        // Confirming use WITH medical disclaimer succeeds and logs divergence
        $service->markAsUsed($surgery, $material, 'Fratura intraoperatória exigiu fixação de urgência.');

        $this->assertDatabaseHas('surgery_material', [
            'surgery_id'        => $surgery->id,
            'material_item_id'  => $material->id,
            'acao'              => 'usado',
            'justificativa_uso' => 'Fratura intraoperatória exigiu fixação de urgência.',
        ]);

        $this->assertDatabaseHas('divergences', [
            'surgery_id'  => $surgery->id,
            'material_id' => $material->id,
            'rule_name'   => 'MaterialOutsideAuthorizationRule',
        ]);
    }
}
