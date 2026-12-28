@if($_is_notice)
    <button type="button" class="ls-action justify-center gap-2 sm:w-auto sm:px-3" id="open-notice" aria-haspopup="dialog" aria-controls="notice-modal">
        <span class="sr-only">公告</span>
        <x-miuix-icon name="Notifications" />
        <span class="ls-notice-label sm:block hidden" aria-hidden="true">公告</span>
    </button>
    @push('scripts')
        <script>
            $('#open-notice').click(function () {
                openNotice();
            });
        </script>
    @endpush
@endif
