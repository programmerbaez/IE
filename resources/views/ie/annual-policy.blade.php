<section class="card editor">
    <h2>Criterios institucionales · {{ $year->year }}</h2>
    @if(!$preview['policy'])<p>Define los criterios de este año para habilitar el cálculo preliminar.</p>@endif
    @php $policy = $preview['policy'] ?? []; @endphp
    <form class="editor-form" method="post" action="{{ route('annual.policy', $year) }}">
        @csrf
        <input type="hidden" name="version" value="{{ $policyVersion }}">
        <fieldset class="annual-fields" @disabled(!$year->allowsEditing())>
            <legend>Aprobación y desempeño</legend>
            <div class="annual-inputs">
                @foreach([
                    'minimum' => ['Nota mínima por materia', '0.001', 1, 5, true],
                    'precision' => ['Decimales de la nota oficial', 1, 0, 3, true],
                    'allowed_failed' => ['Materias no aprobadas permitidas', 1, 0, 100, true],
                    'annual_minimum' => ['Promedio anual mínimo (opcional)', '0.001', 1, 5, false],
                    'max_absences' => ['Máximo anual de fallas (opcional)', 1, 0, 100000, false],
                    'basic' => ['Umbral Básico', '0.001', 1, 5, true],
                    'high' => ['Umbral Alto', '0.001', 1, 5, true],
                    'superior' => ['Umbral Superior', '0.001', 1, 5, true],
                ] as $key => [$label, $step, $min, $max, $required])
                    <label>{{ $label }}<input type="number" name="{{ $key }}" value="{{ old($key, $policy[$key] ?? $policy['scale'][$key] ?? '') }}" step="{{ $step }}" min="{{ $min }}" max="{{ $max }}" @required($required)></label>
                @endforeach
            </div>
            <label>Mínimos por área (opcional)
                <textarea name="areas" rows="3" maxlength="4000" placeholder="Matemáticas = 3.0">{{ old('areas', collect($policy['areas'] ?? [])->map(fn ($value, $area) => "$area = $value")->implode("\n")) }}</textarea>
                <small>Una línea por área. Usa el nombre exacto del plan de estudios.</small>
            </label>
        </fieldset>
        <fieldset class="annual-fields" @disabled(!$year->allowsEditing())>
            <legend>Recuperación</legend>
            <div class="annual-inputs">
                <label>Intentos por materia (0 deshabilita)
                    <input type="number" name="recovery_attempts" min="0" max="20" required value="{{ old('recovery_attempts', $policy['recovery_attempts'] ?? '') }}">
                </label>
                <label>Nota original mínima para recuperar
                    <input type="number" name="recovery_minimum" min="1" max="5" step="0.001" required value="{{ old('recovery_minimum', $policy['recovery_minimum'] ?? '') }}">
                </label>
                <label>Aplicación de la recuperación
                    <select name="recovery_mode" required>
                        <option value="">Selecciona…</option>
                        @foreach(['highest'=>'Conservar la mayor entre original e intentos','replace'=>'Aplicar el último intento','capped'=>'Mejorar hasta el mínimo aprobatorio'] as $key => $label)
                            <option value="{{ $key }}" @selected(old('recovery_mode', $policy['recovery_mode'] ?? null) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
        </fieldset>
        <fieldset class="annual-fields" @disabled(!$year->allowsEditing())>
            <legend>Casos especiales</legend>
            @php $exceptions = old('exceptions_enabled', isset($policy['exceptions_enabled']) ? (int)$policy['exceptions_enabled'] : ''); @endphp
            <label>¿Permitir decisiones excepcionales justificadas?
                <select name="exceptions_enabled" required>
                    <option value="">Selecciona…</option>
                    <option value="1" @selected((string)$exceptions === '1')>Sí</option>
                    <option value="0" @selected((string)$exceptions === '0')>No</option>
                </select>
            </label>
            <label>Condiciones institucionales para una excepción (opcional)
                <textarea name="exception_notes" rows="3" maxlength="2000">{{ old('exception_notes', $policy['exception_notes'] ?? '') }}</textarea>
            </label>
        </fieldset>
        @if($year->allowsEditing())<div><button class="primary">Guardar criterios</button></div>@endif
    </form>
</section>
