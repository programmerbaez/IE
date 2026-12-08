<header class="home-header">
    <div class="home-wrap home-header-inner">
        <x-home.brand :institution="$institution" :logo="$logo"/>
        <nav class="home-desktop-nav" aria-label="Navegación principal">
            <a href="#inicio" aria-current="page">Inicio</a>
            <a href="#plataforma">Plataforma</a>
            <a href="#comunidad">Comunidad educativa</a>
        </nav>
        <div class="home-header-actions">
            <label class="home-theme" x-data="homeTheme" x-cloak>
                <x-lucide-sun-moon aria-hidden="true"/>
                <span class="home-sr-only">Apariencia</span>
                <select x-model="preference" @change="apply">
                    <option value="auto">Automático</option>
                    <option value="light">Claro</option>
                    <option value="dark">Oscuro</option>
                </select>
            </label>
            <x-home.access :destination="$destination" :label="$access"/>
        </div>
        <details class="home-mobile-nav" x-data @keydown.escape.stop.prevent="if ($el.open) { $el.open = false; $refs.menu.focus() }">
            <summary x-ref="menu"><x-lucide-menu aria-hidden="true"/> Menú</summary>
            <nav aria-label="Navegación móvil">
                <a href="#inicio" @click="$el.closest('details').open = false">Inicio</a>
                <a href="#plataforma" @click="$el.closest('details').open = false">Plataforma</a>
                <a href="#comunidad" @click="$el.closest('details').open = false">Comunidad educativa</a>
            </nav>
        </details>
    </div>
</header>
