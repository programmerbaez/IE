@props(['periods', 'selected', 'routeName', 'context', 'annual'])
@if($periods->isNotEmpty())
    <nav class="segments" aria-label="Período">
        @foreach($periods as $item)
            <a @class(['segment', 'selected' => $selected?->id === $item->id]) href="{{ route($routeName, [$context, $item]) }}" @if($selected?->id === $item->id) aria-current="page" @endif>P{{ $item->number }}</a>
        @endforeach
        <a @class(['segment', 'selected' => $annual]) href="{{ route($routeName, [$context, 'annual' => 1]) }}" @if($annual) aria-current="page" @endif>Todo el año</a>
    </nav>
@endif
