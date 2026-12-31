<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Evidence\Application\Services\SecurityAuditService;
use App\Modules\Evidence\Domain\Models\SecurityAuditEvent;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

/**
 * Lacuna C: usuário é desativado, nunca excluído. Roda também em MySQL (phpunit.mysql.xml).
 */
class UserDeactivationTest extends TestCase
{
    use BuildsCustodyScenario, RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustodyScenario();

        // Um operador que deixa rastro nas duas trilhas, além do admin do cenário.
        $this->operator = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'admin']);
        $this->actingAs($this->operator);
        $this->stock(3);
        app(SecurityAuditService::class)->record('governance', 'case.created', 'surgery', (string) $this->surgery->id);
        Auth::logout();
        Auth::forgetGuards();
    }

    private function deactivate(User $user)
    {
        return $this->artisan('user:deactivate', ['email' => $user->email]);
    }

    private function assertTrailIsIntact(): void
    {
        $this->assertSame($this->operator->id, CustodyEvent::withoutGlobalScope('tenant')->value('actor_user_id'));
        $audit = app(SecurityAuditService::class);
        $this->assertTrue($audit->verifyStream($this->tenant->id, 'governance')['valid']);
    }

    public function test_account_deletion_route_no_longer_exists(): void
    {
        $this->actingAs($this->operator)->delete('/profile', ['password' => 'password'])->assertStatus(405);

        $this->assertNotNull($this->operator->fresh());
        $this->assertTrailIsIntact();
    }

    public function test_user_cannot_be_physically_deleted(): void
    {
        $this->expectException(LogicException::class);
        $this->operator->delete();
    }

    public function test_deactivation_keeps_actor_history_and_hash_chain(): void
    {
        $this->deactivate($this->operator)->assertSuccessful();

        $this->assertNotNull($this->operator->fresh()->deactivated_at);
        $this->assertTrailIsIntact();

        $this->artisan('user:activate', ['email' => $this->operator->email])->assertSuccessful();
        $this->assertNull($this->operator->fresh()->deactivated_at);

        $trail = SecurityAuditEvent::withoutGlobalScope('tenant')->where('stream', 'user_access')->orderBy('sequence')->get();
        $this->assertSame(['user.deactivated', 'user.reactivated'], $trail->pluck('action')->all());
        $this->assertSame([(string) $this->operator->id], $trail->pluck('subject_id')->unique()->all());
        $this->assertTrue(app(SecurityAuditService::class)->verifyStream($this->tenant->id, 'user_access')['valid']);
    }

    public function test_deactivated_user_loses_login_session_and_tokens(): void
    {
        $credentials = ['email' => $this->operator->email, 'password' => 'password'];
        $this->post('/login', $credentials);
        $this->get('/')->assertOk();
        $token = $this->operator->createToken('api')->plainTextToken;

        $this->deactivate($this->operator)->assertSuccessful();
        Auth::forgetGuards();

        $this->get('/')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->post('/login', $credentials)->assertSessionHasErrors('email');
        $this->assertGuest();

        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/stats')->assertUnauthorized();
        // Um token emitido depois da desativação também não vale.
        Auth::forgetGuards();
        $this->withToken($this->operator->fresh()->createToken('novo')->plainTextToken)->getJson('/api/stats')->assertUnauthorized();
    }

    public function test_last_active_admin_of_the_tenant_cannot_be_deactivated(): void
    {
        $this->deactivate($this->operator)->assertSuccessful();

        $this->deactivate($this->user)
            ->expectsOutputToContain('último administrador')
            ->assertFailed();

        $this->assertNull($this->user->fresh()->deactivated_at);
    }
}
