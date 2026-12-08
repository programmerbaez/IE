<x-ie-layout title="Asistencia">
    @if(auth()->user()->role === 'admin')
        <x-slot:actions><a class="soft" href="{{ route('attendance.settings') }}"><x-lucide-settings class="icon"/> Configuración y calendario</a></x-slot:actions>
    @endif
    <div class="tile-grid">
        @forelse($groups as $group)
            <a class="card tile" href="{{ route('attendance.group', $group) }}">
                <span class="badge blue">{{ $group->academicYear->year }}</span>
                <strong>Grupo {{ $group->code }}</strong>
            </a>
        @empty <p class="card empty">No hay grupos de asistencia asignados.</p> @endforelse
    </div>
    @if($groups->hasPages())<div class="pagination">{{ $groups->links() }}</div>@endif
</x-ie-layout>
