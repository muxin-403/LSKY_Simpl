<header class="ls-app-header ls-top-bar fixed top-0 z-[9] w-full h-14">
    <div class="app-content flex items-center h-full px-2 gap-2 transition-all duration-300">
        <a href="javascript:void(0)" @click="$store.sidebar.toggleSmart()" title="开关侧栏" aria-label="开关侧栏"
           aria-controls="app-sidebar" class="ls-action">
            <svg class="w-5 h-5" viewBox="0 0 20 20" fill="none" stroke="currentColor"
                 stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="2.5" y="3.5" width="15" height="13" rx="2.6"/>
                <path d="M9.2 3.5v13"/>
                <path class="ls-sidebar-arrow-left" d="M14.1 8.3 12.6 10l1.5 1.7"/>
                <path class="ls-sidebar-arrow-right" d="M12.6 8.3 14.1 10l-1.5 1.7"/>
            </svg>
        </a>
        <div class="ls-header-title flex flex-1 min-w-0">
            <a href="" class="truncate text-ink" id="header-title">@yield('title', \App\Utils::config(\App\Enums\ConfigKey::AppName))</a>
        </div>
        <div class="flex items-center gap-2">
            <x-theme-switch />
            @includeWhen($_is_notice, 'layouts.notice')
            @includeWhen($_group->strategies->isNotEmpty(), 'layouts.strategies')
            @include('layouts.user-nav')
        </div>
    </div>
</header>
