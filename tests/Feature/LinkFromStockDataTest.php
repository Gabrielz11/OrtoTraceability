<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Item #22: o vínculo com o estoque não inventa validade nem lote.
 */
class LinkFromStockDataTest extends TestCase
{
    use RefreshDatabase;

    private Surgery $surgery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->surgery = Surgery::factory()->create(['status' => 'agendada']);
    }

    private function stockItem(string $tipo, bool $requerLote, array $attributes): StockItem
    {
        $product = ProductTemplate::create([
            'codigo' => 'P-'.$tipo, 'nome' => 'Produto '.$tipo, 'fabricante' => 'OrtoFicta',
            'tipo' => $tipo, 'categoria' => 'trauma', 'requer_lote' => $requerLote,
        ]);

        return StockItem::create($attributes + [
            'product_template_id' => $product->id, 'quantidade' => 3, 'status' => 'em_estoque',
        ]);
    }

    private function link(StockItem $item): TestResponse
    {
        return $this->from(route('surgeries.show', $this->surgery))
            ->post(route('surgeries.link_stock', $this->surgery), ['stock_item_id' => $item->id]);
    }

    private function assertRefused(StockItem $item, string $message): void
    {
        $this->link($item)->assertRedirect()->assertSessionHas('error', $message);

        $this->assertSame(0, Material::withTrashed()->count());
        $this->assertSame(0, DB::table('surgery_material')->count());
        $this->assertSame(3, $item->refresh()->quantidade);
        $this->assertSame('em_estoque', $item->status);
    }

    public function test_implant_without_expiry_date_is_refused(): void
    {
        $this->assertRefused(
            $this->stockItem('implante_esteril', true, ['lote' => 'L-1', 'validade' => null]),
            'Implante sem data de validade não pode ser vinculado à cirurgia.',
        );
    }

    public function test_product_that_requires_lot_is_refused_without_it(): void
    {
        $this->assertRefused(
            $this->stockItem('implante_esteril', true, ['lote' => null, 'validade' => now()->addYear()]),
            'Item sem lote não pode ser vinculado à cirurgia.',
        );
    }

    public function test_instrument_without_expiry_and_lot_is_linked_with_null_fields(): void
    {
        $item = $this->stockItem('instrumental', false, ['numero_serie' => 'SER-77']);

        $this->link($item)->assertSessionHas('success');

        $material = Material::sole();
        $this->assertNull($material->validade);
        $this->assertNull($material->lote);
        $this->assertNull($material->numero_serie);
        $this->assertStringContainsString('Série: SER-77', $material->observacoes);
        $this->assertFalse($material->isExpired());
        $this->assertFalse($material->isNearExpiry());

        $this->get(route('surgeries.show', $this->surgery))->assertOk()->assertSee('Sem lote informado');
        $this->get(route('materials.index'))->assertOk()->assertSee('Sem validade informada');
        $this->get(route('materials.show', $material))->assertOk()->assertSee('Sem validade informada');
        $this->get(route('materials.edit', $material))->assertOk();
        $this->get(route('dashboard'))->assertOk();
        $this->artisan('materials:check-expirations')
            ->expectsOutputToContain('0 vencido(s), 0 próximo(s)')
            ->assertSuccessful();
    }

    public function test_material_without_data_can_be_edited_without_inventing_it(): void
    {
        $this->link($this->stockItem('instrumental', false, []));
        $material = Material::sole();

        $this->put(route('materials.update', $material), [
            'nome' => 'Nome revisado', 'lote' => '', 'validade' => '',
            'fabricante' => 'OrtoFicta', 'status' => 'reservado',
        ])->assertSessionHasNoErrors();

        $material->refresh();
        $this->assertSame('Nome revisado', $material->nome);
        $this->assertNull($material->lote);
        $this->assertNull($material->validade);
    }

    public function test_material_with_data_cannot_have_it_erased_on_edit(): void
    {
        $material = Material::factory()->create();

        $this->put(route('materials.update', $material), [
            'nome' => $material->nome, 'lote' => '', 'validade' => '',
            'fabricante' => $material->fabricante, 'status' => $material->status,
        ])->assertSessionHasErrors(['lote', 'validade']);
    }

    public function test_implant_values_are_copied_unchanged(): void
    {
        $expiry = now()->addMonths(5)->toDateString();
        $item = $this->stockItem('implante_esteril', true, ['lote' => 'LOTE-XYZ', 'validade' => $expiry]);

        $this->link($item)->assertSessionHas('success');

        $material = Material::sole();
        $this->assertSame('LOTE-XYZ', $material->lote);
        $this->assertSame($expiry, $material->validade->toDateString());
    }
}
