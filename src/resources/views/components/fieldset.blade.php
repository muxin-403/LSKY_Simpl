<fieldset class="ls-preference">
    <legend class="text-base font-medium text-ink">{{ $title }}</legend>
    @isset($faq)
        <p class="text-sm text-ink-2">{!! $faq !!}</p>
    @endisset
    <div class="ls-preference-options flex flex-wrap gap-y-3 mt-3">
        {{ $slot }}
    </div>
</fieldset>
