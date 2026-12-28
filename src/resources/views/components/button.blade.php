@props(['secondary' => false])
<button {{ $attributes->class(['ls-btn', 'ls-btn-primary' => !$secondary])->merge(['type' => 'submit']) }}>
    {{ $slot }}
</button>
