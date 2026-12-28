@php
    $personalPages = [
        ['dashboard', 'GridView', '仪表盘', '仪表盘'],
        ['images', 'Image', '我的图片', '图库'],
        ['upload', 'UploadCloud', '上传图片', '上传'],
        ['settings', 'Settings', '用户设置', '设置'],
    ];
@endphp

<nav id="app-sidebar" aria-label="侧栏" class="transition-all duration-300 -left-[600px] sm:left-0 w-3/4 fixed z-10" :class="{
    '-left-[600px]': ! $store.sidebar.open,
    'left-0': $store.sidebar.open
}">
    <div class="ls-brand px-5 h-14 flex justify-between items-center">
        <a href="/" class="flex items-center gap-2.5 truncate" aria-label="{{ \App\Utils::config(\App\Enums\ConfigKey::AppName) }}">
            <img src="{{ asset('static/lsky-logo.png') . '?v=' . \App\Utils::assetVersion('static/lsky-logo.png') }}"
                 alt="" width="28" height="28" decoding="async" class="w-7 h-7 shrink-0 select-none">
            <span class="ls-brand-name text-lg font-semibold text-ink truncate">{{ \App\Utils::config(\App\Enums\ConfigKey::AppName) }}</span>
        </a>
        <button type="button" class="ls-action sm:hidden" aria-label="关闭侧栏" @click="$store.sidebar.open = false">
            <x-miuix-icon name="Close1" />
        </button>
    </div>
    <div class="ls-sidebar-body scrollbar-none">
        <div class="ls-nav-group">
            <p class="ls-group-title">我的</p>
            @foreach($personalPages as [$routeName, $symbol, $label])
                <x-nav-link :href="route($routeName)" :active="request()->routeIs($routeName)" :icon="$symbol">{{ $label }}</x-nav-link>
            @endforeach
        </div>
        @if(\App\Utils::config(\App\Enums\ConfigKey::IsEnableApi))
            <div class="ls-nav-group">
                <p class="ls-group-title">公共</p>
                <x-nav-link :href="route('api')" :active="request()->routeIs('api')" icon="Link">接口</x-nav-link>
            </div>
        @endif
        @if(Auth::user()->is_adminer)
            <div class="ls-nav-group">
                <p class="ls-group-title">系统</p>
                <x-nav-link :href="route('admin.console')" :active="request()->is('admin/console*')" icon="AppData">控制台</x-nav-link>
                <x-nav-link :href="route('admin.groups')" :active="request()->is('admin/groups*')" icon="SharedMembers">角色组</x-nav-link>
                <x-nav-link :href="route('admin.users')" :active="request()->is('admin/users*')" icon="Profile">用户管理</x-nav-link>
                <x-nav-link :href="route('admin.images')" :active="request()->is('admin/images*')" icon="AllPhotos">图片管理</x-nav-link>
                <x-nav-link :href="route('admin.strategies')" :active="request()->is('admin/strategies*')" icon="Data">存储策略</x-nav-link>
                <x-nav-link :href="route('admin.settings')" :active="request()->is('admin/settings*')" icon="AppSettings">系统设置</x-nav-link>
            </div>
        @endif

        @php
            // 与仪表盘同一套统计（同一次请求里只真正查一次库）；这里同样替掉 use_capacity 的重复聚合
            $storage = \App\Support\StorageUsage::forUser(Auth::user());
            $capacityKb = (int) Auth::user()->capacity;
            $usedPercent = $capacityKb > 0
                ? min(100, round($storage['total'] / $capacityKb * 100, 1))
                : 0;
        @endphp
        {{-- data-* 是给 utils.setCapacityProgress 的真值基准（上传/删图后它据此重算数字与分段宽度）。
                少了它们，那个函数读不到基准（老形状的 <progress> 已经不在模板里了）⇒ 上传后「已用」
                只会按本次增量显示（旧版本上真显示过 NaN undefined）--}}
        <div id="capacity-progress" data-used-kb="{{ $storage['total'] }}" data-capacity-kb="{{ $capacityKb }}" class="ls-capacity flex flex-col space-y-2">
            <p class="text-ink-2 text-[13.5px]">存储用量</p>
            {{-- 只有进度条变了：按存储策略分段 + 悬浮看各策略占用；文字一行不动 --}}
            {{-- 粗细与仪表盘统一（ls-segbar--thick = 8px）：走组件默认档 h-1.5（6px）时实测偏细 --}}
            <x-storage-segments :segments="$storage['segments']" :used-percent="$usedPercent" bar-class="ls-segbar--thick" />
            <p class="text-ink-3 text-[13.5px] truncate">
                <span class="used">{!! \App\Utils::sizeDisplay($storage['total'] * 1024) !!}</span>
                /
                <span class="total">{!! \App\Utils::sizeDisplay($capacityKb * 1024, true) !!}</span>
            </p>
        </div>
    </div>
</nav>

<nav class="ls-bottom-nav sm:hidden" aria-label="快捷导航">
    @foreach($personalPages as [$routeName, $symbol, $label, $shortLabel])
        <a href="{{ route($routeName) }}" @if(request()->routeIs($routeName)) aria-current="page" @endif>
            <x-miuix-icon :name="$symbol" />
            {{ $shortLabel }}
        </a>
    @endforeach
</nav>
