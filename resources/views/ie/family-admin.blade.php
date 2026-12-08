<x-ie-layout title="Administración del portal">
    @if($errors->any())<div class="form-errors" role="alert">{{ $errors->first() }}</div>@endif
    <nav class="segments context" aria-label="Administración del portal">
        @foreach(['guardians'=>'Acudientes','students'=>'Estudiantes','publication'=>'Publicaciones','announcements'=>'Comunicados'] as $key=>$label)
            <a class="segment {{ $section === $key ? 'selected' : '' }}" href="{{ route('family.admin.index',['section'=>$key]) }}">{{ $label }}</a>
        @endforeach
    </nav>
    @if($section !== 'announcements')
        <form class="card editor toolbar context" method="get" action="{{ route('family.admin.index') }}">
            <input type="hidden" name="section" value="{{ $section }}"><label>Buscar por nombre <input name="q" value="{{ $term }}"></label><button class="soft">Consultar</button>
        </form>
    @endif
    @if($section === 'guardians')
        <details class="card editor context statistics-details"><summary>Crear perfil de acudiente</summary>
            <form class="editor-form" method="post" action="{{ route('family.admin.create') }}">@csrf
                <div class="annual-inputs">
                    <label>Nombres<input name="first_name" required maxlength="100"></label><label>Apellidos<input name="last_name" required maxlength="100"></label>
                    <label>Tipo de documento<input name="document_type" maxlength="15"></label><label>Número de documento<input name="document_number" maxlength="30"></label>
                    <label>Teléfono<input name="phone" type="tel" maxlength="35"></label>
                </div><div><button class="primary">Crear perfil</button></div>
            </form>
        </details>
        <section class="card scroll-table"><table>
            <thead><tr><th>Acudiente</th><th>Cuenta</th><th>Origen</th><th></th></tr></thead>
            <tbody>@forelse($guardians as $guardian)
                <tr><th scope="row">{{ $guardian->first_name }} {{ $guardian->last_name }}</th>
                    <td>{{ $guardian->user ? ($guardian->user->is_active ? 'Activa' : 'Desactivada') : 'Sin cuenta' }}</td>
                    <td>{{ $guardian->legacy_student_id ? 'Histórico · estudiante #'.$guardian->legacy_student_id : 'Registro institucional' }}</td>
                    <td><a class="soft" href="{{ route('family.admin.guardian',$guardian) }}">Abrir perfil</a></td></tr>
            @empty<tr><td colspan="4">No hay perfiles para esta búsqueda.</td></tr>@endforelse</tbody>
        </table>{{ $guardians->links() }}</section>
    @elseif($section === 'students' || $section === 'publication')
        <section class="card scroll-table"><table><thead><tr><th>Identificador</th><th>Estudiante</th><th></th></tr></thead>
            <tbody>@forelse($students as $student)
                <tr><td>#{{ $student->id }}</td><th scope="row">{{ $student->display_name }}</th><td><a class="soft" href="{{ route('family.admin.student',$student) }}">Cuenta y publicaciones</a></td></tr>
            @empty<tr><td colspan="3">No hay estudiantes para esta búsqueda.</td></tr>@endforelse</tbody>
        </table>{{ $students->links() }}</section>
    @else
        <section class="card editor context"><h2>Nuevo comunicado</h2>
            <form class="editor-form" method="post" action="{{ route('family.admin.announce') }}" x-data="{ audience: 'all' }">@csrf
                <label>Título<input name="title" required maxlength="160" value="{{ old('title') }}"></label>
                <label>Mensaje<textarea name="body" rows="4" required maxlength="5000">{{ old('body') }}</textarea></label>
                <div class="annual-inputs">
                    <label>Audiencia<select name="audience" x-model="audience"><option value="all">Toda la comunidad del portal</option><option value="grade">Un grado</option><option value="group">Un grupo</option><option value="student">Estudiante y sus acudientes</option><option value="users">Cuentas específicas</option></select></label>
                    <label x-show="audience === 'grade'" x-cloak>Año del grado<select name="academic_year_id"><option value="">Selecciona…</option>@foreach($years as $year)<option value="{{ $year->id }}">{{ $year->year }}</option>@endforeach</select></label>
                    <label x-show="['grade','group','student'].includes(audience)" x-cloak>Identificador del destinatario<input name="target_id" type="number" min="1"><small>Usa el ID institucional del grado, grupo o estudiante, según la audiencia.</small></label>
                    <label>Fecha de expiración<input name="expires_at" type="date"></label>
                </div>
                <label x-show="audience === 'users'" x-cloak>Correos de cuentas existentes separados por comas<textarea name="recipients" rows="2"></textarea></label>
                <label class="annual-confirm"><input type="checkbox" name="confirm" value="1" required> Confirmo la audiencia y el contenido.</label>
                <div><button class="primary">Publicar comunicado</button></div>
            </form>
        </section>
        <section class="card scroll-table"><table><thead><tr><th>Comunicado</th><th>Publicado</th><th>Autor</th></tr></thead>
            <tbody>@forelse($announcements as $notice)<tr><th scope="row">{{ $notice->title }}</th><td>{{ $notice->published_at }}</td><td>{{ $notice->author_name }}</td></tr>
            @empty<tr><td colspan="3">No hay comunicados publicados.</td></tr>@endforelse</tbody>
        </table>{{ $announcements->links() }}</section>
    @endif
</x-ie-layout>
