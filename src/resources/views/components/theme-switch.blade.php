<x-dropdown panel-class="w-36" labelledby="theme-menu-button">
    <x-slot name="trigger">
        <button type="button" id="theme-menu-button" class="ls-action" aria-haspopup="menu" :aria-expanded="open"
                :title="'外观：' + ($store.theme.mode === 'system' ? '跟随系统' : ($store.theme.mode === 'dark' ? '暗色' : '亮色'))">
            <span class="sr-only">切换外观</span>
            <x-miuix-icon x-show="$store.theme.mode === 'system'" name="LightDarkMode" />
            <x-miuix-icon x-show="$store.theme.mode === 'light'" name="DisplayBrightness" />
            <x-miuix-icon x-show="$store.theme.mode === 'dark'" name="DoNotDisturbModeMoon" />
        </button>
    </x-slot>
    <x-slot name="content">
        <button type="button" class="ls-menu-item w-full flex items-center gap-2" role="menuitemradio"
                :aria-checked="$store.theme.mode === 'system'" @click="$store.theme.set('system'); open = false">
            <x-miuix-icon name="LightDarkMode" />跟随系统
        </button>
        <button type="button" class="ls-menu-item w-full flex items-center gap-2" role="menuitemradio"
                :aria-checked="$store.theme.mode === 'light'" @click="$store.theme.set('light'); open = false">
            <x-miuix-icon name="DisplayBrightness" />亮色
        </button>
        <button type="button" class="ls-menu-item w-full flex items-center gap-2" role="menuitemradio"
                :aria-checked="$store.theme.mode === 'dark'" @click="$store.theme.set('dark'); open = false">
            <x-miuix-icon name="DoNotDisturbModeMoon" />暗色
        </button>
    </x-slot>
</x-dropdown>
