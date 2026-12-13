<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InstallationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate')->assertSuccessful();
    }

    public function test_first_admin_can_sign_in_without_demo_data_and_cannot_be_recreated(): void
    {
        $this->artisan('ie:admin-inicial')
            ->expectsQuestion('Correo del primer administrador', 'Director@ie.test')
            ->expectsQuestion('Contraseña (12 a 72 bytes)', 'Clave-inicial-123')
            ->expectsQuestion('Confirme la contraseña', 'Clave-inicial-123')
            ->assertSuccessful();
        $admin = User::sole();
        $this->assertSame('admin', $admin->role);
        $this->assertSame('director@ie.test', $admin->email);
        $this->assertTrue(Hash::check('Clave-inicial-123', $admin->password));
        $this->post('/login', ['email' => $admin->email, 'password' => 'Clave-inicial-123'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($admin);
        $this->get(route('dashboard'))->assertOk();
        $this->artisan('ie:admin-inicial')->assertFailed();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_password_mismatch_leaves_installation_without_accounts(): void
    {
        $this->artisan('ie:admin-inicial')
            ->expectsQuestion('Correo del primer administrador', 'admin@ie.test')
            ->expectsQuestion('Contraseña (12 a 72 bytes)', 'Clave-inicial-123')
            ->expectsQuestion('Confirme la contraseña', 'Otra-inicial-123')
            ->assertFailed();
        $this->assertDatabaseCount('users', 0);
    }
}
