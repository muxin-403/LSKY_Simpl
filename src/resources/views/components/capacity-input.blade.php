@props(['name', 'id', 'value' => 0])
<div data-capacity-input style="display:flex;align-items:center;gap:8px;min-width:0">
    <input type="hidden" name="{{ $name }}" value="{{ $value }}" data-capacity-kb>
    <x-input type="number" :id="$id" :value="$value" min="0" step="any" required data-capacity-value style="flex:1;min-width:0" aria-label="容量数值" />
    <x-select data-capacity-unit aria-label="容量单位" style="width:110px;flex-shrink:0">
        <option value="KB">KB</option>
        <option value="MB">MB</option>
        <option value="GB">GB</option>
        <option value="TB">TB</option>
        <option value="unlimited">无限制</option>
    </x-select>
</div>
<p class="mt-1.5 text-[13px] text-ink-3">按 1024 进位换算；0 表示不可上传，选择“无限制”可取消此项配额限制。</p>
