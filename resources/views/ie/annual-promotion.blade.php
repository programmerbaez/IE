@if(!$promotion || !$destination)
    <p class="card empty">{{ !$promotion ? 'Confirma el cierre del año antes de trasladar matrículas.' : 'Crea el siguiente año lectivo y sus grupos de destino.' }}</p>
@elseif(!$destination->allowsEditing())
    <p class="card empty">El año de destino {{ $destination->year }} no está habilitado para edición.</p>
@else
    <form method="post" x-data="promotionSelection" x-on:formdata="packageDestinations($event)" action="{{ route('annual.promotion.preview', [$year,$destination]) }}" class="editor-form">
        @csrf
        <section class="card scroll-table">
            <table>
                <thead><tr><th>Estudiante</th><th>Decisión</th><th>Grado de destino</th><th>Grupo en {{ $destination->year }}</th></tr></thead>
                <tbody>@forelse($promotion['items'] as $id => $item)
                    @php $existing = $promotion['existing']->get($item['student_id']); @endphp
                    <tr>
                        <th scope="row">{{ $item['student_name'] }}</th>
                        <td>{{ \App\Services\AnnualResults::OUTCOMES[$item['outcome']] }}</td><td>{{ $item['level'] }}°</td>
                        <td>
                            @if($existing)<span class="badge muted">Ya tiene matrícula #{{ $existing->id }}</span>
                            @elseif($item['groups']->isEmpty())Sin grupos disponibles
                            @else
                                <select name="groups[{{ $id }}]" aria-label="Grupo para {{ $item['student_name'] }}">
                                    <option value="">No incluir</option>
                                    @foreach($item['groups'] as $group)<option value="{{ $group->id }}">{{ $group->code }}</option>@endforeach
                                </select>
                            @endif
                        </td>
                    </tr>
                @empty<tr><td colspan="4">No hay estudiantes elegibles para trasladar.</td></tr>@endforelse</tbody>
            </table>
        </section>
        @if($promotion['items']->isNotEmpty())<div><button class="primary">Revisar matrículas seleccionadas</button></div>@endif
    </form>
@endif
