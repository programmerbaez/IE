@props(['title','students'=>null,'student'=>null,'tabs'=>[]])
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }} · Sistema Académico IE</title>@vite(['resources/css/app.css','resources/js/app.js'])</head>
<body class="portal-home">
<header class="portal-header"><div class="portal-container portal-nav">
    <a class="portal-brand" href="{{ route('family.index') }}"><span class="brand-icon"><x-lucide-graduation-cap class="h-6 w-6"/></span> Portal {{ auth()->user()->role === 'student' ? 'estudiantil' : 'de acudientes' }}</a>
    <nav aria-label="Cuenta"><a href="{{ route('family.profile') }}">Mi perfil</a><form method="post" action="{{ route('logout') }}">@csrf<button class="soft">Cerrar sesión</button></form></nav>
</div></header>
<main class="portal-container family-content">
    <div class="page-heading"><h1>{{ $title }}</h1>
        @if($students?->count() > 1)
            <label x-data>Mis estudiantes <select @change="location.href = $event.target.value">
                @foreach($students as $person)<option value="{{ route('family.show',$person->id) }}" @selected($student?->id === $person->id)>{{ $person->first_name }} {{ $person->last_name }}</option>@endforeach
            </select></label>
        @endif
    </div>
    @if($student && $tabs)
        <nav class="segments context annual-tabs" aria-label="Portal académico">
            @foreach($tabs as $key=>$label)
                <a class="segment {{ (request()->route('tab') ?? 'overview') === $key ? 'selected' : '' }}" href="{{ route('family.show',[$student->id,$key]) }}">{{ $label }}</a>
            @endforeach
        </nav>
    @endif
    @if(session('status'))<p class="badge green context" role="status">{{ session('status') }}</p>@endif
    @if($errors->any())<div class="form-errors" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    {{ $slot }}
</main></body></html>
