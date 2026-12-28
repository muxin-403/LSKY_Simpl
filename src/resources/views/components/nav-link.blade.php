@props(['icon', 'active' => false])

<a {{ $attributes->class(['ls-nav-item', 'is-active' => $active]) }}
   title="{{ $slot }}" @if($active) aria-current="page" @endif>
    <x-miuix-icon :name="$icon" />
    <span class="truncate">{{ $slot }}</span>
</a>
