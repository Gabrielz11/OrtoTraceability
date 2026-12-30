<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Surgery\Domain\Models\Surgery;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AuthorizationRevisionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Surgery $surgery;
    private AuthorizationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $tenant = Tenant::ensureDefault();
        $this->user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);
        $this->actingAs($this->user);

        $this->surgery = Surgery::factory()->create([
            'procedimento' => 'Artroplastia Total de Quadril',
            'plano_saude'  => 'Operadora Demo',
            'status'       => 'agendada',
        ]);

        $this->service = app(AuthorizationService::class);
    }

    /**
     * AT-08: Revisão de autorização confirmada preserva versão anterior e snapshot consulta a correta.
     */
    public function test_confirmed_authorization_revision_preserves_history_and_snapshot_lookup(): void
    {
        $t1 = Carbon::parse('2026-12-10 10:00:00', 'UTC');
        $t2 = Carbon::parse('2026-12-15 14:00:00', 'UTC');

        $v1 = $this->service->store($this->surgery, [
            'plano_saude'        => 'Operadora Demo',
            'codigo_autorizacao' => 'GUIA-V1',
            'status'             => 'recebida',
        ], [
            ['codigo_produto' => 'SCREW', 'descricao_produto' => 'Parafuso Demo', 'quantidade_autorizada' => 6, 'coberto' => true],
        ]);

        $v1 = $this->service->confirm($v1, 'complete', $t1);
        $this->assertEquals(1, $v1->revision);
        $this->assertEquals('confirmed', $v1->document_state);

        // Tentativa de editar v1 confirmada deve ser bloqueada (BR-011)
        try {
            $this->service->update($v1, ['codigo_autorizacao' => 'MUTATED']);
            $this->fail('Autorização confirmada não deveria ser editável.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('revisão', mb_strtolower($e->getMessage()));
        }

        // Criar revisão v2 (autorizando 7 parafusos) preservando v1
        $v2 = $this->service->createRevision(
            previous: $v1,
            data: ['codigo_autorizacao' => 'GUIA-V2'],
            items: [
                ['codigo_produto' => 'SCREW', 'descricao_produto' => 'Parafuso Demo', 'quantidade_autorizada' => 7, 'coberto' => true],
            ],
            reason: 'Autorização complementar aprovada pelo convênio com evidência.',
            completenessStatus: 'complete',
            effectiveAt: $t2
        );

        $this->assertEquals(2, $v2->revision);
        $this->assertEquals($v1->id, $v2->supersedes_id);
        $this->assertEquals('superseded', $v1->fresh()->document_state);
        $this->assertEquals(6, $v1->fresh()->items->first()->quantidade_autorizada);

        // Snapshot em 2026-12-12 retorna v1 (6); snapshot em 2026-12-16 retorna v2 (7)
        $snap1 = $this->service->resolveEffectiveAuthorization($this->surgery, Carbon::parse('2026-12-12 12:00:00', 'UTC'));
        $this->assertEquals('COMPLETE', $snap1['outcome']);
        $this->assertEquals($v1->id, $snap1['authorization']->id);
        $this->assertEquals(6, $snap1['authorization']->items->first()->quantidade_autorizada);

        $snap2 = $this->service->resolveEffectiveAuthorization($this->surgery, Carbon::parse('2026-12-16 12:00:00', 'UTC'));
        $this->assertEquals('COMPLETE', $snap2['outcome']);
        $this->assertEquals($v2->id, $snap2['authorization']->id);
        $this->assertEquals(7, $snap2['authorization']->items->first()->quantidade_autorizada);
    }

    /**
     * AT-09: Autorização ausente ou parcial/incompleta retorna UNKNOWN, nunca 0.
     */
    public function test_missing_or_incomplete_authorization_returns_unknown(): void
    {
        // Sem nenhuma autorização cadastrada -> UNKNOWN
        $missing = $this->service->resolveEffectiveAuthorization($this->surgery);
        $this->assertEquals('UNKNOWN', $missing['outcome']);
        $this->assertNull($missing['authorization']);
        $this->assertContains('confirmed_authorization_revision', $missing['missing_inputs']);

        // Autorização confirmada mas marcada como incompleta -> UNKNOWN
        $partial = $this->service->store($this->surgery, [
            'plano_saude' => 'Operadora Demo',
            'status'      => 'parcial',
        ]);
        $this->service->confirm($partial, 'incomplete');

        $res = $this->service->resolveEffectiveAuthorization($this->surgery);
        $this->assertEquals('UNKNOWN', $res['outcome']);
        $this->assertContains('authorization_completeness:incomplete', $res['missing_inputs']);

        // Autorização explicitamente marcada como não aplicável -> NOT_APPLICABLE
        $na = $this->service->createRevision(
            previous: $partial,
            data: ['status' => 'nao_recebida'],
            items: [],
            reason: 'Caso particular sem convênio conforme política.',
            completenessStatus: 'not_applicable'
        );
        $resNa = $this->service->resolveEffectiveAuthorization($this->surgery);
        $this->assertEquals('NOT_APPLICABLE', $resNa['outcome']);
        $this->assertEquals($na->id, $resNa['authorization']->id);
    }
}
