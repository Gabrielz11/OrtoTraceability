<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantScopedUniquenessTest extends TestCase
{
    use RefreshDatabase;

    private User $a;
    private User $b;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->a, $this->b] = array_map(
            fn (string $slug) => User::factory()->create(['role' => 'admin', 'tenant_id' => Tenant::create(['slug' => $slug, 'name' => $slug])->id]),
            ['uni-a', 'uni-b'],
        );
    }

    private function createProduct(User $user, string $code)
    {
        return $this->actingAs($user)->post(route('stock.products.store'), [
            'codigo' => $code, 'nome' => 'Parafuso Demo', 'fabricante' => 'Demo',
            'tipo' => 'implante_esteril', 'categoria' => 'trauma', 'requer_numero_serie' => 1,
        ]);
    }

    private function receive(User $user, ProductTemplate $product, string $serial)
    {
        return $this->actingAs($user)->post(route('stock.items.store', $product), ['lote' => 'L-1', 'numero_serie' => $serial, 'quantidade' => 1]);
    }

    private function createMaterial(User $user, string $serial)
    {
        return $this->actingAs($user)->post(route('materials.store'), [
            'nome' => 'Placa Demo', 'lote' => 'L-1', 'numero_serie' => $serial, 'validade' => '2035-01-01',
            'fabricante' => 'Demo', 'status' => 'em_estoque',
        ]);
    }

    public function test_two_tenants_use_the_same_code_and_serial(): void
    {
        foreach ([$this->a, $this->b] as $user) {
            $this->createProduct($user, 'COD-1')->assertSessionHasNoErrors();
            $product = ProductTemplate::forTenant($user->tenant_id)->sole();
            $this->receive($user, $product, 'SN-1')->assertSessionHasNoErrors();
            $this->createMaterial($user, 'SN-1')->assertSessionHasNoErrors();
        }

        $this->assertSame(2, ProductTemplate::withoutGlobalScope('tenant')->where('codigo', 'COD-1')->count());
        $this->assertSame(2, StockItem::withoutGlobalScope('tenant')->where('numero_serie', 'SN-1')->count());
        $this->assertSame(2, Material::withoutGlobalScope('tenant')->where('numero_serie', 'SN-1')->count());
    }

    public function test_repetition_inside_the_tenant_is_still_refused(): void
    {
        $this->createProduct($this->a, 'COD-1');
        $first = ProductTemplate::sole();
        $this->createProduct($this->a, 'COD-1')->assertSessionHasErrors('codigo');
        $this->createProduct($this->a, 'COD-2')->assertSessionHasNoErrors();
        $second = ProductTemplate::where('codigo', 'COD-2')->sole();

        $this->receive($this->a, $first, 'SN-1');
        $this->receive($this->a, $first, 'SN-1')->assertSessionHasErrors('numero_serie');
        // Como no ledger, a série é única dentro do produto.
        $this->receive($this->a, $second, 'SN-1')->assertSessionHasNoErrors();
        $this->createMaterial($this->a, 'SN-1');
        $this->createMaterial($this->a, 'SN-1')->assertSessionHasErrors('numero_serie');

        $this->assertSame(2, StockItem::count());
        $this->assertSame(1, Material::count());
    }

    public function test_keeping_the_own_code_and_serial_on_update_is_accepted(): void
    {
        $this->createProduct($this->a, 'COD-1');
        $this->createMaterial($this->a, 'SN-1');
        $product = ProductTemplate::sole();
        $material = Material::sole();

        $this->put(route('stock.products.update', $product), [
            'codigo' => 'COD-1', 'nome' => 'Outro nome', 'fabricante' => 'Demo', 'tipo' => 'implante_esteril', 'categoria' => 'trauma',
        ])->assertSessionHasNoErrors();
        $this->put(route('materials.update', $material), [
            'nome' => 'Outro nome', 'lote' => 'L-1', 'numero_serie' => 'SN-1', 'validade' => '2035-01-01',
            'fabricante' => 'Demo', 'status' => 'em_estoque',
        ])->assertSessionHasNoErrors();
    }
}
