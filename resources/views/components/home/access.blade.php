@props(['destination', 'label'])
@if($destination === 'logout')
    <form method="post" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="home-button home-button-primary">{{ $label }}</button>
    </form>
@else
    <a class="home-button home-button-primary" href="{{ route($destination) }}">{{ $label }} <x-lucide-arrow-right aria-hidden="true"/></a>
@endif
