<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Sem vínculo entre material e cirurgia não há uso: a exigência de justificativa depende do pivot.
 */
class UnlinkedMaterialUseTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = ['surgery_material', 'divergences', 'material_lifecycle_events', 'audit_logs'];

    public static function links(): array
    {
        return ['sem vínculo' => [false], 'vinculado a outra cirurgia' => [true]];
    }

    #[DataProvider('links')]
    public function test_use_is_refused_before_any_write(bool $linkedElsewhere): void
    {
        $this->actingAs(User::factory()->create(['role' => 'instrumentator']));
        $material = Material::factory()->create(['status' => 'reservado']);
        $surgery = Surgery::factory()->create(['status' => 'agendada']);

        if ($linkedElsewhere) {
            Surgery::factory()->create(['status' => 'agendada'])->materials()
                ->attach($material->id, ['acao' => 'reservado', 'dentro_autorizacao' => false]);
        }

        $before = $this->snapshot();

        $this->post(route('surgeries.use', [$surgery, $material]))
            ->assertRedirect()
            ->assertSessionHas('error', 'Material não está vinculado a esta cirurgia.');

        $this->assertSame('reservado', $material->fresh()->status);
        $this->assertSame($before, $this->snapshot());
    }

    private function snapshot(): array
    {
        return collect(self::TABLES)
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }
}
