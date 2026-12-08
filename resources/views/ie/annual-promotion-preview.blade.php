<x-ie-layout :title="'Vista previa de matrículas · '.$destination->year">
    <x-slot:actions><a class="soft" href="{{ route('annual.show', [$year,'promotion']) }}">Volver a selección</a></x-slot:actions>
    <section class="card scroll-table">
        <table>
            <thead><tr><th>Estudiante</th><th>Grupo de destino</th><th>Operación</th></tr></thead>
            <tbody>@foreach($promotion['selected'] as $item)
                <tr><th scope="row">{{ $item['student_name'] }}</th><td>{{ $item['groups']->get($item['group_id'])->code }}</td>
                    <td>{{ $item['conflict'] ? 'Conflicto con la matrícula existente' : ($item['existing'] ? 'Ya matriculado' : 'Crear matrícula') }}</td></tr>
            @endforeach</tbody>
        </table>
    </section>
    @unless(collect($promotion['selected'])->contains('conflict', true))
        <form method="post" action="{{ route('annual.promotion.transfer', [$year,$destination]) }}" class="editor-form card editor listing">
            @csrf
            <input type="hidden" name="version" value="{{ $promotion['signature'] }}">
            <input type="hidden" name="selection_payload" value="{{ json_encode(array_map(fn ($item) => $item['group_id'], $promotion['selected'])) }}">
            <label class="annual-confirm"><input type="checkbox" name="confirm" value="1" required> Confirmo los grupos de destino de esta vista previa.</label>
            <div><button class="primary">Confirmar matrículas</button></div>
        </form>
    @endunless
</x-ie-layout>
