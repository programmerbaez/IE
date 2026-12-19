<?php

namespace Tests\Feature\Auth;

use App\Models\PasswordResetCode;
use App\Models\User;
use App\Notifications\PasswordChanged;
use App\Notifications\PasswordRecoveryCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_request_is_generic_and_sends_an_otp(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $response = $this->post(route('password.email'), ['email' => $user->email]);

        $response->assertSessionHas('status');
        Notification::assertSentTo($user, PasswordRecoveryCode::class);
        $this->assertDatabaseHas('password_reset_codes', ['user_id' => $user->id]);
    }

    public function test_reset_form_is_denied_until_a_session_bound_code_is_verified(): void
    {
        $this->get(route('password.reset.form'))->assertRedirect(route('password.request'));
    }

    public function test_verified_otp_resets_password_once_and_revokes_challenge(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->post(route('password.email'), ['email' => $user->email]);
        $challenge = session('password_recovery_challenge');
        $entry = PasswordResetCode::where('challenge_id', $challenge)->firstOrFail();
        $notification = Notification::sent($user, PasswordRecoveryCode::class)->first();
        $code = $notification->code;

        $this->post(route('password.otp.verify'), ['code' => str_split($code)])->assertRedirect(route('password.reset.form'));
        $this->post(route('password.otp.update'), [
            'password' => 'new-password', 'password_confirmation' => 'new-password',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
        $this->assertNotNull($entry->fresh()->used_at);
        Notification::assertSentTo($user, PasswordChanged::class);
        $this->post(route('password.otp.update'), [
            'password' => 'another-password', 'password_confirmation' => 'another-password',
        ])->assertRedirect(route('password.request'));
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_invalid_code_is_limited_to_five_attempts(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        RateLimiter::clear('password-recovery-attempt:'.$user->id);
        $this->post(route('password.email'), ['email' => $user->email]);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post(route('password.otp.verify'), ['code' => 'AAAAAA']);
        }
        $this->assertSame(5, PasswordResetCode::firstOrFail()->attempts);
    }

    public function test_recovery_code_expires_after_ten_minutes(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        $entry = PasswordResetCode::firstOrFail();
        $this->assertLessThanOrEqual(1, abs($entry->expires_at->diffInSeconds(now()->addMinutes(10))));
        $this->assertSame(10, config('auth.password_recovery.lifetime_minutes'));
    }
}
