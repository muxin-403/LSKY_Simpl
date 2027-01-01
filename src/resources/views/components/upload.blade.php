<div class="ls-uploader">
    <input type="file" id="picker" name="file" class="hidden" accept="{{ implode(',', array_map(fn ($ext) => '.'.$ext, $_group->configs->get(\App\Enums\GroupConfigKey::AcceptedFileSuffixes))) }}" multiple>

    @if(request()->routeIs('/'))
        <h1 class="ls-title">上传图片</h1>
    @endif
    <div class="ls-card" id="picker-dnd" onclick="$('#picker').click()">
        <div id="upload-container">
            <x-upload-art />
            <p class="ls-drop-title"><span class="hidden sm:inline">将图片拖到这里</span><span class="sm:hidden">选择要上传的图片</span></p>
            <p class="text-sm text-ink-2">支持一次选择多张图片，也可以直接粘贴</p>
            <div class="flex flex-wrap items-center justify-center gap-3 mt-5">
                <button type="button" id="choose-files" class="ls-btn ls-btn-primary">
                    <x-miuix-icon name="Add" />选择文件
                </button>
                <button type="button" id="upload-all" title="上传等待项或重试失败项" class="ls-btn ls-btn-primary hidden">
                    <x-miuix-icon name="UploadCloud" />重试全部
                </button>
            </div>
        </div>
    </div>

    @php
        $concurrent = (int) $_group->configs->get(\App\Enums\GroupConfigKey::ConcurrentUploadNum, 3);
        $hostedImageCount = \App\Models\Image::query()->count();
    @endphp
    <div class="ls-upload-facts">
        <span>单张上限 {!! \App\Utils::sizeDisplay($_group->configs->get(\App\Enums\GroupConfigKey::MaximumFileSize) * 1024, true) !!}</span>
        @if($concurrent)
            <span>同时上传 {{ $concurrent }} 张</span>
        @else
            <span>并发上传不限</span>
        @endif
        <label class="inline-flex cursor-pointer items-center gap-2">
            <input type="checkbox" id="keep-original-resolution" class="rounded border-line text-brand focus:ring-brand">
            <span>保留原分辨率</span>
        </label>
        <span id="upload-resize-hint">默认长边超过 2560px 时自动缩小并转为 WebP</span>
        <span>本站已托管 <span id="hosted-image-count">{{ number_format($hostedImageCount) }}</span> 张图片</span>
    </div>

    <section id="upload-queue" class="hidden">
        <div class="flex items-center justify-between mb-2 px-3">
            <h2 class="text-sm font-medium text-ink-2">上传队列</h2>
            <button type="button" class="text-sm text-danger py-2" id="clear">清空队列</button>
        </div>
        <div id="upload-preview" class="ls-card p-3 space-y-2"></div>
    </section>

    <div id="links-container" class="ls-card hidden mt-4">
        {{-- 结果区顶栏：手机上下两行，桌面（sm 起）一行。
             之前三项挤在同一行 + flex-wrap：窄屏时按钮（shrink-0）先占掉约 130px，
             标签栏只剩 192px → 6 个标签折成 4 行、参差不齐，「复制全部/清除」
             还把最后一行 Thumbnail url 挤在右边。现在：
               · 手机：#link-tabs 独占整行（= 卡片内宽），flex-nowrap + overflow-x-auto
                 横向滑动，每个标签 whitespace-nowrap + shrink-0 保证不被压掉；
                 按钮另起一行、靠右（column 下子项默认拉满，justify-end 即可右对齐）。
               · 桌面：sm:flex-wrap 恢复常规铺开；标签栏 flex-1 撑开剩余宽度，
                 按钮自然落在右侧同一行（不需要 ml-auto）。
             scrollbar-none 来自 common.less（已有的滚动条隐藏类）。 --}}
        <div class="flex flex-col sm:flex-row sm:items-center gap-2 px-4 pt-4">
            <div id="link-tabs" class="flex flex-nowrap sm:flex-wrap overflow-x-auto scrollbar-none text-sm flex-1 min-w-0">
                <a href="javascript:void(0)" data-tab-name="url" class="hover:bg-surface-2 flex justify-center items-center px-4 py-2 border-b-2 border-brand active whitespace-nowrap shrink-0">URL</a>
                <a href="javascript:void(0)" data-tab-name="html" class="hover:bg-surface-2 flex justify-center items-center px-4 py-2 border-b-2 border-transparent whitespace-nowrap shrink-0">HTML</a>
                <a href="javascript:void(0)" data-tab-name="bbcode" class="hover:bg-surface-2 flex justify-center items-center px-4 py-2 border-b-2 border-transparent whitespace-nowrap shrink-0">BBCode</a>
                <a href="javascript:void(0)" data-tab-name="markdown" class="hover:bg-surface-2 flex justify-center items-center px-4 py-2 border-b-2 border-transparent whitespace-nowrap shrink-0">Markdown</a>
                <a href="javascript:void(0)" data-tab-name="markdown_with_link" class="hover:bg-surface-2 flex justify-center items-center px-4 py-2 border-b-2 border-transparent whitespace-nowrap shrink-0">Markdown with link</a>
                <a href="javascript:void(0)" data-tab-name="thumbnail_url" class="hover:bg-surface-2 flex justify-center items-center px-4 py-2 border-b-2 border-transparent whitespace-nowrap shrink-0">Thumbnail url</a>
            </div>
            {{-- 手机：column 下这一行拉满宽度，justify-end 右对齐；桌面：标签栏 flex-1 撑开，这里自然靠右。 --}}
            <div class="flex items-center justify-end gap-2 shrink-0">
                <button type="button" id="copy-all" class="ls-btn ls-btn-sm ls-btn-soft">复制全部</button>
                <button type="button" id="clear-all" class="ls-btn ls-btn-sm">清除</button>
            </div>
        </div>
        <div id="links" class="p-4">
            <div data-tab="url" class="space-y-2"></div>
            <div data-tab="html" class="hidden space-y-2"></div>
            <div data-tab="bbcode" class="hidden space-y-2"></div>
            <div data-tab="markdown" class="hidden space-y-2"></div>
            <div data-tab="markdown_with_link" class="hidden space-y-2"></div>
            <div data-tab="thumbnail_url" class="hidden space-y-2"></div>
        </div>
    </div>
</div>

<x-modal id="preview-modal">
    <div class="rounded-lg overflow-hidden">
        <img class="w-full h-full object-cover" src="">
    </div>
</x-modal>

<script type="text/html" id="image-preview-tpl">
    <div data-id="__id__" class="w-full flex items-center gap-3 p-2.5 rounded-xl relative bg-surface-2 overflow-hidden">
        <div class="absolute left-0 bottom-0 right-0 h-[1.5px] bg-line">
            <div class="w-[0%] h-full bg-brand upload-progress"></div>
        </div>
        <div class="w-[36px] h-[36px] rounded-lg bg-surface-3 cursor-pointer overflow-hidden shrink-0">
            <img class="hidden w-full h-full object-cover" data-operate="preview" alt="预览">
        </div>
        <div class="flex flex-col justify-center min-w-0 flex-1 gap-0.5">
            <p class="upload-name text-[13.5px] text-ink font-medium truncate"></p>
            <p class="text-[13px] text-ink-2 truncate">
                <span class="upload-size"></span>, <span class="upload-info">等待上传</span>
            </p>
        </div>
        <div class="flex items-center gap-2 shrink-0">
            <button type="button" data-operate="remove" aria-label="移除" class="ls-action hover:text-danger"><x-miuix-icon name="Close1" /></button>
            <button type="button" data-operate="upload" aria-label="上传" class="ls-action hover:text-brand"><x-miuix-icon name="UploadCloud" /></button>
        </div>
    </div>
</script>
@push('scripts')
    <script src="{{ asset('js/blueimp-file-upload/jquery.ui.widget.js') }}"></script>
    <script src="{{ asset('js/blueimp-file-upload/jquery.iframe-transport.js') }}"></script>
    <script src="{{ asset('js/blueimp-file-upload/jquery.fileupload.js') }}"></script>
    <script src="{{ asset('js/blueimp-load-image/load-image.all.min.js') }}"></script>
    <script src="{{ asset('js/upload-optimizer.js') }}?v={{ \App\Utils::assetVersion('js/upload-optimizer.js') }}" data-worker-url="{{ asset('js/webp/webp-worker.js') }}?v={{ \App\Utils::assetVersion('js/webp/webp-worker.js') }}" data-suffixes="{{ implode(',', $_group->configs->get(\App\Enums\GroupConfigKey::AcceptedFileSuffixes)) }}" data-concurrency="{{ $concurrent }}" data-max-edge="2560"></script>
    <script src="{{ asset('js/clipboard/clipboard.min.js') }}"></script>
@endpush
@push('scripts')
    <script>
        let allowSuffixes = @json($_group->configs->get(\App\Enums\GroupConfigKey::AcceptedFileSuffixes));
        let maxSize = {{ $_group->configs->get(\App\Enums\GroupConfigKey::MaximumFileSize) * 1024 }};
        let pastedAction = '{{ Auth::check() ? Auth::user()->configs->get(\App\Enums\UserConfigKey::PastedAction) : \App\Enums\PastedAction::Waiting }}';
        window.addEventListener('lsky:upload-optimizer-fallback', function (event) {
            const file = event.detail && event.detail.file;
            if (file) toastr.warning(`图片 ${file.name} 压缩失败，已使用原图`);
        });
    </script>
    <script>
        (new ClipboardJS('#copy-all', {
            text: function(trigger) {
                let text = '';
                $('[data-tab="' + $('#link-tabs a.active').data('tab-name') + '"] p').each(function (i) {
                    if (i !== 0) {
                        text += '\r\n';
                    }
                    text += $(this).text();
                });
                return text;
            }
        })).on('success', function(e) {
            if (! $(e.trigger).attr('disabled')) {
                let text = $(e.trigger).text();
                $(e.trigger).attr('disabled', true).text('复制成功');
                setTimeout(function () {
                    $(e.trigger).attr('disabled', false).text(text);
                }, 1000);
            }
        }).on('error', function(e) {
            toastr.warning('复制失败')
        });
    </script>
    <script>
        const UPLOAD_WAITING = 0; // 等待上传
        const UPLOAD_SUCCESS = 1; // 上传成功
        const UPLOAD_ERROR = 2; // 上传失败
        let $previews = $('#upload-preview');
        let $links = $('#links-container');
        let $picker = $('#picker');
        let hostedImageCount = {{ $hostedImageCount }};
        const queue = {};
        const keepOriginalKey = 'lsky_keep_original_resolution';
        const keepOriginalInput = document.getElementById('keep-original-resolution');
        const uploadResizeHint = document.getElementById('upload-resize-hint');
        const uploadOptimizerScript = document.querySelector('script[src*="upload-optimizer.js"]');
        const uploadMaxEdge = Number(uploadOptimizerScript?.dataset.maxEdge) || 2560;
        const syncKeepOriginalState = () => {
            uploadResizeHint.textContent = keepOriginalInput.checked
                ? '保留当前分辨率，但仍会在更小时转为 WebP'
                : `默认长边超过 ${uploadMaxEdge}px 时自动缩小并转为 WebP`;
            try {
                localStorage.setItem(keepOriginalKey, keepOriginalInput.checked ? '1' : '0');
            } catch (error) {}
        };
        try {
            keepOriginalInput.checked = localStorage.getItem(keepOriginalKey) === '1';
        } catch (error) {}
        syncKeepOriginalState();
        keepOriginalInput.addEventListener('change', syncKeepOriginalState);

        const queueUpload = (data) => {
            if (!data || queue[data.guid] !== data || data.status === UPLOAD_SUCCESS) return;
            if (data.phase !== 'ready' && data.phase !== 'error') return;
            data.phase = 'queued';
            data.$preview.find('.upload-progress').css('width', '0%');
            data.$preview.find('[data-operate="upload"]').hide();
            setStatus(data, UPLOAD_WAITING);
            try {
                data.submit();
            } catch (error) {
                data.phase = 'error';
                setStatus(data, UPLOAD_ERROR, '上传启动失败，请重试');
                data.$preview.find('[data-operate="upload"]').show();
            }
        };

        const requestUpload = (data) => {
            if (!data || queue[data.guid] !== data || data.status === UPLOAD_SUCCESS) return;
            if (data.phase === 'error') {
                queueUpload(data);
                return;
            }
            if (data.phase !== 'waiting') return;

            data.phase = 'optimizing';
            data.optimizeController = typeof AbortController === 'function' ? new AbortController() : null;
            data.$preview.find('[data-operate="upload"]').hide();
            setStatus(data, UPLOAD_WAITING, '压缩中...');

            const original = data.files[0];
            const optimize = window.optimizeUpload
                ? window.optimizeUpload(original, {
                    signal: data.optimizeController ? data.optimizeController.signal : null,
                    maxEdge: keepOriginalInput.checked ? null : uploadMaxEdge,
                })
                : Promise.resolve(original);
            optimize.catch(() => original).then(function (optimizedFile) {
                if (queue[data.guid] !== data || data.phase !== 'optimizing') return;
                data.files = [optimizedFile];
                if (maxSize !== -1024 && optimizedFile.size > maxSize) {
                    removeUpload(data);
                    toastr.warning(`图片 ${optimizedFile.name} 超出大小限制`);
                    return;
                }
                data.showFile(optimizedFile);
                data.showPreview(optimizedFile);
                let extension = optimizedFile.name.substring(optimizedFile.name.lastIndexOf(".") + 1).toLowerCase();
                if (excludes.indexOf(extension) !== -1) data.showExcludedPreview();
                data.phase = 'ready';
                data.optimizeController = null;
                queueUpload(data);
            });
        };

        const removeUpload = (data) => {
            delete queue[data.guid];
            data.optimizeController?.abort();
            if (data.jqXHR) data.abort();
            data.$preview.remove();
            syncQueueActions();
        };

        // 「上传全部」只在队列里还有待上传文件时才出现（要求：空队列时别显示这个按钮）
        const syncQueueActions = () => {
            const hasPending = Object.values(queue).some((item) => item.status !== UPLOAD_SUCCESS);
            const hasRetryable = Object.values(queue).some((item) => (
                item.phase === 'error' || (item.from === 'paste' && item.phase === 'waiting')
            ));
            $('#upload-queue').toggleClass('hidden', !Object.keys(queue).length);
            $('#choose-files').toggleClass('ls-btn-primary', !hasPending);
            $('#upload-all').toggleClass('hidden', !hasRetryable);
        };
        let excludes = ['psd', 'tif']; // 排除支持预览的格式
        /**
         * 设置状态
         * @param data
         * @param status
         * @param message
         */
        const setStatus = (data, status, message) => {
            // 清空队列后，已提交的上传仍可能返回结果。
            if (!queue[data.guid]) return;
            queue[data.guid].status = data.status = status;
            syncQueueActions();
            let $info = data.$preview.find('.upload-info');
            $info.removeClass('ls-upload-success text-danger')
            let msg = '';
            switch (status) {
                case UPLOAD_WAITING:
                    msg = '等待上传';
                    break;
                case UPLOAD_SUCCESS:
                    msg = '上传成功';
                    $info.addClass('ls-upload-success');
                    break;
                case UPLOAD_ERROR:
                    msg = '上传失败';
                    $info.addClass('text-danger')
                    break;
            }
            $info.text(message ? message : msg);
        }
        $picker.fileupload({
            url: '{{ route('upload') }}',
            autoUpload: false,
            dataType: 'json',
            headers: {
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
            },
            limitMultiFileUploads: 1,
            limitConcurrentUploads: {{ $concurrent }},
            pasteZone: $(document),
            dropZone: $('#picker-dnd'),
            formData: (form) => {
                return [{name: 'strategy_id', value: $('#strategy-selected').data('id')}];
            },
            paste: (e, data) => {
                let files = [];
                $.each(data.files, function (index, file) {
                    let name = new Date().getTime().toString();
                    files[index] = new File([file], name + "." + file.name.substr(file.name.lastIndexOf('.') + 1), {
                        type: file.type,
                        lastModified: file.lastModified,
                    });
                });
                data.files = files;
                data.from = 'paste';
            },
            add: (e, data) => {
                let file = data.files[0];
                let ext = file.name.substr(file.name.lastIndexOf('.') + 1);
                if (allowSuffixes.indexOf(ext.toLowerCase()) === -1) {
                    toastr.warning(`不支持的图片格式 ${file.name}`);
                    return true;
                }
                let guid = utils.guid();
                data.guid = guid;
                queue[guid] = data;
                data.phase = 'waiting';
                data.optimizeController = null;
                const html = $('#image-preview-tpl').html().replace(/__id__/g, guid);
                data.$preview = $(html).appendTo($previews.show());
                const showFile = (currentFile) => {
                    data.$preview.find('.upload-name').text(currentFile.name);
                    data.$preview.find('.upload-size').html(utils.sizeDisplay(currentFile.size));
                };
                data.showFile = showFile;
                showFile(file);
                setStatus(data, UPLOAD_WAITING);

                const setPreview = (blob) => {
                    if (queue[guid] !== data) return;
                    data.$preview.find('[data-operate="preview"]').attr('src', blob).removeClass('hidden');
                };
                const push = setPreview;
                const originalExtension = file.name.substring(file.name.lastIndexOf(".") + 1).toLowerCase();
                data.showPreview = (currentFile) => {
                    if (excludes.indexOf(originalExtension) !== -1) return;
                    loadImage(currentFile, function (img) {
                        if (queue[guid] !== data) return;
                        if (img.type === 'error') {
                            return;
                        }
                        setPreview(img.toDataURL());
                    }, {
                        maxWidth: 200,
                        maxHeight: 200,
                        meta: true,
                        orientation: true,
                        canvas: true
                    });
                };

                data.showExcludedPreview = () => {
                        push('data:image/png;base64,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');
                };
                if (data.from === 'paste') {
                    if (pastedAction === '{{ \App\Enums\PastedAction::Upload }}') {
                        requestUpload(data);
                    }
                } else {
                    requestUpload(data);
                }

            },
            send: (e, data) => {
                if (!queue[data.guid]) return false;
                queue[data.guid].phase = 'uploading';
                data.$preview.find('[data-operate="upload"]').hide();
            },
            progress: (e, data) => {
                let progress = parseInt(data.loaded / data.total * 100, 10);
                let $uploadInfo = data.$preview.find('.upload-info');
                let $uploadProgress = data.$preview.find('.upload-progress');
                let rate = progress + '%';
                $uploadInfo.text('上传中...' + rate);
                $uploadProgress.css('width', rate);
            },
            done: (e, data) => {
                if (!queue[data.guid]) return;
                let response = data.result;
                if (response.status) {
                    queue[data.guid].phase = 'success';
                    hostedImageCount += 1;
                    $('#hosted-image-count').text(hostedImageCount.toLocaleString('zh-CN'));
                    // 如果开启了自动清除缩略图功能
                    if ({{ (Auth::check() && Auth::user()->configs->get(\App\Enums\UserConfigKey::IsAutoClearPreview)) ? 1 : 0 }}) {
                        delete queue[data.$preview.data('id')];
                        syncQueueActions();
                        data.$preview.remove();
                    } else {
                        setStatus(data, UPLOAD_SUCCESS)
                        data.$preview.attr('uploaded', true);
                    }

                    // 追加链接
                    let links = response.data.links;
                    // fork：链接旁边带一张小缩略图 —— 多图上传时一眼看出哪个链接对应哪张图。
                    // 缩略图地址接口本来就返回了（thumbnail_url）；非图片文件没有该字段就不显示预览。
                    let thumb = links.thumbnail_url ? links.thumbnail_url.toString() : '';
                    for (let key in links) {
                        // 行：缩略图固定 40x40 不压缩；文本 min-w-0 + truncate 单行省略，
                        // 不再让长 URL 顶到卡片右边缘溢出（原来是 overflow-scroll 横向滚动条）。
                        // select-all / cursor-pointer 原样保留，点行选中的复制行为不变。
                        let row = '<div class="flex items-center gap-2 mt-1 min-w-0">';
                        if (thumb) {
                            row += '<img src="' + thumb + '" alt="缩略图" class="w-10 h-10 rounded object-cover bg-surface-2 shrink-0" onerror="this.style.display=\'none\'">';
                        }
                        row += '<p class="min-w-0 flex-1 truncate select-all bg-surface-2 hover:bg-surface-3 text-ink-2 rounded px-2 py-1 cursor-pointer">' + links[key].toString() + '</p>';
                        row += '</div>';
                        $('#links [data-tab="' + key + '"]').append(row);
                    }
                    $links.show();
                    utils.setCapacityProgress(response.data.size);
                } else {
                    queue[data.guid].phase = 'error';
                    setStatus(data, UPLOAD_ERROR, "上传失败, " + response.message);
                    // 重新显示上传按钮
                    data.$preview.find('[data-operate="upload"]').show();
                }
            },
            fail: (e, data) => {
                if (data.errorThrown !== 'abort') {
                    if (!queue[data.guid]) return;
                    queue[data.guid].phase = 'error';
                    // 重新显示上传按钮
                    data.$preview.find('[data-operate="upload"]').show();
                    if (data.jqXHR.status === 419) {
                        return setStatus(data, UPLOAD_ERROR, '令牌错误，请刷新网页重试');
                    }
                    return setStatus(data, UPLOAD_ERROR, '服务端异常，请稍后重试');
                }
            },
            // 等同于jq的complete
            always: (e, data) => {

            }
        });

        $(document).on('drop dragover', (e) => e.preventDefault());
        $('#picker-dnd').on('dragover', function () {
            this.classList.add('is-dragging');
        }).on('dragleave drop', function () {
            this.classList.remove('is-dragging');
        });

        $('#upload-all').click((e) => {
            e.stopPropagation();
            Object.values(queue).forEach(requestUpload);
        });

        $previews.on('click', '[data-operate]', function (e) {
            e.stopPropagation();
            let $preview = $(this).closest('[data-id]');
            let method = $(this).data('operate');
            let id = $preview.data('id');
            if (method === 'remove') {
                removeUpload(queue[id]);
            }
            if (method === 'upload') {
                requestUpload(queue[id]);
            }
            if (method === 'preview') {
                let file = queue[id].files[0];
                if (excludes.indexOf(file.name.substring(file.name.lastIndexOf(".") + 1).toLowerCase()) === -1) {
                    let reader = new FileReader();
                    reader.readAsDataURL(file);
                    reader.onloadend = function (e) {
                        $('#preview-modal img').attr('src', e.target.result);
                        Alpine.store('modal').open('preview-modal')
                    }
                }
            }
        });

        $('#clear').click(function (e) {
            e.stopPropagation();
            Object.values(queue).forEach(removeUpload);
        });

        $('[data-tab-name]').click(function () {
            $(this).removeClass('active border-transparent')
                .addClass('active border-brand')
                .siblings()
                .removeClass('active border-brand')
                .addClass('border-transparent');
            $('[data-tab]').hide();
            $('[data-tab="' + $(this).data('tab-name') + '"]').show()
        });

        $('#clear-all').click(function () {
            $('[data-tab]').html('')
            $links.hide();
        });
    </script>
@endpush
