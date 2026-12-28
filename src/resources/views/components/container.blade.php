@props(['full' => request()->routeIs('images', 'admin.images')])

<div {{ $attributes->merge(['class' => 'app-content ' . ($full ? 'h-full' : 'h-full px-3 sm:px-5 md:px-8')]) }}>
    {{ $slot }}
</div>
