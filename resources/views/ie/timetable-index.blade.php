<x-ie-layout title="Horarios escolares">
    @if($year)
        <x-slot:actions>@if($admin)<a class="soft" href="{{ route('timetable.configuration',$year) }}">Configuración del año</a>@endif</x-slot:actions>
        <nav class="segments context" aria-label="Año lectivo">
            @foreach($years as $option)<a class="segment {{ $option->id === $year->id ? 'selected' : '' }}" href="{{ route('timetable.index',['year'=>$option->id]) }}">{{ $option->year }}</a>@endforeach
        </nav>
        @if($errors->any())<div class="form-errors" role="alert">{{ $errors->first() }}</div>@endif
        @if($admin && $year->allowsEditing())
            <section class="card editor context">
                <h2>Nuevo borrador</h2>
                <form class="editor-form" method="post" action="{{ route('timetable.create',$year) }}">@csrf
                    <div class="annual-inputs">
                        <label>Nombre<input name="name" required maxlength="120"></label>
                        <label>Vigencia desde<input name="starts_on" type="date" required></label>
                        <label>Hasta<input name="ends_on" type="date" required></label>
                        <label>Minutos por hora del plan<input name="hour_minutes" type="number" min="15" max="90" value="60" required></label>
                        <label>Copiar versión<select name="copy"><option value="">Empezar vacío</option>@foreach($versions as $item)<option value="{{ $item->id }}">{{ $item->name }}</option>@endforeach</select></label>
                    </div>
                    <div><button class="primary">Crear borrador</button></div>
                </form>
            </section>
        @endif
        <div class="tile-grid">
            @forelse($versions as $version)
                <a class="tile card" href="{{ route('timetable.show',[$year,$version->id]) }}"><div>
                    <strong>{{ $version->name }}</strong><p>{{ $version->starts_on }} a {{ $version->ends_override ?? $version->ends_on }}</p>
                    <span class="badge muted">{{ ['draft'=>'Borrador','published'=>'Publicado','archived'=>'Archivado'][$version->state] }}</span>
                </div></a>
            @empty<p class="card empty">Aún no hay horarios disponibles para este año.</p>@endforelse
        </div>
    @else<p class="card empty">Crea un año lectivo para empezar.</p>@endif
</x-ie-layout>
