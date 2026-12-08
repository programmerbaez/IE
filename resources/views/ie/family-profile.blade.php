<x-family-layout title="Mi perfil">
    <section class="card editor family-narrow">
        <h2>{{ $user->name }}</h2><p>{{ $user->email }}</p>
        @if($user->portal_password_required)<p>Elige una contraseña personal para activar el acceso al portal.</p>@endif
        <form class="editor-form" method="post" action="{{ route('family.password') }}">@csrf @method('PUT')
            <label>Contraseña actual<input type="password" name="current_password" autocomplete="current-password" required></label>
            <label>Contraseña nueva<input type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
            <label>Confirma la contraseña<input type="password" name="password_confirmation" minlength="12" maxlength="72" autocomplete="new-password" required></label>
            <div><button class="primary">Guardar contraseña</button></div>
        </form>
    </section>
</x-family-layout>
