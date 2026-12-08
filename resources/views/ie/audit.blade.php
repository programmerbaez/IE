@use('App\Models\AuditEntry')
@php
    $viewRoute = $scoreId === null ? 'audit.index' : 'audit.score';
    $exportRoute = $scoreId === null ? 'audit.export' : 'audit.score.export';
    $routeParameters = $scoreId === null ? [] : ['scoreId' => $scoreId];
@endphp
<x-ie-layout :title="$scoreId === null ? 'Auditoría y trazabilidad' : 'Historial de la calificación #'.$scoreId">
    <x-slot:actions>
        @if($scoreId !== null)
            <a class="soft" href="{{ route('audit.index') }}"><x-lucide-arrow-left class="icon"/> Auditoría</a>
        @endif
        <a class="primary" href="{{ route($exportRoute, $routeParameters + $filters) }}"><x-lucide-download class="icon"/> Exportar CSV</a>
    </x-slot:actions>

    <form class="card audit-filters editor-form" method="get" action="{{ route($viewRoute, $routeParameters) }}">
        @if(isset($filters['correlation']))
            <input type="hidden" name="correlation" value="{{ $filters['correlation'] }}">
        @endif
        <label>Responsable
            <select name="actor">
                <option value="">Todos</option>
                <option value="system" @selected(($filters['actor'] ?? null) === 'system')>Sistema</option>
                @foreach($actors as $id => $label)<option value="{{ $id }}" @selected((string)$id === ($filters['actor'] ?? null))>{{ $label }} · #{{ $id }}</option>@endforeach
            </select>
        </label>
        <label>Desde <input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label>
        <label>Hasta <input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label>
        @if($scoreId === null)
            <label>Entidad
                <select name="entity">
                    <option value="">Todas</option>
                    @foreach(AuditEntry::ENTITIES as $key => $label)<option value="{{ $key }}" @selected($key === ($filters['entity'] ?? null))>{{ $label }}</option>@endforeach
                </select>
            </label>
        @endif
        <label>Acción
            <select name="action">
                <option value="">Todas</option>
                @foreach(AuditEntry::ACTIONS as $key => $label)<option value="{{ $key }}" @selected($key === ($filters['action'] ?? null))>{{ $label }}</option>@endforeach
            </select>
        </label>
        <label>Grupo
            <select name="group">
                <option value="">Todos</option>
                @foreach($groups as $group)<option value="{{ $group->id }}" @selected((string)$group->id === ($filters['group'] ?? null))>{{ $group->code ?? 'Grupo' }} · #{{ $group->id }}</option>@endforeach
            </select>
        </label>
        <label>Período
            <select name="period">
                <option value="">Todos</option>
                @foreach($periods as $period)<option value="{{ $period->period_id }}" @selected((string)$period->period_id === ($filters['period'] ?? null))>{{ $period->year ? $period->year.' · ' : '' }}P{{ $period->number ?? '?' }} · #{{ $period->period_id }}</option>@endforeach
            </select>
        </label>
        <div class="toolbar audit-filter-actions">
            <button class="soft"><x-lucide-filter class="icon"/> Filtrar</button>
            @if($filters)<a class="soft" href="{{ route($viewRoute, $routeParameters) }}">Limpiar filtros</a>@endif
        </div>
    </form>
    @if(isset($filters['correlation']))
        <p class="audit-correlation"><span class="badge blue">Operación</span> <code>{{ $filters['correlation'] }}</code></p>
    @endif

    <section class="card scroll-table audit-table" aria-label="Historial de cambios">
        <table>
            <thead><tr><th scope="col">Fecha</th><th scope="col">Responsable</th><th scope="col">Operación</th><th scope="col">Contexto</th><th scope="col">Detalle</th></tr></thead>
            <tbody>
                @forelse($entries as $entry)
                    @php
                        $before = $entry->before_values ?? [];
                        $after = $entry->after_values ?? [];
                        $context = $entry->academic_context;
                        $localTime = \Carbon\CarbonImmutable::parse($entry->occurred_at, 'UTC')->timezone(config('app.timezone'));
                    @endphp
                    <tr>
                        <td><time datetime="{{ $localTime->toIso8601String() }}">{{ $localTime->format('d/m/Y H:i:s') }}</time></td>
                        <td>{{ $entry->actor_name }} @if($entry->actor_id)<small>#{{ $entry->actor_id }}</small>@endif</td>
                        <td>
                            <span class="badge blue">{{ AuditEntry::ACTIONS[$entry->action] ?? $entry->action }}</span>
                            <span>{{ AuditEntry::ENTITIES[$entry->entity] ?? $entry->entity }} #{{ $entry->entity_id }}</span>
                        </td>
                        <td>
                            @if($context['year'])<span>{{ $context['year'] }}</span>@endif
                            @if($context['group_code'])<span>Grupo {{ $context['group_code'] }}</span>@endif
                            @if($context['previous_group_code'] && $context['previous_group_code'] !== $context['group_code'])
                                <small>Anterior {{ $context['previous_group_code'] }}</small>
                            @endif
                            @if($context['period_number'])<span>P{{ $context['period_number'] }}</span>@endif
                        </td>
                        <td>
                            <div class="toolbar">
                                @if($entry->entity === 'scores' && $scoreId === null)
                                    <a class="audit-score-link" href="{{ route('audit.score', $entry->entity_id) }}">Historial de la nota</a>
                                @endif
                                <a class="audit-score-link" href="{{ route('audit.index', ['correlation' => $entry->correlation_id]) }}">
                                    {{ $entry->batch_size > 1 ? 'Lote de '.$entry->batch_size.' filas' : 'Ver operación' }}
                                </a>
                            </div>
                            <details class="audit-details">
                                <summary>Antes y después</summary>
                                @if($entry->reason)<p class="audit-value"><strong>Motivo</strong> {{ $entry->reason }}</p>@endif
                                <table>
                                    <thead><tr><th scope="col">Campo</th><th scope="col">Antes</th><th scope="col">Después</th></tr></thead>
                                    <tbody>
                                        @foreach(array_keys($before + $after) as $field)
                                            @php $previous = $before[$field] ?? null; $current = $after[$field] ?? null; @endphp
                                            @continue($previous === $current)
                                            <tr>
                                                <th scope="row">{{ AuditEntry::FIELD_LABELS[$field] ?? $field }}</th>
                                                <td class="audit-value">{{ $previous ?? '—' }}</td>
                                                <td class="audit-value">{{ $current ?? '—' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </details>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">No hay movimientos para los filtros seleccionados.</td></tr>
                @endforelse
            </tbody>
        </table>
        @if($entries->hasPages() || !$entries->onFirstPage())
            <div class="pagination">{{ $entries->links() }}</div>
        @endif
    </section>
</x-ie-layout>
