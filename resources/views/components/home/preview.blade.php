@php
    $views = ['resumen'=>'Resumen', 'horario'=>'Horarios', 'asistencia'=>'Asistencia', 'notas'=>'Calificaciones', 'cierre'=>'Definitivas'];
    $requested = request()->query('vista');
    $selected = is_string($requested) && isset($views[$requested]) ? $requested : 'resumen';
@endphp
<section id="demostracion" class="home-preview" aria-label="Vista previa de la plataforma" x-data="homePreview(@js($selected))">
    <header class="home-preview-top">
        <span><x-lucide-layout-dashboard aria-hidden="true"/> Vista de la plataforma</span>
        <span class="home-demo-tag">Datos ficticios</span>
    </header>
    <div class="home-preview-frame">
        <nav class="home-preview-nav" aria-label="Vistas de demostración" :role="enhanced ? 'tablist' : null" :aria-orientation="enhanced ? (narrow ? 'horizontal' : 'vertical') : null">
            @foreach($views as $key => $label)
                <a id="demo-tab-{{ $key }}" data-demo-tab="{{ $key }}" href="{{ route('home',['vista'=>$key]).'#demostracion' }}"
                   @if($selected === $key) aria-current="page" @endif
                   :role="enhanced ? 'tab' : null" :aria-current="null" :aria-selected="enhanced ? String(view === @js($key)) : null"
                   :aria-controls="enhanced ? 'demo-panel-{{ $key }}' : null" :tabindex="enhanced && view !== @js($key) ? -1 : 0"
                   @click.prevent="choose(@js($key))" @keydown="navigate($event)">{{ $label }}</a>
            @endforeach
        </nav>
        <div class="home-preview-body">
            @foreach($views as $key => $label)
                <div id="demo-panel-{{ $key }}" @if($selected !== $key) hidden @endif :hidden="view !== @js($key)"
                     :role="enhanced ? 'tabpanel' : null" :aria-labelledby="enhanced ? 'demo-tab-{{ $key }}' : null" :tabindex="enhanced ? 0 : null">
                    @include('components.home.preview-content',['example'=>$key])
                </div>
            @endforeach
        </div>
    </div>
</section>
