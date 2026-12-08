<x-ie-layout title="Contraseña temporal">
    <section class="card editor family-narrow">
        <h2>{{ $account->email }}</h2>
        <p class="family-message"><code>{{ $password }}</code></p>
        <p>Entrega esta contraseña una sola vez por el canal institucional verificado. Al iniciar sesión se solicitará cambiarla.</p>
        <a class="soft" href="{{ route('family.admin.index') }}">Regresar a la administración</a>
    </section>
</x-ie-layout>
