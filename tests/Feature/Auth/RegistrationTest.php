<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_does_not_exist(): void
    {
        $this->get('/register')->assertNotFound();

        $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertNotFound();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_role_defaults_to_the_least_privileged_profile(): void
    {
        DB::table('users')->insert([
            'name' => 'Sem perfil',
            'email' => 'sem.perfil@example.com',
            'password' => 'irrelevante',
        ]);

        $this->assertSame('auditor', DB::table('users')->value('role'));
    }
}
