<x-ie-layout :title="trim($guardian->first_name.' '.$guardian->last_name)">
    <x-slot:actions><a class="soft" href="{{ route('family.admin.index') }}">Acudientes</a></x-slot:actions>
    @if($errors->any())<div class="form-errors" role="alert">{{ $errors->first() }}</div>@endif
    @if($guardian->legacy_student_id)<p class="context">Contacto histórico del estudiante #{{ $guardian->legacy_student_id }}. Verifica la identidad antes de habilitar acceso.</p>@endif
    @include('ie.family-account-fields',['account'=>$guardian->user,'provisionRoute'=>route('family.admin.guardian.account',$guardian)])
    <section class="card editor context"><h2>Nueva autorización</h2>
        <form class="editor-form" method="post" action="{{ route('family.admin.link',$guardian) }}">@csrf
            <div class="annual-inputs">
                <label>ID del estudiante<input name="student_id" type="number" value="{{ old('student_id',$guardian->legacy_student_id) }}" required min="1"></label>
                <label>Parentesco o representación<input name="relationship" required maxlength="80"></label>
                <label>Tipo<select name="is_primary"><option value="0">Secundario</option><option value="1">Principal</option></select></label>
                <label>Desde<input name="starts_on" type="date" required value="{{ today()->toDateString() }}"></label>
                <label>Hasta (opcional)<input name="ends_on" type="date"></label>
            </div>
            <div class="annual-inputs">@foreach(\App\Services\FamilyPortal::PERMISSIONS as $permission=>$label)
                <label class="annual-confirm"><input type="checkbox" name="permissions[]" value="{{ $permission }}">{{ $label }}</label>
            @endforeach</div>
            <label>Motivo institucional<input name="reason" required maxlength="1000"></label>
            <div><button class="primary">Autorizar acceso</button></div>
        </form>
    </section>
    <section class="card scroll-table"><table><thead><tr><th>Estudiante</th><th>Vigencia y permisos</th><th>Revocación</th></tr></thead>
        <tbody>@forelse($links as $link)
            <tr><th scope="row">{{ $link->first_name }} {{ $link->last_name }}</th>
                <td>{{ $link->relationship }} · {{ $link->is_primary ? 'Principal' : 'Secundario' }} · {{ $link->starts_on }} a {{ $link->ends_on ?? 'sin vencimiento' }}
                    <p><small>{{ collect(json_decode($link->permissions,true))->map(fn($key)=>\App\Services\FamilyPortal::PERMISSIONS[$key])->implode(', ') }}</small></p></td>
                <td>@if($link->revoked_at)Revocada · {{ $link->revoked_at }}
                    @else<details><summary>Revocar</summary><form class="editor-form" method="post" action="{{ route('family.admin.revoke',[$guardian,$link->id]) }}">@csrf
                        <label>Motivo<input name="reason" required maxlength="1000"></label><label class="annual-confirm"><input type="checkbox" name="confirm" value="1" required> Confirmo la revocación.</label>
                        <div><button class="danger">Revocar acceso</button></div>
                    </form></details>@endif</td></tr>
        @empty<tr><td colspan="3">Este perfil aún no tiene autorizaciones.</td></tr>@endforelse</tbody>
    </table></section>
</x-ie-layout>
