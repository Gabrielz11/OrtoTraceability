<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Material\Domain\Models\MaterialLifecycleEvent;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Validation\Domain\Models\Divergence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Plano de saúde nas divergências, IP nos eventos de ciclo de vida e validade da URL do kiosk.
 */
class DivergenceAndKioskExposureTest extends TestCase
{
    use RefreshDatabase;

    private const PLANO = 'PLANO-SIGILOSO';

    private const IP = '203.0.113.7';

    public function test_divergences_api_omits_the_health_plan_of_records_already_stored(): void
    {
        $this->actingAsRole('auditor');
        $surgery = Surgery::factory()->create();
        $divergence = Divergence::create([
            'material_id' => Material::factory()->create()->id,
            'surgery_id'  => $surgery->id,
            'rule_name'   => 'MaterialOutsideAuthorizationRule',
            'severity'    => 'warning',
            'message'     => 'Divergencia sintetica.',
            'context'     => ['justificativa_uso' => 'Justificativa sintetica.', 'plano_saude' => self::PLANO],
            'status'      => 'open',
            'occurred_at' => now(),
        ]);

        $response = $this->getJson('/api/divergences')->assertOk();

        $this->assertStringNotContainsString(self::PLANO, $response->getContent());
        $this->assertSame(['justificativa_uso' => 'Justificativa sintetica.'], $response->json('data.0.context'));
        // O registro gravado não é alterado.
        $this->assertSame(self::PLANO, $divergence->fresh()->context['plano_saude']);
    }

    public function test_using_a_material_outside_authorization_does_not_copy_the_health_plan(): void
    {
        $this->actingAsRole('admin');
        $surgery = Surgery::factory()->create(['status' => 'agendada', 'plano_saude' => self::PLANO]);
        $material = Material::factory()->create(['status' => 'reservado']);
        $surgery->materials()->attach($material->id, ['acao' => 'reservado', 'dentro_autorizacao' => false]);

        $this->post(route('surgeries.use', [$surgery, $material]), ['justificativa_uso' => 'Justificativa sintetica.'])
            ->assertRedirect();

        $divergence = Divergence::where('rule_name', 'MaterialOutsideAuthorizationRule')->firstOrFail();
        $this->assertSame(['justificativa_uso' => 'Justificativa sintetica.'], $divergence->context);
    }

    public function test_divergences_api_is_restricted_to_admin_and_auditor(): void
    {
        $this->actingAsRole('instrumentator');
        $this->getJson('/api/divergences')->assertForbidden();

        $this->actingAsRole('auditor');
        $this->getJson('/api/divergences')->assertOk();

        $this->actingAsRole('admin');
        $this->getJson('/api/divergences')->assertOk();
    }

    public function test_material_api_does_not_return_the_ip_of_lifecycle_events(): void
    {
        $user = $this->actingAsRole('admin');
        $material = Material::factory()->create();
        $event = MaterialLifecycleEvent::create([
            'material_id' => $material->id,
            'event_type'  => 'material.received',
            'actor_id'    => $user->id,
            'actor_role'  => 'admin',
            'occurred_at' => now(),
            'payload'     => ['ip' => self::IP, 'stock_item_id' => 7],
        ]);

        $show = $this->getJson("/api/materials/{$material->id}")->assertOk();
        $timeline = $this->getJson("/api/materials/{$material->id}/timeline")->assertOk();

        $this->assertSame(['stock_item_id' => 7], $show->json('data.lifecycleEvents.0.payload'));
        $this->assertSame(['stock_item_id' => 7], $timeline->json('data.0.payload'));
        $this->assertStringNotContainsString(self::IP, $show->getContent() . $timeline->getContent());
        $this->assertSame(self::IP, $event->fresh()->payload['ip']);
    }

    public function test_kiosk_url_expires_after_the_configured_time(): void
    {
        $this->actingAsRole('admin');
        $surgery = Surgery::factory()->create();
        $url = $this->getJson(route('surgeries.display_url', $surgery))->assertOk()->json('url');
        Auth::logout();

        $this->get($url)->assertOk();

        $this->travel(11)->hours();
        $this->get($url)->assertOk();

        $this->travel(61)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_kiosk_refuses_a_signed_url_without_expiration(): void
    {
        $this->actingAsRole('admin');
        $surgery = Surgery::factory()->create();
        Auth::logout();

        // Formato das URLs geradas antes da validade: a assinatura continua correta.
        $this->get(URL::signedRoute('display.surgery', ['surgery' => $surgery->id]))->assertForbidden();
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create(['tenant_id' => Tenant::ensureDefault()->id, 'role' => $role]);
        $this->actingAs($user);

        return $user;
    }
}
