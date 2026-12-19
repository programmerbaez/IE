<?php

namespace App\Services;

use App\Models\PasswordResetCode;
use App\Models\User;
use App\Notifications\PasswordChanged;
use App\Notifications\PasswordRecoveryCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordRecovery
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function requestCode(string $email, string $ip): ?string
    {
        $ipKey = 'password-recovery-ip:'.hash('sha256', $ip);
        if (RateLimiter::tooManyAttempts($ipKey, (int) config('auth.password_recovery.max_ip_sends', 8))) {
            return null;
        }
        RateLimiter::hit($ipKey, (int) config('auth.password_recovery.rate_window_minutes', 15) * 60);

        $user = User::query()->where('email', $email)->where('is_active', true)->first();
        if (! $user) {
            return null;
        }

        $now = now();
        $latest = PasswordResetCode::query()->where('user_id', $user->id)->latest('id')->first();
        if ($latest && $latest->sent_at->gt($now->copy()->subSeconds(60))) {
            return null;
        }

        $windowStart = $latest?->send_window_started_at;
        if (! $windowStart || $windowStart->lt($now->copy()->subMinutes((int) config('auth.password_recovery.rate_window_minutes', 15)))) {
            $windowStart = $now;
            $sendCount = 0;
        } else {
            $sendCount = (int) $latest->send_count;
        }
        if ($sendCount >= 3) {
            return null;
        }

        $code = '';
        for ($index = 0; $index < 6; $index++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $challenge = (string) Str::uuid();
        $hash = hash_hmac('sha256', $challenge.':'.$code, (string) config('app.key'));
        $newCount = $sendCount + 1;

        DB::transaction(function () use ($user, $now, $windowStart, $newCount, $challenge, $hash): void {
            PasswordResetCode::query()->where('user_id', $user->id)->whereNull('used_at')
                ->whereNull('revoked_at')->update(['revoked_at' => $now]);
            PasswordResetCode::query()->create([
                'challenge_id' => $challenge, 'user_id' => $user->id, 'code_hash' => $hash,
                'expires_at' => $now->copy()->addMinutes((int) config('auth.password_recovery.lifetime_minutes', 10)), 'send_count' => $newCount,
                'send_window_started_at' => $windowStart, 'sent_at' => $now,
            ]);
            DB::table('authentication_security_audits')->insert([
                'user_id' => $user->id, 'action' => 'recovery_requested', 'occurred_at' => $now,
            ]);
        });

        try {
            Notification::send($user, new PasswordRecoveryCode($code));
        } catch (\Throwable) {
            PasswordResetCode::query()->where('challenge_id', $challenge)->update(['revoked_at' => now()]);
            DB::table('authentication_security_audits')->insert([
                'user_id' => $user->id, 'action' => 'recovery_delivery_failed', 'occurred_at' => now(),
            ]);

            return null;
        }

        return $challenge;
    }

    public function verify(string $challenge, string $code): bool
    {
        return DB::transaction(function () use ($challenge, $code): bool {
            $entry = PasswordResetCode::query()->where('challenge_id', $challenge)->lockForUpdate()->first();
            if (! $entry || $entry->revoked_at || $entry->used_at || $entry->verified_at || $entry->expires_at->isPast()
                || $entry->attempts >= (int) config('auth.password_recovery.max_attempts', 5)) {
                return false;
            }
            $accountKey = 'password-recovery-attempt:'.$entry->user_id;
            if (RateLimiter::tooManyAttempts($accountKey, (int) config('auth.password_recovery.max_account_attempts', 20))) {
                return false;
            }
            RateLimiter::hit($accountKey, (int) config('auth.password_recovery.rate_window_minutes', 15) * 60);
            $entry->increment('attempts');
            $expected = hash_hmac('sha256', $challenge.':'.$code, (string) config('app.key'));
            if (! hash_equals($entry->code_hash, $expected)) {
                DB::table('authentication_security_audits')->insert([
                    'user_id' => $entry->user_id, 'action' => 'recovery_code_rejected', 'occurred_at' => now(),
                ]);

                return false;
            }
            $entry->update(['verified_at' => now()]);
            DB::table('authentication_security_audits')->insert([
                'user_id' => $entry->user_id, 'action' => 'recovery_verified', 'occurred_at' => now(),
            ]);

            return true;
        });
    }

    public function reset(string $challenge, string $password): void
    {
        $user = DB::transaction(function () use ($challenge, $password): User {
            $entry = PasswordResetCode::query()->where('challenge_id', $challenge)->lockForUpdate()->first();
            if (! $entry || ! $entry->verified_at || $entry->used_at || $entry->revoked_at || $entry->expires_at->isPast()) {
                throw ValidationException::withMessages(['code' => 'La recuperación no es válida o ha vencido.']);
            }
            $user = User::query()->whereKey($entry->user_id)->where('is_active', true)->lockForUpdate()->first();
            if (! $user) {
                throw ValidationException::withMessages(['code' => 'La recuperación no es válida o ha vencido.']);
            }
            $entry->update(['used_at' => now()]);
            $values = [
                'password' => Hash::make($password),
                'remember_token' => Str::random(60),
                'updated_at' => now(),
            ];
            if ($user->usesFamilyPortal()) {
                $values['portal_password_required'] = false;
                DB::table('users')->where('id', $user->id)->increment('portal_epoch', 1, $values);
            } else {
                DB::table('users')->where('id', $user->id)->update($values);
            }
            DB::table('sessions')->where('user_id', $user->id)->delete();
            PasswordResetCode::query()->where('user_id', $user->id)->whereNull('used_at')
                ->whereNull('revoked_at')->update(['revoked_at' => now()]);
            DB::table('authentication_security_audits')->insert([
                'user_id' => $user->id, 'action' => 'recovery_completed', 'occurred_at' => now(),
            ]);

            return $user;
        });

        $user->notify(new PasswordChanged);
    }
}
