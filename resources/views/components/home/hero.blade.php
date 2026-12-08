<section id="inicio" class="home-hero home-wrap" aria-labelledby="home-title">
    <div class="home-intro">
        <p class="home-eyebrow">Gestión académica integral</p>
        <h1 id="home-title">La educación conectada.<br><span>La gestión simplificada.</span></h1>
        <p class="home-lead">Un espacio que conecta instituciones, docentes, estudiantes y familias durante todo el proceso educativo.</p>
        <div class="home-hero-actions">
            <x-home.access :destination="$destination" :label="$user ? $access : 'Acceder a mi cuenta'"/>
            <a class="home-button home-button-secondary" href="#plataforma">Conocer la plataforma</a>
        </div>
    </div>
    @include('components.home.preview')
</section>
