<x-ie-layout :title="$student->display_name">
    <x-slot:actions><a class="soft" href="{{ route('family.admin.index',['section'=>'students']) }}">Estudiantes</a></x-slot:actions>
    @if($errors->any())<div class="form-errors" role="alert">{{ $errors->first() }}</div>@endif
    @include('ie.family-account-fields',['provisionRoute'=>route('family.admin.student.account',$student)])
    <section class="card editor context"><h2>Publicación académica</h2>
        @forelse($enrollments as $enrollment)
            <h3>{{ $enrollment->academicYear->year }} · Grupo {{ $enrollment->group->code }}</h3>
            @foreach($enrollment->academicYear->periods->whereNotNull('consolidated_at')->where('is_active',false) as $period)
                <details class="audit-details"><summary>{{ $period->name }}</summary>
                    <form class="editor-form" method="post" action="{{ route('family.admin.publish',[$enrollment,$period]) }}">@csrf
                        <label class="annual-confirm"><input type="checkbox" name="observations" value="1"> Incluir observaciones en la vista académica autorizada</label>
                        <label class="annual-confirm"><input type="checkbox" name="pdf" value="1"> Publicar también el boletín individual</label>
                        <label class="annual-confirm"><input type="checkbox" name="confirm" value="1" required> Confirmo esta edición.</label>
                        <div><button class="primary">Publicar</button></div>
                    </form></details>
            @endforeach
        @empty<p>El estudiante no tiene matrículas.</p>@endforelse
    </section>
    <section class="card editor"><h2>Historial de publicaciones</h2>
        @forelse($publications as $publication)
            <details class="audit-details"><summary>Publicación #{{ $publication->id }} · {{ $publication->published_at }}{{ $publication->withdrawn_at ? ' · Retirada' : '' }}</summary>
                @unless($publication->withdrawn_at)
                    <form class="editor-form" method="post" action="{{ route('family.admin.withdraw',$publication->id) }}">@csrf
                        <label>Motivo<input name="reason" required maxlength="1000"></label>
                        <label class="annual-confirm"><input type="checkbox" name="confirm" value="1" required> Confirmo el retiro.</label><div><button class="danger">Retirar publicación</button></div>
                    </form>
                @endunless
            </details>
        @empty<p>No hay publicaciones.</p>@endforelse
    </section>
</x-ie-layout>
