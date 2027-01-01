<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * O kiosk fica exposto numa sala: a página e o endpoint da lista levam só o que a tela usa.
 */
class KioskDataTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = [
        'Zuleica', 'Quintanilha', 'Vasconcelos', 'MEDICO-SENTINELA', 'OBS-DA-CIRURGIA',
        'JUSTIFICATIVA-SIGILOSA', 'NOTA-DO-MATERIAL', 'PLANO-SIGILOSO',
    ];

    public function test_kiosk_page_shows_initials_procedure_and_hospital_and_nothing_else(): void
    {
        [$surgery, $material] = $this->surgeryWithMaterial();
        Auth::logout();

        $html = $this->get($this->kioskUrl($surgery))->assertOk()
            ->assertSee('Paciente: Z. Q. V.')
            ->assertSee('Artroplastia Demo')
            ->assertSee('Hospital Demo')
            ->assertSee($material->nome)
            ->getContent();

        $this->assertNoSecrets($html);
        foreach (['justificativa_uso', 'observacoes', 'paciente&quot;', 'medico'] as $key) {
            $this->assertStringNotContainsString($key, $html);
        }
    }

    public function test_materials_status_returns_only_the_fields_the_screen_uses(): void
    {
        [$surgery, $material] = $this->surgeryWithMaterial();

        $response = $this->getJson("/api/surgeries/{$surgery->id}/materials-status")->assertOk();

        $this->assertSame(['materials' => [[
            'id'           => $material->id,
            'nome'         => 'Placa Demo',
            'lote'         => 'L-KIOSK',
            'numero_serie' => 'SN-KIOSK',
            'pivot'        => ['acao' => 'usado'],
        ]]], $response->json());
        $this->assertNoSecrets($response->getContent());
    }

    public function test_initials_skip_name_particles_and_missing_procedure_is_said_so(): void
    {
        [$surgery] = $this->surgeryWithMaterial(['paciente' => ' érica  da Silva e souza ', 'procedimento' => null]);
        Auth::logout();

        $this->get($this->kioskUrl($surgery))->assertOk()
            ->assertSee('Paciente: É. S. S.')
            ->assertSee('Procedimento não informado');
    }

    private function surgeryWithMaterial(array $attributes = []): array
    {
        $this->actingAs(User::factory()->create(['tenant_id' => Tenant::ensureDefault()->id, 'role' => 'admin']));

        $surgery = Surgery::factory()->create($attributes + [
            'paciente'     => 'Zuleica Quintanilha de Vasconcelos',
            'medico'       => 'MEDICO-SENTINELA',
            'procedimento' => 'Artroplastia Demo',
            'hospital'     => 'Hospital Demo',
            'plano_saude'  => 'PLANO-SIGILOSO',
            'observacoes'  => 'OBS-DA-CIRURGIA',
        ]);
        $material = Material::factory()->create([
            'nome'         => 'Placa Demo',
            'lote'         => 'L-KIOSK',
            'numero_serie' => 'SN-KIOSK',
            'observacoes'  => 'NOTA-DO-MATERIAL',
        ]);
        $surgery->materials()->attach($material->id, ['acao' => 'usado', 'justificativa_uso' => 'JUSTIFICATIVA-SIGILOSA']);

        return [$surgery, $material];
    }

    private function kioskUrl(Surgery $surgery): string
    {
        return URL::temporarySignedRoute('display.surgery', now()->addHour(), ['surgery' => $surgery->id]);
    }

    private function assertNoSecrets(string $content): void
    {
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
    }
}
