@use('App\Services\AnnualResults')
@use('App\Services\AuditOperation')
<x-ie-layout title="Cierre y promoción">
    @if(!$year)
        <p class="card empty">Crea un año lectivo para comenzar.</p>
    @else
        <div class="toolbar context">
            <nav class="segments" aria-label="Año lectivo">
                @foreach($years as $option)
                    <a @class(['segment', 'selected' => $year->id === $option->id]) href="{{ route('annual.show', [$option, $section]) }}">{{ $option->year }}</a>
                @endforeach
            </nav>
            @if($year->is_current)<span class="badge blue">Vigente</span>@endif
            <span @class(['badge', 'green' => $year->allowsEditing(), 'muted' => !$year->allowsEditing()])>{{ $year->finalized_at ? 'Cerrado' : ($year->allowsEditing() ? 'Edición habilitada' : 'Edición deshabilitada') }}</span>
        </div>
        <nav class="segments context annual-tabs" aria-label="Flujo anual">
            @foreach(['results'=>'Resultados definitivos','recoveries'=>'Recuperaciones','promotion'=>'Promoción estudiantil','close'=>'Cierre académico','policy'=>'Criterios'] as $key => $tab)
                <a @class(['segment','selected' => $section === $key]) href="{{ route('annual.show', [$year, $key]) }}" @if($section === $key) aria-current="page" @endif>{{ $tab }}</a>
            @endforeach
        </nav>
        @if($errors->any())<div class="form-errors" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif

        @if($section === 'policy')
            @include('ie.annual-policy')
        @elseif($section === 'results')
            @include('ie.annual-results')
        @elseif($section === 'recoveries')
            @include('ie.annual-recoveries')
        @elseif($section === 'promotion')
            @include('ie.annual-promotion')
        @else
            <section class="card editor">
                <h2>Comprobaciones antes del cierre</h2>
                @if($year->finalized_at)
                    <p>Edición #{{ $closure?->id }} consolidada el {{ $year->finalized_at }}.</p>
                    @if(auth()->user()->can_reopen_academic_year)
                        <form class="editor-form" method="post" action="{{ route('annual.reopen', $year) }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ AuditOperation::version($year) }}">
                            <label>Motivo de la reapertura <textarea name="reason" required maxlength="1000" rows="2"></textarea></label>
                            <div><button class="danger">Reabrir año</button></div>
                        </form>
                    @endif
                @else
                    @php
                        $active = collect($preview['items'])->where('recommendation', '!=', 'retired');
                        $pending = $active->filter(fn ($item) => !$item['decision'] || $item['issues'] !== []);
                    @endphp
                    <ul class="annual-checks">
                        @forelse($preview['issues'] as $issue)<li>{{ $issue }}</li>@empty<li>Los períodos y la configuración están listos.</li>@endforelse
                        <li>{{ count($preview['items']) }} matrículas · {{ $pending->count() }} activas pendientes.</li>
                    </ul>
                    <div class="toolbar"><a class="soft" href="{{ route('annual.show', [$year,'results']) }}">Revisar resultados</a><a class="soft" href="{{ route('catalog.index', 'periods') }}">Gestionar períodos</a></div>
                    @if($year->allowsEditing() && $preview['items'] && !$preview['issues'] && $pending->isEmpty())
                        <form class="editor-form" method="post" action="{{ route('annual.close', $year) }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ $preview['signature'] }}">
                            <label class="annual-confirm"><input type="checkbox" name="confirm" value="1" required> Confirmo el cierre y la consolidación de los resultados.</label>
                            <div><button class="primary"><x-lucide-lock class="icon"/> Confirmar cierre</button></div>
                        </form>
                    @endif
                @endif
            </section>
        @endif
    @endif
</x-ie-layout>
