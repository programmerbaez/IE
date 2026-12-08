<ul class="statistics-bars">
    @forelse($groups as $row)
        @php $value = $comparison === 'average' ? round($row->average,2) : \App\Services\AcademicStatistics::ratio($row->recorded-$row->approved,$row->recorded); @endphp
        <li><span>{{ $row->label }}</span><strong>{{ $value }}{{ $comparison === 'failed' ? ' %' : '' }}</strong>
            <span class="statistics-bar" aria-hidden="true"><span style="width:{{ $comparison === 'average' ? $value*20 : $value }}%"></span></span></li>
    @empty<li>Sin datos para comparar.</li>@endforelse
</ul>
