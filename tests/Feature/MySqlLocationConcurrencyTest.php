<?php

namespace Tests\Feature;

use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\LocationProvisioner;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\Concerns\RunsConcurrentProcesses;
use Tests\TestCase;

/** Pedidos simultâneos sobre o mesmo hospital. Sem RefreshDatabase: os filhos precisam ver os commits. */
class MySqlLocationConcurrencyTest extends TestCase
{
    use BuildsCustodyScenario, RunsConcurrentProcesses;

    private bool $prepared = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDedicatedMysql();
        $this->prepared = true;
        $this->buildCustodyScenario();
    }

    protected function tearDown(): void
    {
        if ($this->prepared) {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            Artisan::call('migrate:fresh', ['--force' => true]);
        }

        parent::tearDown();
    }

    public function test_simultaneous_requests_create_the_hospital_once(): void
    {
        // A leitura anterior fixa a visão da transação: quem perde a corrida precisa enxergar o vencedor mesmo assim.
        $body = sprintf(
            '\Illuminate\Support\Facades\DB::transaction(function () { %s::count(); echo "READY "; app(%s::class)->hospital(%d, "Hospital Disputado"); }); echo "OK";',
            Surgery::class, LocationProvisioner::class, $this->tenant->id
        );
        $processes = [$this->child($this->user->id, $body), $this->child($this->user->id, $body)];
        $before = Location::forTenant($this->tenant->id)->count();

        DB::beginTransaction();
        app(LocationProvisioner::class)->hospital($this->tenant->id, 'Hospital Disputado');
        foreach ($processes as $process) {
            $process->start();
        }
        foreach ($processes as $process) {
            $this->awaitReady($process);
        }
        sleep(1);
        DB::commit();
        foreach ($processes as $process) {
            $process->wait();
        }

        $details = $this->describe($processes[0]) . ' | ' . $this->describe($processes[1]);
        $this->assertSame(['READY OK', 'READY OK'], array_map(fn ($p) => $p->getOutput(), $processes), $details);
        $this->assertSame(1, Organization::where('name', 'Hospital Disputado')->count());
        $this->assertSame($before + 1, Location::forTenant($this->tenant->id)->count());
    }
}
