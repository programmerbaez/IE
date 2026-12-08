<footer class="home-footer">
    <div class="home-wrap home-footer-inner">
        <x-home.brand :institution="$institution" :logo="$logo"/>
        <nav aria-label="Pie de página">
            <a href="#inicio">Inicio</a><a href="#plataforma">Plataforma</a><a href="#comunidad">Comunidad educativa</a>
            @if(\Illuminate\Support\Facades\Route::has('help'))<a href="{{ route('help') }}">Ayuda</a>@endif
            @if(\Illuminate\Support\Facades\Route::has('privacy'))<a href="{{ route('privacy') }}">Privacidad</a>@endif
        </nav>
        <small>© {{ now()->year }} {{ $institution }}. Todos los derechos reservados.</small>
    </div>
</footer>
