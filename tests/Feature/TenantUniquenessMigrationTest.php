<?php

namespace Tests\Feature;

use App\Modules\Identity\Domain\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/** Sem RefreshDatabase: DDL no MySQL confirma a transação do teste. O esquema é recriado antes e depois. */
class TenantUniquenessMigrationTest extends TestCase
{
    private int $a;
    private int $b;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->a = Tenant::create(['slug' => 'mig-a', 'name' => 'A'])->id;
        $this->b = Tenant::create(['slug' => 'mig-b', 'name' => 'B'])->id;
    }

    protected function tearDown(): void
    {
        Artisan::call('migrate:fresh', ['--force' => true]);
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2027_01_01_100002_scope_catalog_uniqueness_by_tenant.php');
    }

    private function product(int $tenant, string $code): int
    {
        return DB::table('product_templates')->insertGetId([
            'tenant_id' => $tenant, 'codigo' => $code, 'nome' => 'Demo', 'fabricante' => 'Demo',
            'tipo' => 'implante_esteril', 'categoria' => 'trauma',
        ]);
    }

    private function stock(int $tenant, int $product, string $serial): void
    {
        DB::table('stock_items')->insert(['tenant_id' => $tenant, 'product_template_id' => $product, 'numero_serie' => $serial]);
    }

    private function material(int $tenant, string $serial): void
    {
        DB::table('material_items')->insert([
            'tenant_id' => $tenant, 'nome' => 'Demo', 'lote' => 'L', 'numero_serie' => $serial,
            'validade' => '2035-01-01', 'fabricante' => 'Demo',
        ]);
    }

    private function assertRefused(callable $insert): void
    {
        try {
            $insert();
            $this->fail('O banco deveria recusar a repetição.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_data_that_fits_the_old_rule_survives_rollback_and_reapply(): void
    {
        $product = $this->product($this->a, 'COD-1');
        $this->stock($this->a, $product, 'SN-1');
        $this->material($this->a, 'SN-1');

        $this->migration()->down();
        $this->assertRefused(fn () => $this->product($this->b, 'COD-1'));
        $this->migration()->up();

        $this->assertRefused(fn () => $this->product($this->a, 'COD-1'));
        $this->assertRefused(fn () => $this->stock($this->a, $product, 'SN-1'));
        $this->assertRefused(fn () => $this->material($this->a, 'SN-1'));
        $other = $this->product($this->b, 'COD-1');
        $this->stock($this->b, $other, 'SN-1');
        $this->material($this->b, 'SN-1');
        $this->assertSame([2, 2, 2], [DB::table('product_templates')->count(), DB::table('stock_items')->count(), DB::table('material_items')->count()]);
    }

    public function test_rollback_stops_before_any_change_when_the_data_no_longer_fits(): void
    {
        $first = $this->product($this->a, 'COD-1');
        $second = $this->product($this->b, 'COD-1');
        $this->stock($this->a, $first, 'SN-1');
        $this->stock($this->b, $second, 'SN-1');
        $this->material($this->a, 'SN-2');
        $this->material($this->b, 'SN-2');

        try {
            $this->migration()->down();
            $this->fail('O rollback deveria ter parado.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('com o código COD-1', $e->getMessage());
            $this->assertStringContainsString('com a série SN-1', $e->getMessage());
            $this->assertStringContainsString('com a série SN-2', $e->getMessage());
        }

        // Os índices novos continuam valendo.
        $this->assertRefused(fn () => $this->product($this->a, 'COD-1'));
    }
}
