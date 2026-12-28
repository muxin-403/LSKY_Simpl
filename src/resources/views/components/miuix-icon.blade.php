@props(['name'])

<svg {{ $attributes->class('miuix-icon') }} aria-hidden="true" focusable="false">
    <use href="{{ asset('static/miuix.svg') }}?v={{ \App\Utils::assetVersion('static/miuix.svg') }}#{{ $name }}"></use>
</svg>
