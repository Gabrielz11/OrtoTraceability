<?php

namespace Tests\Feature;

use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/** Sem RefreshDatabase: DDL no MySQL confirma a transação do teste. O esquema é recriado antes e depois. */
class AuthorizationUniquenessMigrationTest extends TestCase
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
        return require database_path('migrations/2026_12_31_100005_add_unique_revision_and_current_authorization.php');
    }

    private function row(Surgery $surgery, int $revision, string $state, ?string $effectiveAt = null): int
    {
        return DB::table('authorizations')->insertGetId([
            'tenant_id' => $surgery->tenant_id, 'surgery_id' => $surgery->id, 'revision' => $revision,
            'plano_saude' => 'Operadora Demo', 'document_state' => $state, 'effective_at' => $effectiveAt,
        ]);
    }

    private function states(Surgery $surgery): array
    {
        return DB::table('authorizations')->where('surgery_id', $surgery->id)->orderBy('revision')->pluck('document_state')->all();
    }

    public function test_duplicates_are_refused_by_the_database(): void
    {
        [$surgery, $other] = [Surgery::factory()->create(), Surgery::factory()->create()];
        $this->row($surgery, 1, 'superseded');
        $this->row($surgery, 2, 'superseded');
        $this->row($surgery, 3, 'confirmed');
        $this->row($surgery, 4, 'draft');
        $this->row($surgery, 5, 'draft');
        $this->row($other, 1, 'confirmed');

        foreach ([[3, 'draft'], [6, 'confirmed']] as [$revision, $state]) {
            try {
                $this->row($surgery, $revision, $state);
                $this->fail("Deveria recusar a revisão {$revision} em {$state}.");
            } catch (UniqueConstraintViolationException) {
                $this->assertCount(5, $this->states($surgery));
            }
        }
    }

    public function test_existing_confirmed_duplicates_keep_the_one_the_audit_uses(): void
    {
        $migration = $this->migration();
        $migration->down();
        [$surgery, $future, $single] = [Surgery::factory()->create(), Surgery::factory()->create(), Surgery::factory()->create()];
        $this->row($surgery, 1, 'confirmed', '2026-12-10 10:00:00');
        $chosen = $this->row($surgery, 2, 'confirmed', '2026-12-20 10:00:00');
        $this->row($surgery, 3, 'confirmed', '2026-12-15 10:00:00');
        $this->row($surgery, 4, 'draft');
        $this->row($future, 1, 'confirmed', '2026-12-10 10:00:00');
        $this->row($future, 2, 'confirmed', '2037-01-01 00:00:00');
        $this->row($single, 1, 'confirmed');

        $audited = fn () => app(AuthorizationService::class)->resolveEffectiveAuthorization($surgery, now())['authorization']->id;
        $this->assertSame($chosen, $audited());

        $migration->up();

        $this->assertSame(['superseded', 'confirmed', 'superseded', 'draft'], $this->states($surgery));
        $this->assertSame(['confirmed', 'superseded'], $this->states($future));
        $this->assertSame(['confirmed'], $this->states($single));
        $this->assertSame($chosen, $audited());

        // Reverter e aplicar de novo não altera mais nada.
        $migration->down();
        $migration->up();
        $this->assertSame(['superseded', 'confirmed', 'superseded', 'draft'], $this->states($surgery));
    }

    public function test_repeated_revision_stops_the_migration_before_any_change(): void
    {
        $migration = $this->migration();
        $migration->down();
        $surgery = Surgery::factory()->create();
        $first = $this->row($surgery, 1, 'confirmed', '2026-12-10 10:00:00');
        $second = $this->row($surgery, 1, 'confirmed', '2026-12-11 10:00:00');

        try {
            $migration->up();
            $this->fail('A migration deveria ter parado.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("cirurgia {$surgery->id}, revisão 1: guias {$first}, {$second}", $e->getMessage());
        }
        $this->assertSame(['confirmed', 'confirmed'], $this->states($surgery));
    }
}
