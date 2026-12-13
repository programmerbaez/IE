<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Group;
use App\Models\Period;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuditOperation
{
    public static function backup(?User $actor, string $id, string $action): void
    {
        DB::table('audit_entries')->insert([
            'actor_id' => $actor?->id, 'actor_name' => $actor?->name ?? 'Sistema',
            'entity' => 'backups', 'entity_id' => 0, 'action' => $action,
            'reason' => 'Copia '.$id, 'occurred_at' => now('UTC')->format('Y-m-d H:i:s.v'),
            'academic_context' => '{}', 'correlation_id' => (string) Str::uuid(),
        ]);
    }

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

    public static function record(string $entity, int $id, string $action, ?array $before, ?array $after, ?AcademicYear $year, ?Group $group = null, ?Period $period = null): void
    {
        $operation = DB::table('audit_operation_context')->where('id', 1)->first();
        if ($operation === null) {
            throw new \LogicException('La auditoría anual requiere una operación activa.');
        }

        DB::table('audit_entries')->insert([
            'actor_id' => $operation->actor_id, 'actor_name' => $operation->actor_name,
            'entity' => $entity, 'entity_id' => $id, 'action' => $action,
            'before_values' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_values' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'reason' => $operation->reason, 'occurred_at' => now('UTC')->format('Y-m-d H:i:s.v'),
            'group_id' => $group?->id, 'period_id' => $period?->id,
            'academic_context' => json_encode([
                'academic_year_id' => $year?->id, 'year' => $year?->year, 'group_code' => $group?->code,
                'previous_group_code' => null, 'period_number' => $period?->number,
            ], JSON_THROW_ON_ERROR),
            'correlation_id' => $operation->correlation_id, 'batch_size' => $operation->batch_size,
        ]);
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
