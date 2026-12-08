@props(['periods', 'selected', 'routeName', 'context'])
@if($periods->isNotEmpty())
    <nav class="segments" aria-label="Período">
        @foreach($periods as $item)
            <a @class(['segment', 'selected' => $selected?->id === $item->id]) href="{{ route($routeName, [$context, $item]) }}" @if($selected?->id === $item->id) aria-current="page" @endif>P{{ $item->number }}</a>
        @endforeach
    </nav>
@endif
