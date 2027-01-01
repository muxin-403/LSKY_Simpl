# Lsky Simpl

基于 [Lsky Pro](https://github.com/lsky-org/lsky-pro) 开源版改造的自维护图床，面向个人与小团队部署，保留多用户、角色组与配额能力，并可从上游 Lsky-Pro V2.1 无损升级。

> 非官方镜像。上游开源版已停更，应用源码 vendored 在 `src/`，镜像构建不联网拉取上游。
> 当前镜像：`ghcr.io/muxin-403/lsky_simpl:latest`；完整版本记录见 [CHANGELOG.md](CHANGELOG.md)。

## 功能概览

### 上传与浏览器端优化

- 在选择或拖放图片后立即开始压缩，压缩完成即自动上传；粘贴仍遵循账号的“直接上传/等待上传”设置。保存裁剪结果也复用同一套编码器。
- 角色组允许 WebP 时，静态 JPEG/PNG/BMP/WebP 默认将最长边限制为 2560px，再使用有损 WebP（质量 85、method 4、`alpha_quality: 100`，alpha 通道保持无损）。实际上传页可勾选“保留原分辨率”，该偏好保存在当前浏览器。
- 缩图采用高平滑等比缩放、不放大；发生缩图时直接采用结果，否则仅在 WebP 至少缩小 5% 时替换原文件。
- GIF、APNG 与动态 WebP 按原文件上传；浏览器缺少能力、超过像素限制、任务取消或编码失败时回退原文件，并在上传页提示。上传大小限制以最终提交的文件为准。
- 桌面最多并行 2 个编码任务、移动端最多 1 个；取消任务会释放对应 Worker，高水位任务完成后回收内存。上传预览从压缩后的文件生成，避免自动上传时同时解码原图和压缩原图。
- 服务端不再执行原图压缩、格式转换、动态水印或覆盖式水印，相关角色组设置已失效。直接调用上传 API 时由调用方决定格式与质量；配额、审核、缩略图和远端存储继续由服务端处理。

### 图片管理与浏览

- 图片标签、相册、批量打标、标签筛选、卡片角标与标签管理。
- 图片编辑支持对 JPG/JPEG/PNG 裁剪、旋转、翻转；编辑结果作为副本上传，不改动原图。
- 看图器支持亮/暗/跟随系统主题、全屏沉浸模式、手机手势与 iOS 长按菜单；修复上游 iPhone 长按、触摸二级菜单、菜单贴边与移动端地址栏问题。
- 已注册用户可批量导出自己的原图，支持按相册、标签、存储策略和上传日期筛选，以流式 STORE ZIP 输出。
- 保留多用户、角色组、单文件大小、用户配额、相册与图片可见性控制；容量配置支持 KB/MB/GB/TB 与无限制选项。

### 存储

- 支持本地、WebDAV 与 OpenList 存储策略，并保留多策略、配额与去重。
- 所有图片统一由本站输出，地址保持 `https://你的域名/{key}.{ext}`，不返回存储后端直链，无需为存储桶配置 CORS。
- OpenList 支持大文件 multipart 流式分片上传、有限重试与续传已接收分片；需要 OpenList 4.2.5 或更高版本并在后台启用 multipart，默认分片 8 MiB，设为 0 可禁用。

### 界面与安全

- 前端 UI 全面重做，支持亮色、暗色与跟随系统，侧栏折叠、移动端导航、图库框选与无限滚动。
- 移除画廊（站内用户不再互相浏览公开图片）、SVG 上传和后台在线升级；升级改为随镜像部署完成。
- 登录、注册、找回密码等认证接口带路由级限流；不信任客户端伪造的转发头；PHP 8.3 运行环境与依赖保持安全版本线。
- 容器内 HTTPS 使用首次启动生成的自签证书，仅用于内网调试，不是公网反向代理的 CA 证书。

## 图片交付架构

运行时由 Apache prefork + mod_php 切换为同一容器内的 **Nginx + PHP-FPM + Supervisor**，仍保持单容器、单卷与默认 5 个动态 PHP worker 的低配预算。

```text
客户端 GET /{key}.{ext}
        │
        ▼
      Nginx ── 命中 storage/app/public-images/{key}.{ext} ──► sendfile 直接返回
        │
        └─ 未命中 ─► PHP-FPM ─► Laravel / SQLite / 存储策略 ─► 回退输出并重建视图
```

- **热读不经过 PHP 与数据库**：已发布图片由 Nginx 直接发送，使用内核 `sendfile`，不占用 PHP worker；页面、列表、上传、删除、导出与未命中回退仍由 PHP-FPM 处理。
- **不可变内容对象**：图片内容以“存储策略 + SHA-256 + 字节数”唯一标识，`images.object_id` 引用对象；原有 MD5、SHA-1、原文件名、存储路径与去重语义保持不变。
- **本地零额外数据块**：本地原件通过硬链接发布为只读 key 视图，不复制图片内容。
- **远端有界缓存**：远端图片按内容对象缓存一份，多个 key 通过硬链接共享；缓存总量受 `IMAGE_CACHE_LIMIT_MB` 限制。上传时尽力预热，读取未命中或缓存被淘汰时由 PHP 流式回源，完整下载并通过 SHA-256 与字节数校验后才原子发布，失败不会截断客户端响应。
- **原子发布**：派生对象与视图先写入临时文件，校验后通过原子重命名发布；缓存不是数据源，丢失、损坏、只读或空间耗尽只会退化为回源。
- **删除一致性**：删除先撤销公开视图并写入删除标记，再提交数据库删除；提交失败时恢复视图。只有最后一个对象引用消失时才删除源文件、缓存与缩略图。
- **WebP 缩略图**：优先调用 Sharp 同源的 libvips `vipsthumbnail`，生成 400×400 内、不放大、自动纠正方向的 WebP（质量 80）；libvips 不支持的格式回退 Imagick。对象记录实际缩略图路径与可用状态。
- **缩略图缓存**：新路径包含尺寸和质量参数，Nginx 与 Cloudflare 按一年 immutable 缓存；相册卡片和后台列表使用原生懒加载。
- **响应语义**：直出命中返回 `ETag`、`Cache-Control: public, max-age=31536000, immutable`、`X-Content-Type-Options: nosniff` 与 `X-Lsky-Delivery: hit`；当前图片按完整对象返回，不支持 Range 分片（`Accept-Ranges: none`）。
- **安全边界**：图片视图不在 Web 根目录下，Nginx 仅通过公开 key 正则或内部重定向访问；缓存与对象目录不可被外部列出或直接访问，点文件默认拒绝。

## 部署

推荐使用 Docker Compose：

```yaml
services:
  lskypro:
    image: ghcr.io/muxin-403/lsky_simpl:latest
    container_name: lskypro
    restart: unless-stopped
    ports:
      - "127.0.0.1:8089:8089"
    volumes:
      - ./data:/var/www/html
    environment:
      - WEB_PORT=8089
```

或等价的 `docker run`：

```bash
docker run -d --name lskypro --restart unless-stopped \
  -p 127.0.0.1:8089:8089 \
  -v "$PWD/data:/var/www/html" \
  -e WEB_PORT=8089 \
  ghcr.io/muxin-403/lsky_simpl:latest
```

仓库内的 `docker-compose.yaml` 默认把宿主机 `9080` 映射到容器 `8089`，数据目录为 `$PWD/web`；按实际目录调整即可。站点数据库、图片、缩略图、日志与缓存全部位于挂载卷 `/var/www/html` 内。

生产环境建议只把端口绑定到 `127.0.0.1`，由外层 Nginx 等反向代理终结 TLS 并转发整站；反向代理的 `client_max_body_size` 需要与容器上传上限匹配（镜像内 Nginx/PHP 默认 512 MiB）。容器自带的 HTTPS 端口使用自签证书，仅用于内网调试。

### 全新安装

1. 启动容器后访问 `http://<主机>:8089/`，自动进入安装向导。
2. 按向导填写数据库（默认 SQLite，路径可留空）与管理员账号。
3. 安装完成后进入图床，按需配置角色组、存储策略与上传限制。

### 升级与回滚

1. **先完整备份数据目录**（数据库、`.env`、`storage/` 与 `public/` 缩略图）。
2. 拉取新镜像并重建容器。入口脚本会同步新代码、清理编译视图缓存，并在启动前自动执行待处理迁移。
3. 升级后旧图片仍可通过 PHP 回退正常读取；需要让存量图片立即走 Nginx 直出时，运行下方回填命令。
4. 新增对象层不会移动或重写原图；需要回滚时使用升级前的完整数据备份最稳妥。派生视图与远端缓存目录可以随时删除并由回退路径重建。
5. 新版本会将新上传图片的缩略图生成为 WebP；需要升级历史 PNG 缩略图时，在低峰运行 `php artisan lsky:thumbnails --chunk=100`。

## 配置

以下参数均可通过环境变量覆盖；非法值会记录警告并退回默认值，不会导致容器无法启动。

| 环境变量 | 默认值 | 说明 |
| --- | --- | --- |
| `WEB_PORT` | `8089` | 容器内 HTTP 监听端口 |
| `HTTPS_PORT` | `8088` | 容器内自签 HTTPS 端口，仅供调试 |
| `PHP_FPM_MAX_CHILDREN` | `5` | 动态 PHP worker 上限；Nginx 图片直出不占 worker |
| `PHP_FPM_START_SERVERS` | `2` | PHP-FPM 启动时创建的 worker 数 |
| `PHP_FPM_MIN_SPARE_SERVERS` | `1` | 空闲 worker 下限 |
| `PHP_FPM_MAX_SPARE_SERVERS` | `3` | 空闲 worker 上限 |
| `PHP_FPM_MAX_REQUESTS` | `500` | 单个 worker 处理多少个请求后回收 |
| `PHP_MEMORY_LIMIT` | `64M` | 单次 PHP 请求内存上限，处理大图时可临时抬高 |
| `IMAGE_CACHE_LIMIT_MB` | `256` | 远端图片派生缓存上限；本地硬链接不占额外数据块；`0` 表示不保留远端缓存 |

PHP-FPM 参数只约束动态请求、回退与缓存回源；已发布图片的 Nginx 直出不受 `PHP_FPM_MAX_CHILDREN` 限制。若前置 CDN 缓存了 `/{key}.{ext}`，删除图片后需要自行刷新 CDN 缓存。

## 回填、维护与压测

### 在线回填

```bash
docker exec lskypro php artisan lsky:backfill-objects --publish
```

- 默认每批 100 张，可用 `--chunk=200` 调整；可重复执行，失败项不会写入 `object_id`，下次从断点继续。
- 不带 `--publish` 时只登记内容对象与摘要；带 `--publish` 时同时为本地图片建立硬链接视图、为远端图片建立受上限约束的校验缓存。
- 回填期间网站保持可用；未回填图片继续走原有 PHP 路径。

### 清理与修复

```bash
docker exec lskypro php artisan lsky:thumbnails --chunk=100
docker exec lskypro php artisan lsky:image-delivery-maintenance
```

- `lsky:thumbnails` 分批升级历史缩略图为当前 WebP 变体；默认跳过已完成项，`--force` 强制重建，失败时返回非零状态，可原参数续跑。
- 清理超龄的临时文件、隔离区与删除标记（默认 3600 秒，可用 `--quarantine-age=秒` 调整）。
- 重试删除无引用对象及其源文件，修复失效的 `object_id` 引用与缩略图状态，并重新应用远端缓存上限。
- 该命令只处理派生缓存和崩溃遗留，不删除仍被图片记录引用的原图。

### 容量与性能测试

`tools/benchmark-image-delivery.mjs` 只依赖 Node.js，可在资源配额之外对同一站点做闭环保底并发或开环恒定速率压测：

```bash
node tools/benchmark-image-delivery.mjs \
  --urls urls.txt \
  --base https://你的域名 \
  --concurrency 20 --warmup 5 --duration 30

node tools/benchmark-image-delivery.mjs \
  --urls urls.txt \
  --base https://你的域名 \
  --rate 50 --warmup 5 --duration 30
```

`urls.txt` 每行一个图片地址，空行与 `#` 注释会被忽略。输出包含吞吐、字节速率、状态码分布、错误数与 p50/p95/p99/max 延迟。压测时应按真实比例覆盖图片热读、首次读取、缓存淘汰、列表、上传、删除与导出，并同时记录容器 CPU、内存、磁盘、网络与 SQLite 锁等待；不要把低流量单次延迟或缓存命中率当作容量结论。

## 开发与验证

- `src/` 是 vendored 的 Laravel 应用源码；`patches/` 是供人阅读的补丁存档，不参与镜像构建。
- 前端上传优化源码在 `src/resources/js/upload-optimizer.js` 与 `src/resources/js/webp-worker.js`，构建产物位于 `src/public/js/`；两者需保持一致。
- 行为与架构契约测试位于 `test/`（Node.js ≥ 22.22）：

  ```bash
  cd test
  npm ci
  npm test
  ```

  新增测试覆盖图片交付架构不变量、浏览器压缩阈值/取消/回退/内存回收/预览复用等路径；`test/php/` 还包含导出后端并发契约测试。
- 推送到 `master` 或 `main`（以及 `v*` 标签）会触发 `.github/workflows/docker-amd64.yaml`：构建 `linux/amd64` 镜像、检查 PHP 版本与扩展、导出离线 `tar.gz`，并推送 GHCR 的 `sha-<短提交>`、默认分支 `latest` 或版本标签。
- 旧的 `.github/workflows/build-image.yaml` 推送触发已停用，仅保留手动试构建；日常发布以 `docker-amd64.yaml` 为准。
- 可用 `bash tools/diff-vs-upstream.sh` 核对 `src/` 相对上游快照的全部有意偏差。

## 许可与致谢

- 应用本体：[lsky-org/lsky-pro](https://github.com/lsky-org/lsky-pro)（GPL-3.0）；`src/` 保留上游 `LICENSE` 与全部署名。
- Docker 打包：fork 自 [HalcyonAzure/lsky-pro-docker](https://github.com/HalcyonAzure/lsky-pro-docker)（AGPL-3.0），本仓库打包脚本沿用该许可。

## 非官方镜像

本项目以自用与自维护为主，不提供官方维护保障，也不保证处理所有 issue 或 PR。使用前请自行评估功能、合规与数据安全需求；生产升级前务必完整备份。
