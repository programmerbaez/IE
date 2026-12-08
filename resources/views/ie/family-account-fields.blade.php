<section class="card editor context">
    <h2>Cuenta de acceso</h2>
    @if($account)<p>{{ $account->email }} · {{ $account->is_active ? 'Activa' : 'Desactivada' }}</p>@endif
    <form class="editor-form" method="post" action="{{ $account ? route('family.admin.account',$account) : $provisionRoute }}">@csrf
        @if(!$account)<label>Correo verificado por coordinación<input type="email" name="email" required maxlength="190"></label>
        @else
            <label>Operación<select name="operation"><option value="revoke_sessions">Revocar sesiones</option><option value="reset">Emitir nueva contraseña temporal</option>
                <option value="{{ $account->is_active ? 'deactivate' : 'activate' }}">{{ $account->is_active ? 'Desactivar' : 'Activar' }} cuenta</option></select></label>
        @endif
        <label>Motivo<input name="reason" required maxlength="1000"></label>
        <label class="annual-confirm"><input type="checkbox" name="confirm" value="1" required> Confirmo la operación.</label>
        <div><button class="primary">{{ $account ? 'Aplicar' : 'Activar cuenta y emitir contraseña' }}</button></div>
    </form>
</section>
