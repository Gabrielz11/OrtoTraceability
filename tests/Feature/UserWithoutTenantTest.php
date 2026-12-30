<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserWithoutTenantTest extends TestCase
{
    use RefreshDatabase;

    private Surgery $surgery;

    private User $orphan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->surgery = Surgery::factory()->create();

        $user = User::factory()->create(['role' => 'admin']);
        DB::table('users')->where('id', $user->id)->update(['tenant_id' => null]);
        $this->orphan = User::findOrFail($user->id);
    }

    public function test_user_without_tenant_sees_no_records(): void
    {
        $this->actingAs($this->orphan);

        $this->assertSame(0, Surgery::count());
        $this->get(route('surgeries.show', $this->surgery->id))->assertNotFound();
    }

    public function test_user_without_tenant_cannot_create_records(): void
    {
        $this->actingAs($this->orphan);

        $this->expectException(AuthorizationException::class);

        Surgery::factory()->create();
    }

    public function test_login_of_user_without_tenant_is_refused_with_a_message(): void
    {
        $this->post('/login', ['email' => $this->orphan->email, 'password' => 'password'])
            ->assertRedirect()
            ->assertSessionHasErrors([
                'email' => 'Sua conta não está vinculada a uma organização. Contate o administrador.',
            ]);

        $this->assertGuest();
    }

    public function test_cli_and_queues_without_user_keep_the_previous_behaviour(): void
    {
        $this->assertSame(1, Surgery::count());
        $this->assertSame(Tenant::ensureDefault()->id, Surgery::factory()->create()->tenant_id);
    }
}
