<?php

namespace Tests\Feature;

use App\Modules\Identity\Domain\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Só as recusas. O caminho de sucesso apaga o banco e é executado apenas pelo mantenedor.
 */
class DemoResetCommandTest extends TestCase
{
    use RefreshDatabase;

    private function sentinel(): void
    {
        Tenant::create(['slug' => 'sentinela', 'name' => 'Sentinela', 'active' => true]);
    }

    private function assertSentinelSurvived(): void
    {
        $this->assertDatabaseHas('tenants', ['slug' => 'sentinela']);
    }

    public function test_demo_reset_is_refused_outside_local(): void
    {
        $this->sentinel();

        foreach (['production', 'staging', 'testing'] as $environment) {
            $this->app['env'] = $environment;
            $this->artisan('demo:reset')->assertFailed();
        }

        $this->app['env'] = 'testing';
        $this->assertSentinelSurvived();
    }

    public function test_demo_reset_is_refused_when_the_typed_name_does_not_match(): void
    {
        $this->sentinel();
        $this->app['env'] = 'local';
        $database = (string) config('database.connections.' . config('database.default') . '.database');

        $this->artisan('demo:reset')
            ->expectsQuestion("Digite o nome do banco ({$database}) para apagar todos os dados", 'sim')
            ->assertFailed();

        $this->app['env'] = 'testing';
        $this->assertSentinelSurvived();
    }
}
