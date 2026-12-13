@use('Illuminate\Support\Number')
<x-ie-layout title="Copias de seguridad">
    <x-slot:actions>
        <form method="post" action="{{ route('backups.create') }}">
            @csrf
            <button class="primary"><x-lucide-database-backup class="icon"/> Crear copia ahora</button>
        </form>
    </x-slot:actions>

    @if($errors->any())
        <div class="form-errors" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif

    @if($preview || $verified)
        @php $manifest = $preview['manifest'] ?? $verified; @endphp
        <section class="card editor context break-words">
            <div class="toolbar">
                <h2>{{ $preview ? 'Confirmar restauración' : 'Copia verificada' }}</h2>
                <span class="badge green"><x-lucide-shield-check class="icon"/> Verificada</span>
            </div>
            <p class="mt-2 text-sm">Copia <code>{{ $preview['id'] ?? $verified['id'] }}</code> · {{ $manifest['created_at'] }}</p>
            <p class="text-sm">Versión de IE: {{ $manifest['ie_version'] }} · Esquema: {{ $manifest['schema'] }} · Archivos: {{ count($manifest['files']) }}</p>
            @if($preview)
                <p class="mt-3 text-sm">Se guardó una copia del estado actual: <code>{{ $preview['safety'] }}</code>.</p>
                <p class="form-errors" role="alert">La restauración reemplazará los datos actuales por los de la copia seleccionada. Tu sesión se cerrará.</p>
                <form method="post" action="{{ route('backups.restore', $preview['id']) }}" class="editor-form">
                    @csrf
                    <input type="hidden" name="token" value="{{ $preview['token'] }}">
                    <label class="max-w-sm">Escribe RESTAURAR para confirmar
                        <input name="confirmation" pattern="RESTAURAR" autocomplete="off" required>
                    </label>
                    <div class="toolbar">
                        <button class="danger">Restaurar copia</button>
                        <a class="soft" href="{{ route('backups.index') }}">Cancelar</a>
                    </div>
                </form>
            @endif
        </section>
    @endif

    <section class="card editor context">
        <div class="toolbar">
            <h2>Configuración</h2>
            <span class="badge {{ $settings['enabled'] ? 'green' : 'muted' }}">
                {{ $settings['enabled'] ? 'Diaria a las '.$settings['time'] : 'Solo manual' }}
            </span>
        </div>
        <form method="post" action="{{ route('backups.settings') }}" class="editor-form">
            @csrf
            @method('PUT')
            <div class="annual-inputs">
                <label>Subcarpeta privada
                    <input name="folder" value="{{ old('folder', $settings['folder']) }}" pattern="[A-Za-z0-9_\-]+" required>
                    <small>Solo letras sin tilde, números, guion y guion bajo.</small>
                </label>
                <label class="content-start">Copias válidas a conservar
                    <input type="number" name="keep" min="1" max="365" required value="{{ old('keep', $settings['keep']) }}">
                    <small>Entre 1 y 365 copias.</small>
                </label>
                <label class="content-start">Hora de la copia diaria
                    <input type="time" name="time" required value="{{ old('time', $settings['time']) }}">
                    <small>{{ config('app.timezone') }}</small>
                </label>
            </div>
            <div class="toolbar justify-between">
                <label class="annual-confirm">
                    <input type="checkbox" name="enabled" value="1" @checked(old('folder') !== null ? old('enabled') : $settings['enabled'])>
                    Activar copia diaria
                </label>
                <button class="soft">Guardar configuración</button>
            </div>
        </form>
    </section>

    <aside class="context flex items-start gap-2 text-sm text-slate-700">
        <x-lucide-shield-check class="icon shrink-0"/>
        <p>Las copias están cifradas. Guarda la clave <code>APP_KEY</code> en un lugar seguro fuera del servidor y separado de las copias. Sin ella no podrás restaurarlas. Consulta el README para configurar la tarea diaria y recuperar los datos.</p>
    </aside>

    <section class="card" aria-labelledby="backups-heading">
        <div class="toolbar p-4">
            <h2 id="backups-heading">Copias disponibles</h2>
            <span class="badge blue">{{ count($backups) }}</span>
            <code class="break-all text-sm text-slate-600">{{ $settings['folder'] }}/</code>
        </div>
        <ul class="divide-y divide-zinc-200 border-t border-zinc-200">
            @forelse($backups as $backup)
                @php $date = $backup['created_at']->copy()->timezone(config('app.timezone')); @endphp
                <li class="flex flex-wrap items-center justify-between gap-3 p-4" x-data>
                    <div class="min-w-0">
                        <div class="toolbar">
                            <time class="font-semibold tabular-nums" datetime="{{ $date->toIso8601String() }}">{{ $date->format('d/m/Y H:i:s') }}</time>
                            <span class="badge muted">{{ Number::fileSize($backup['size'], 2) }}</span>
                        </div>
                        <small class="break-all font-mono">{{ $backup['id'] }}</small>
                    </div>
                    <div class="toolbar" role="group" aria-label="Acciones de la copia del {{ $date->format('d/m/Y H:i:s') }}">
                        <form method="post" action="{{ route('backups.verify', $backup['id']) }}">
                            @csrf
                            <button class="soft"><x-lucide-shield-check class="icon"/> Verificar</button>
                        </form>
                        <form method="post" action="{{ route('backups.download', $backup['id']) }}">
                            @csrf
                            <button class="soft"><x-lucide-download class="icon"/> Descargar</button>
                        </form>
                        <form method="post" action="{{ route('backups.prepare', $backup['id']) }}">
                            @csrf
                            <button class="soft">Preparar restauración</button>
                        </form>
                        <button type="button" class="danger" @click="$refs.deletion.showModal()" aria-haspopup="dialog"><x-lucide-trash-2 class="icon"/> Eliminar</button>
                    </div>
                    <dialog x-ref="deletion" class="card editor w-96 backdrop:bg-slate-900/40" aria-labelledby="delete-{{ $backup['id'] }}" @close="$el.querySelector('form').reset()">
                        <h2 id="delete-{{ $backup['id'] }}">Eliminar copia</h2>
                        <p class="mt-2 text-sm">Se eliminará definitivamente la copia del {{ $date->format('d/m/Y H:i:s') }}.</p>
                        <small class="break-all font-mono">{{ $backup['id'] }}</small>
                        <form method="post" action="{{ route('backups.delete', $backup['id']) }}" class="editor-form">
                            @csrf
                            @method('DELETE')
                            <label>Escribe ELIMINAR para confirmar
                                <input name="confirmation" pattern="ELIMINAR" autocomplete="off" required>
                            </label>
                            <div class="toolbar">
                                <button class="danger">Eliminar copia</button>
                                <button type="button" class="soft" @click="$refs.deletion.close()">Cancelar</button>
                            </div>
                        </form>
                    </dialog>
                </li>
            @empty
                <li class="p-6 text-center text-sm text-slate-600">Todavía no hay copias en esta carpeta.</li>
            @endforelse
        </ul>
    </section>
</x-ie-layout>
