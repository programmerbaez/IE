@props(['institution', 'logo' => null])
<a class="home-brand" href="{{ route('home') }}">
    <span class="home-mark" aria-hidden="true">
        @if($logo)<img src="{{ $logo }}" alt="" width="40" height="40">
        @else<x-lucide-graduation-cap />@endif
    </span>
    <span><strong>Sistema Académico IE</strong><small>{{ $institution }}</small></span>
</a>
