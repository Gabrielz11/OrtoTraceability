<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Evidence\Application\Services\SecurityAuditService;
use App\Modules\Evidence\Domain\Models\SecurityAuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Surgery\Domain\Models\Surgery;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Estados da guia: no máximo uma vigente por cirurgia, substituída só com motivo e por admin. */
class AuthorizationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const ITEMS = [['descricao_produto' => 'Parafuso Demo', 'quantidade_autorizada' => 1]];

    private Surgery $surgery;
    private AuthorizationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs('admin');
        $this->surgery = Surgery::factory()->create(['plano_saude' => 'Operadora Demo']);
        $this->service = app(AuthorizationService::class);
    }

    private function actAs(string $role): User
    {
        $user = User::factory()->create(['tenant_id' => Tenant::ensureDefault()->id, 'role' => $role]);
        $this->actingAs($user);

        return $user;
    }

    private function draft(int $quantity = 1): Authorization
    {
        return $this->service->store($this->surgery, ['plano_saude' => 'Operadora Demo', 'status' => 'recebida'], [
            ['codigo_produto' => 'SCREW', 'descricao_produto' => 'Parafuso Demo', 'quantidade_autorizada' => $quantity],
        ]);
    }

    private function assertRefused(string $fragment, callable $action): void
    {
        try {
            $action();
        } catch (DomainException $e) {
            $this->assertStringContainsString($fragment, $e->getMessage());

            return;
        }
        $this->fail("Deveria ter sido recusado: {$fragment}");
    }

    public function test_instrumentator_confirms_the_first_authorization(): void
    {
        $user = $this->actAs('instrumentator');

        $confirmed = $this->service->confirm($this->draft(), 'complete');

        $this->assertSame('confirmed', $confirmed->document_state);
        $this->assertSame($user->id, $confirmed->confirmed_by);
        $this->assertNull($confirmed->supersedes_id);
    }

    public function test_confirming_a_draft_over_the_current_one_requires_a_reason_and_supersedes_it(): void
    {
        $current = $this->service->confirm($this->draft(6), 'complete', now()->subDay());
        $draft = $this->draft(7);

        $this->assertRefused('Motivo', fn () => $this->service->confirm($draft, 'complete'));
        $this->assertSame('confirmed', $current->fresh()->document_state);
        $this->assertSame('draft', $draft->fresh()->document_state);

        $new = $this->service->confirm($draft, 'complete', reason: 'Guia complementar');

        $this->assertSame('confirmed', $new->document_state);
        $this->assertSame($current->id, $new->supersedes_id);
        $this->assertSame('Guia complementar', $new->revision_reason);
        $this->assertSame('superseded', $current->fresh()->document_state);
        $this->assertSame($new->id, $this->service->resolveEffectiveAuthorization($this->surgery)['authorization']->id);
    }

    public function test_draft_older_than_the_current_one_is_refused(): void
    {
        $older = $this->draft();
        $current = $this->service->confirm($this->draft(), 'complete');

        $this->assertRefused('mais antigo', fn () => $this->service->confirm($older, 'complete', reason: 'Motivo'));
        $this->assertSame('confirmed', $current->fresh()->document_state);
        $this->assertSame('draft', $older->fresh()->document_state);
    }

    public function test_only_the_current_authorization_can_be_revised(): void
    {
        $draft = $this->draft();
        $this->assertRefused('vigente', fn () => $this->service->createRevision($draft, [], self::ITEMS, 'Motivo'));

        $v1 = $this->service->confirm($draft, 'complete');
        $v2 = $this->service->createRevision($v1, [], self::ITEMS, 'Motivo');
        // $v1 ainda diz "confirmed" em memória: vale o estado relido sob lock.
        $this->assertRefused('vigente', fn () => $this->service->createRevision($v1, [], self::ITEMS, 'Motivo'));

        $this->assertSame('superseded', $v1->fresh()->document_state);
        $this->assertSame('confirmed', $v2->fresh()->document_state);
        $this->assertSame(2, Authorization::count());
    }

    public function test_only_admin_replaces_the_current_authorization_even_in_the_service(): void
    {
        $current = $this->service->confirm($this->draft(), 'complete');
        $draft = $this->draft();
        $this->actAs('instrumentator');

        foreach ([
            fn () => $this->service->confirm($draft, 'complete', reason: 'Motivo'),
            fn () => $this->service->createRevision($current, [], self::ITEMS, 'Motivo'),
        ] as $action) {
            try {
                $action();
                $this->fail('Só admin substitui a guia vigente.');
            } catch (AuthorizationException) {
                $this->assertSame('confirmed', $current->fresh()->document_state);
            }
        }
    }

    public function test_replacement_is_effective_between_the_current_one_and_now(): void
    {
        $start = Carbon::parse('2026-12-10 10:00:00', 'UTC');
        $current = $this->service->confirm($this->draft(), 'complete', $start);

        foreach ([$start->copy()->subSecond(), now()->addHour()] as $outside) {
            $this->assertRefused('vigência', fn () => $this->service->createRevision($current, [], self::ITEMS, 'Motivo', effectiveAt: $outside));
            $draft = $this->draft();
            $this->assertRefused('vigência', fn () => $this->service->confirm($draft, 'complete', $outside, 'Motivo'));
        }
        $this->assertSame('confirmed', $current->fresh()->document_state);

        // No limite inferior as duas têm a mesma vigência, e a revisão maior prevalece.
        $new = $this->service->createRevision($current, [], self::ITEMS, 'Motivo', effectiveAt: $start);
        $this->assertSame($new->id, $this->service->resolveEffectiveAuthorization($this->surgery)['authorization']->id);
    }

    public function test_first_authorization_cannot_be_effective_in_the_future(): void
    {
        $draft = $this->draft();

        $this->assertRefused('vigência', fn () => $this->service->confirm($draft, 'complete', now()->addDay()));
    }

    public function test_surgery_authorization_is_the_current_one_and_the_draft_only_when_there_is_none(): void
    {
        $this->assertNull($this->surgery->authorization()->first());

        $first = $this->draft();
        $second = $this->draft();
        $this->assertSame($second->id, $this->surgery->authorization()->first()->id);

        $this->service->confirm($first, 'complete');
        $this->assertSame($first->id, $this->surgery->authorization()->first()->id);
        $this->assertSame($first->id, Surgery::with('authorization')->find($this->surgery->id)->authorization->id);

        $current = $this->service->confirm($second, 'complete', reason: 'Motivo');
        $this->draft();
        $this->assertSame($current->id, $this->surgery->authorization()->first()->id);
        $this->assertSame(0, Surgery::whereDoesntHave('authorization')->count());
    }

    public function test_every_change_is_recorded_in_the_security_trail_without_the_health_plan(): void
    {
        $draft = $this->draft();
        $this->service->update($draft, ['plano_saude' => 'Plano Sigiloso', 'observacoes' => 'Texto livre']);
        $this->service->removeItem($this->service->addItem($draft, ['descricao_produto' => 'Extra', 'quantidade_autorizada' => 1]));
        $this->service->createRevision($this->service->confirm($draft, 'complete'), [], self::ITEMS, 'Motivo');

        $events = SecurityAuditEvent::where('stream', 'authorization')->orderBy('sequence')->get();

        $this->assertSame([
            'authorization.created', 'authorization.updated', 'authorization.item_added',
            'authorization.item_removed', 'authorization.confirmed', 'authorization.revised',
        ], $events->pluck('action')->all());
        $this->assertStringNotContainsString('Sigiloso', $events->toJson());
        $this->assertStringNotContainsString('Texto livre', $events->toJson());
        $this->assertTrue(app(SecurityAuditService::class)->verifyStream($this->surgery->tenant_id, 'authorization')['valid']);
    }

    public function test_authorization_of_another_tenant_is_not_reached_by_the_service(): void
    {
        $draft = $this->draft();
        $tenantB = Tenant::create(['slug' => 'tenant-b-auth', 'name' => 'Tenant B', 'active' => true]);
        $this->actingAs(User::factory()->create(['tenant_id' => $tenantB->id, 'role' => 'admin']));

        $this->assertRefused('não encontrada', fn () => $this->service->confirm($draft, 'complete'));
        $this->assertSame('draft', Authorization::withoutGlobalScope('tenant')->find($draft->id)->document_state);
    }
}
