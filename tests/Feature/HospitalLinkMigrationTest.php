<?php

namespace Tests\Feature;

use App\Modules\Identity\Domain\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Sem RefreshDatabase: DDL no MySQL confirma a transação do teste. O esquema é recriado antes e depois. */
class HospitalLinkMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        Artisan::call('migrate:fresh', ['--force' => true]);
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2027_01_01_100001_add_hospital_organization_to_surgeries.php');
    }

    private function surgery(Tenant $tenant, string $hospital, array $extra = []): int
    {
        return DB::table('surgeries')->insertGetId($extra + [
            'tenant_id' => $tenant->id, 'hospital' => $hospital, 'data_hora' => '2026-12-01 08:00:00',
            'medico' => 'Dr. Demo', 'paciente' => 'Paciente Demo', 'status' => 'agendada',
        ]);
    }

    public function test_existing_surgeries_get_one_hospital_per_name_and_keep_their_data(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('surgeries', 'hospital_organization_id'));

        $a = Tenant::create(['slug' => 'mig-a', 'name' => 'A']);
        $b = Tenant::create(['slug' => 'mig-b', 'name' => 'B']);
        $ids = [
            $this->surgery($a, 'Hospital Central'),
            $this->surgery($a, '  HOSPITAL CENTRAL '),
            $this->surgery($a, 'Hospital Centro'),
            $this->surgery($a, 'hospital central', ['deleted_at' => '2026-12-02 00:00:00']),
            $this->surgery($b, 'Hospital Central'),
            $this->surgery($a, '   '),
        ];
        // Filhos da cirurgia: recriar a tabela no SQLite não pode apagá-los nem soltá-los.
        DB::table('authorizations')->insert(['tenant_id' => $a->id, 'surgery_id' => $ids[0], 'revision' => 1, 'plano_saude' => 'Operadora Demo', 'document_state' => 'confirmed']);
        DB::table('custody_events')->insert([
            'tenant_id' => $a->id, 'surgery_id' => $ids[0], 'event_uuid' => '00000000-0000-0000-0000-000000000001',
            'event_type' => 'dispatch', 'occurred_at' => '2026-12-01 07:00:00', 'recorded_at' => '2026-12-01 07:00:00',
        ]);

        $check = function () use ($a, $b, $ids) {
            $linked = DB::table('surgeries')->orderBy('id')->pluck('hospital_organization_id', 'id');
            $this->assertNotNull($linked[$ids[0]]);
            $this->assertSame([$linked[$ids[0]], $linked[$ids[0]]], [$linked[$ids[1]], $linked[$ids[3]]]);
            $this->assertCount(3, array_unique([$linked[$ids[0]], $linked[$ids[2]], $linked[$ids[4]]]));
            $this->assertNull($linked[$ids[5]]);
            $this->assertSame(['Hospital Central', 'Hospital Centro'], DB::table('organizations')->where('tenant_id', $a->id)->orderBy('id')->pluck('name')->all());
            $this->assertSame(['Hospital Central'], DB::table('organizations')->where('tenant_id', $b->id)->pluck('name')->all());
            $this->assertSame(3, DB::table('locations')->where('kind', 'hospital_case')->count());
            $this->assertSame('  HOSPITAL CENTRAL ', DB::table('surgeries')->where('id', $ids[1])->value('hospital'));
            $this->assertSame($ids[0], (int) DB::table('authorizations')->value('surgery_id'));
            $this->assertSame($ids[0], (int) DB::table('custody_events')->value('surgery_id'));
        };

        $this->migration()->up();
        $check();

        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('surgeries', 'hospital_organization_id'));
        $this->assertSame($ids[0], (int) DB::table('authorizations')->value('surgery_id'));

        $this->migration()->up();
        $check();
    }
}
