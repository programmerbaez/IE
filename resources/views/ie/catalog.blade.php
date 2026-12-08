<x-ie-layout :title="$title">
    <div class="catalog-grid">
        <section class="card scroll-table">
            <table>
                <thead><tr>
                    @foreach($fields as $name => [$label])
                        @if($name !== 'password')<th>{{ $label }}</th>@endif
                    @endforeach
                    <th scope="col"><span class="sr-only">Acciones</span></th>
                </tr></thead>
                <tbody>
                @forelse($records as $entry)
                    <tr @class(['editing' => $entry->id === $record?->id])>
                        @foreach($fields as $name => $field)
                            @continue($name === 'password')
                            @php $value = in_array($name, ['title', 'specialty'], true) ? $entry->teacher?->{$name} : $entry->{$name}; @endphp
                            <td>
                                @if(($field[2] ?? null) === 'boolean')
                                    <span @class(['badge', 'green' => $value, 'muted' => !$value])>{{ $value ? 'Sí' : 'No' }}</span>
                                @elseif($name === 'status')
                                    <span @class(['badge', 'green' => $value === 'active', 'muted' => $value !== 'active'])>{{ $options[$name][$value] ?? $value }}</span>
                                @else
                                    {{ $options[$name][$value] ?? $value ?? '—' }}
                                @endif
                            </td>
                        @endforeach
                        <td>
                            @if($section === 'students')<a class="soft" href="{{ route('annual.history', $entry) }}" aria-label="Historial académico"><x-lucide-history class="icon"/></a>@endif
                            <a class="soft" href="{{ route('catalog.index', ['section'=>$section,'id'=>$entry->id,'page'=>$records->currentPage()]) }}" aria-label="Editar registro"><x-lucide-pencil class="icon"/></a></td>
                    </tr>
                @empty
                    <tr><td colspan="{{ count($fields) + 1 }}">Aún no hay registros.</td></tr>
                @endforelse
                </tbody>
            </table>
            @if($records->hasPages())<div class="pagination">{{ $records->links() }}</div>@endif
        </section>
        <section class="card editor">
            <h2>{{ $record ? 'Editar registro' : 'Nuevo registro' }}</h2>
            @if($errors->any())
                <div class="form-errors" role="alert">
                    @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                </div>
            @endif
            <form method="post" action="{{ route('catalog.save', ['section' => $section, 'id' => $record?->id]) }}" class="editor-form">
                @csrf
                @if($version)<input type="hidden" name="version" value="{{ $version }}">@endif
                @foreach($fields as $name => $field)
                    @php
                        [$label, $rules] = $field;
                        $type = $field[2] ?? 'text';
                        $value = $record && in_array($name, ['title','specialty'], true) ? $record->teacher?->{$name} : $record?->{$name};
                        $value ??= match($name) {'editing_enabled' => 1, 'is_current','is_active' => $section === 'teachers' ? 1 : 0, 'status' => 'active', 'weight' => 25, default => null};
                        if (!$errors->has('version')) {
                            $value = old($name, $value);
                        }
                        $required = str_starts_with($rules, 'required') || ($name === 'password' && !$record);
                    @endphp
                    <label>{{ $label }}
                        @if(isset($options[$name]))
                            <select name="{{ $name }}" @required($required)>
                                <option value="">Selecciona…</option>
                                @foreach($options[$name] as $option => $optionLabel)
                                    <option value="{{ $option }}" @selected((string)$option === (string)$value)>{{ $optionLabel }}</option>
                                @endforeach
                            </select>
                        @else
                            <input name="{{ $name }}" type="{{ $type === 'password' ? 'password' : ($type === 'date' || $type === 'email' ? $type : (str_contains($rules, 'integer') ? 'number' : 'text')) }}"
                                   value="{{ $type === 'password' ? '' : $value }}" @required($required) @if($type === 'password') autocomplete="new-password" @endif>
                        @endif
                    </label>
                @endforeach
                @if($section === 'periods' && $record?->consolidated_at !== null && !$record->is_active)
                    <label>Motivo de reapertura
                        <textarea name="reason" rows="2" maxlength="1000">{{ $errors->has('version') ? '' : old('reason') }}</textarea>
                    </label>
                @endif
                <div class="toolbar"><button class="primary"><x-lucide-save class="icon"/> Guardar</button>
                    @if($record)<a class="soft" href="{{ route('catalog.index', $section) }}">Cancelar</a>@endif
                </div>
            </form>
            @if($record)
                <form class="delete-form" method="post" action="{{ route('catalog.destroy', [$section, $record]) }}" x-data @submit="if (!confirm('¿Eliminar este registro?')) $event.preventDefault()">
                    @csrf @method('DELETE')
                    <input type="hidden" name="version" value="{{ $version }}">
                    <button class="danger"><x-lucide-trash-2 class="icon"/> Eliminar registro</button>
                </form>
            @endif
        </section>
    </div>
    @if($periodWeights->isNotEmpty())
        <section class="card quick">
            <h2>Pesos por año lectivo</h2>
            <p><small>Guarda los cuatro pesos juntos. Deben sumar 100 %.</small></p>
            @foreach($periodWeights as $year)
                <form class="editor-form weights-form" method="post" action="{{ route('catalog.weights', $year) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ \App\Services\AuditOperation::version(...$year->periods) }}">
                    <strong>{{ $year->year }}</strong>
                    @foreach($year->periods as $item)
                        <label>P{{ $item->number }} (%)
                            <input type="number" name="weights[{{ $item->number }}]" min="1" max="100" value="{{ $item->weight }}" required>
                        </label>
                    @endforeach
                    <button class="soft"><x-lucide-save class="icon"/> Guardar pesos</button>
                </form>
            @endforeach
        </section>
    @endif
</x-ie-layout>
