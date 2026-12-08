<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_academic_accounts_cannot_be_registered_publicly(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'test-password-123',
            'password_confirmation' => 'test-password-123',
        ])->assertNotFound();
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }
}
