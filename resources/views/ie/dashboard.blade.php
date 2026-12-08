<x-ie-layout :title="$heading ?? 'Inicio'">
    @if($year)
        <x-slot:actions><span class="badge blue"><x-lucide-calendar-days class="icon"/> Año lectivo {{ $year->year }}</span></x-slot:actions>
    @endif
    @if($counts)
        <div class="overview">
            @foreach($counts as $label => $count)
                <div class="card metric"><x-dynamic-component :component="'lucide-'.(['users','graduation-cap','contact'][$loop->index])" class="metric-icon"/>
                    <strong>{{ $count }}</strong><span>{{ $label }}</span>
                </div>
            @endforeach
        </div>
        <section class="card quick">
            <h2>Gestión académica</h2>
            <div class="shortcut-grid">
                @foreach(['groups', 'assignments', 'enrollments', 'periods'] as $section)
                    <a href="{{ route('catalog.index', $section) }}" class="shortcut">{{ \App\Services\AcademicCatalog::SECTIONS[$section][0] }} <x-lucide-arrow-up-right class="icon"/></a>
                @endforeach
            </div>
        </section>
    @endif
    @if($groups->isNotEmpty() || ($heading ?? '') === 'Mi grupo' || ($heading ?? '') === 'Consolidados')
        <section class="listing">
            @if(!isset($heading))<h2>Mi grupo</h2>@endif
            <div class="tile-grid">
                @forelse($groups as $group)
                    <a class="card tile" href="{{ route('direction.show', $group) }}">
                        <span class="tile-icon"><x-lucide-users class="icon"/></span>
                        <span><strong>{{ $group->code }}</strong><small>{{ $group->grade->name }} · {{ $group->academicYear->year }}</small></span>
                        <x-lucide-chevron-right class="icon tile-arrow"/>
                    </a>
                @empty
                    <p class="card empty">Todavía no hay grupos disponibles.</p>
                @endforelse
            </div>
        </section>
    @endif
    @if(auth()->user()->role === 'teacher' && in_array($heading ?? null, [null, 'Mis asignaturas'], true))
        <section class="listing">
            @if(!isset($heading))<h2>Mis asignaturas</h2>@endif
            <div class="tile-grid">
                @forelse($assignments as $assignment)
                    <a class="card tile" href="{{ route('sheets.show', $assignment) }}">
                        <span class="tile-icon"><x-lucide-book-open class="icon"/></span>
                        <span><strong>{{ $assignment->subject->name }}</strong><small>Grupo {{ $assignment->group->display_name }}</small></span>
                        <x-lucide-chevron-right class="icon tile-arrow"/>
                    </a>
                @empty
                    <p class="card empty">Todavía no tienes carga académica asignada.</p>
                @endforelse
            </div>
        </section>
    @endif
</x-ie-layout>
