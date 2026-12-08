<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditController extends Controller
{
    public function index(Request $request): View
    {
        return $this->history($request);
    }

    public function score(Request $request, int $scoreId): View
    {
        return $this->history($request, $scoreId);
    }

    private function history(Request $request, ?int $scoreId = null): View
    {
        $filters = $this->filters($request);
        $entries = $this->query($filters, $scoreId)->latest('id')->simplePaginate(25)->appends($filters);
        $actors = AuditEntry::whereNotNull('actor_id')->selectRaw('actor_id, max(actor_name) as label')
            ->groupBy('actor_id')->orderBy('label')->pluck('label', 'actor_id');

        $groups = DB::query()->fromSub(
            AuditEntry::whereNotNull('group_id')->selectRaw("group_id as id, json_extract(academic_context, '$.group_code') as code")
                ->unionAll(AuditEntry::whereNotNull('before_group_id')->selectRaw("before_group_id as id, json_extract(academic_context, '$.previous_group_code') as code")),
            'historical_groups',
        )->selectRaw('id, max(code) as code')->groupBy('id')->orderByRaw('CAST(max(code) AS INTEGER)')->get();
        $periods = AuditEntry::whereNotNull('period_id')->selectRaw("period_id, max(json_extract(academic_context, '$.year')) as year, max(json_extract(academic_context, '$.period_number')) as number")
            ->groupBy('period_id')->orderByDesc('year')->orderBy('number')->get();

        return view('ie.audit', compact('entries', 'filters', 'actors', 'groups', 'periods', 'scoreId'));
    }

    public function export(Request $request, ?int $scoreId = null): StreamedResponse
    {
        $query = $this->query($this->filters($request), $scoreId);

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            $this->csv($output, ['ID', 'Fecha (UTC)', 'Usuario ID', 'Responsable', 'Acción', 'Entidad', 'Registro ID', 'Grupo ID', 'Grupo anterior ID', 'Período ID', 'Motivo', 'Antes', 'Después', 'Contexto', 'Correlación', 'Filas enviadas']);
            foreach ($query->lazyByIdDesc(500) as $entry) {
                $this->csv($output, [
                    $entry->id, $entry->occurred_at, $entry->actor_id, $entry->actor_name,
                    AuditEntry::ACTIONS[$entry->action] ?? $entry->action,
                    AuditEntry::ENTITIES[$entry->entity] ?? $entry->entity, $entry->entity_id, $entry->group_id,
                    $entry->before_group_id, $entry->period_id, $entry->reason,
                    $entry->getRawOriginal('before_values'), $entry->getRawOriginal('after_values'),
                    $entry->getRawOriginal('academic_context'), $entry->correlation_id, $entry->batch_size,
                ]);
            }
            fclose($output);
        }, 'auditoria-academica.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function csv($output, array $row): void
    {
        $safe = array_map(static function (mixed $value): string {
            $text = (string) $value;
            $formula = preg_match('/^(?:[\p{Z}\p{C}]*[=+\-@＝＋－＠]|[\t\r\n])/u', $text);

            return $formula ? "'".$text : $text;
        }, $row);
        fputcsv($output, $safe, ',', '"', '');
    }

    private function filters(Request $request): array
    {
        $validator = Validator::make($request->query(), [
            'actor' => ['nullable', 'regex:/^(system|[1-9][0-9]{0,18})$/D'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'entity' => ['nullable', Rule::in(array_keys(AuditEntry::ENTITIES))],
            'action' => ['nullable', Rule::in(array_keys(AuditEntry::ACTIONS))],
            'group' => ['nullable', 'integer', 'min:1'],
            'period' => ['nullable', 'integer', 'min:1'],
            'correlation' => ['nullable', 'regex:/^[a-f0-9-]{32,36}$/D'],
        ]);
        abort_if($validator->fails(), 422, $validator->errors()->first());

        return array_filter($validator->validated(), static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private function query(array $filters, ?int $scoreId): Builder
    {
        $query = AuditEntry::query();
        foreach (['entity' => 'entity', 'action' => 'action', 'period' => 'period_id', 'correlation' => 'correlation_id'] as $filter => $field) {
            if (isset($filters[$filter])) {
                $query->where($field, $filters[$filter]);
            }
        }
        if ($scoreId !== null) {
            $query->where('entity', 'scores')->where('entity_id', $scoreId);
        }
        if (isset($filters['actor'])) {
            $filters['actor'] === 'system' ? $query->whereNull('actor_id') : $query->where('actor_id', $filters['actor']);
        }
        if (isset($filters['group'])) {
            $query->where(fn (Builder $group) => $group->where('group_id', $filters['group'])->orWhere('before_group_id', $filters['group']));
        }
        if (isset($filters['from'])) {
            $query->where('occurred_at', '>=', $this->date($filters['from'])->utc()->toDateTimeString());
        }
        if (isset($filters['to'])) {
            $query->where('occurred_at', '<', $this->date($filters['to'])->addDay()->utc()->toDateTimeString());
        }

        return $query;
    }

    private function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, config('app.timezone'))->startOfDay();
    }
}
