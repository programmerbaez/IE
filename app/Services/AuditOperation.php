<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuditOperation
{
    /**
     * SQLite serializa las escrituras. El contexto existe solo en esta transacción
     * y se elimina antes de confirmar cualquier modificación.
     */
    public static function run(User $actor, ?string $reason, int $batchSize, Closure $write): mixed
    {
        return DB::transaction(function () use ($actor, $reason, $batchSize, $write) {
            $current = $actor->fresh();
            abort_unless($current?->is_active && $current->role === $actor->role, 403);
            DB::table('audit_operation_context')->insert([
                'id' => 1,
                'actor_id' => $actor->id,
                'actor_name' => $current->name,
                'reason' => $reason,
                'correlation_id' => (string) Str::uuid(),
                'batch_size' => $batchSize,
            ]);

            $result = $write();
            DB::table('audit_operation_context')->where('id', 1)->delete();

            return $result;
        });
    }

    public static function version(Model ...$records): string
    {
        $snapshots = array_map(static function (Model $record): array {
            $attributes = Arr::except($record->getRawOriginal(), ['password', 'remember_token']);
            ksort($attributes);

            return [$record->getTable(), $attributes];
        }, $records);

        return hash_hmac('sha256', serialize($snapshots), config('app.key'));
    }
}
