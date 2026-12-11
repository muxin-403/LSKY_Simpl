@php($openListConfigs = isset($strategy) ? $strategy->configs : collect())
<div class="col-span-6 mb-4{{ isset($strategy) ? '' : ' hidden' }}" data-driver="{{ \App\Enums\StrategyKey::OpenList }}">
    <p class="bg-brand p-2 rounded text-sm text-white mb-4">
        <i class="fas fa-info-circle"></i> 分片仅用于本站向 OpenList 上传，图片仍由本站代理访问。
        使用分片需要 OpenList 4.2.5 或以上版本，并在 OpenList 后台启用分片上传。
    </p>
    <div class="col-span-3 sm:col-span-2 mb-4">
        <label for="openlist-base-uri" class="block text-sm font-medium text-ink"><span class="text-danger">*</span>服务地址</label>
        <x-input type="url" id="openlist-base-uri" name="configs[base_uri]" value="{{ $openListConfigs->get('base_uri') }}" placeholder="https://openlist.example.com/" required />
        <small class="text-ink-2">填写 OpenList 的访问地址（可含部署子路径），不要添加 /dav 或 /api。</small>
    </div>
    <div class="col-span-3 sm:col-span-2 mb-4">
        <label for="openlist-token" class="block text-sm font-medium text-ink">{{ isset($strategy) ? '' : '*' }} OpenList API 令牌</label>
        <x-input type="password" id="openlist-token" name="configs[token]" autocomplete="new-password"
                 placeholder="{{ isset($strategy) ? '留空保留原令牌' : '填原始令牌，不含 Bearer 前缀' }}" :required="! isset($strategy)" />
        <small class="text-ink-2">留空保留当前令牌；更换服务地址时请重新填写。</small>
    </div>
    <div class="col-span-3 sm:col-span-2 mb-4">
        <label for="openlist-prefix" class="block text-sm font-medium text-ink">路径前缀</label>
        <x-input type="text" id="openlist-prefix" name="configs[prefix]" value="{{ $openListConfigs->get('prefix') }}" placeholder="例如 /本地存储/图床" />
        <small class="text-ink-2">这是相对于 OpenList 令牌所属用户根目录的虚拟路径，通常应包含存储挂载名。</small>
    </div>
    <div class="col-span-3 sm:col-span-2 mb-4">
        <label for="openlist-chunk-size" class="block text-sm font-medium text-ink"><span class="text-danger">*</span>分片大小（MiB）</label>
        <x-input type="number" id="openlist-chunk-size" name="configs[chunk_size_mib]" min="0" max="1024" step="1" value="{{ $openListConfigs->get('chunk_size_mib', 8) }}" required />
        <small class="text-ink-2">填 0 禁用。文件大于设定值时才分片，实际大小由 OpenList 返回。</small>
    </div>
</div>
