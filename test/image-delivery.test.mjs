import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

const nginx = read('nginx.conf.template');
assert.match(nginx, /sendfile on;/);
assert.match(nginx, /try_files \$uri @lsky_php;/);
assert.match(nginx, /location \^~ \/__lsky_delivery\/\s*\{\s*internal;/);
assert.match(nginx, /alias \/var\/www\/html\/storage\/app\/public-images\/;/);
assert.match(nginx, /max_ranges 0;/);
assert.match(nginx, /open_file_cache off;/);
assert.doesNotMatch(nginx, /autoindex\s+on/);
assert.match(nginx, /X-Lsky-Delivery "hit"/);
assert.ok(nginx.includes('location ~ "^/[A-Za-z0-9]{1,64}\\.(?:jpg|jpeg|png|gif|webp|bmp|ico|tif|tiff|psd)$" {'));
assert.match(nginx, /worker_rlimit_nofile 4096;/);
assert.doesNotMatch(nginx, /^\s*keepalive\s+\d+;/m);
assert.doesNotMatch(nginx, /fastcgi_keep_conn\s+on;/);

const dockerfile = read('Dockerfile');
assert.match(dockerfile, /FROM \$\{PHP_FPM_IMAGE_REF\}/);
assert.match(dockerfile, /ARG PHP_FPM_IMAGE_REF=php:8\.3-fpm-bookworm@sha256:[0-9a-f]{64}/);
assert.match(dockerfile, /CMD \["supervisord","-c","\/etc\/supervisor\/lsky\.conf"\]/);
assert.doesNotMatch(dockerfile, /CMD \["apachectl"/);
assert.match(dockerfile, /nginx -t -c \/etc\/nginx\/lsky-test\.conf/);

const migration = read('src/database/migrations/2026_12_30_000001_create_image_objects_and_delivery_indexes.php');
assert.match(migration, /\['strategy_id', 'sha256', 'byte_size'\]/);
assert.match(migration, /images_user_created_idx/);
assert.match(migration, /images_user_size_idx/);

const delivery = read('src/app/Services/ImageDelivery.php');
assert.match(delivery, /flock\(\$lock, LOCK_EX\)/);
assert.match(delivery, /@link\(\$sourcePath, \$candidate\)/);
assert.match(delivery, /@link\(\$objectPath, \$temporary\)/);
assert.match(delivery, /@rename\(\$candidate, \$objectPath\)/);
assert.match(delivery, /tombstonePath/);
assert.match(delivery, /hash_equals\(\$object->sha256, hash_final\(\$hash\)\)/);
assert.match(delivery, /withContentLock/);

const controller = read('src/app/Http/Controllers/Controller.php');
assert.match(controller, /isTombstoned\(\$image\)/);
assert.match(controller, /X-Accel-Redirect/);
assert.match(controller, /streamAndCache/);
assert.match(controller, /connection_aborted\(\)/);

const deletion = read('src/app/Services/ImageDeletionService.php');
assert.match(deletion, /stageUnpublish/);
assert.match(deletion, /DB::transaction/);
assert.match(deletion, /restoreUnpublish/);
assert.match(deletion, /finalizeUnpublish/);
assert.match(deletion, /deleteIfUnreferenced/);

const imageService = read('src/app/Services/ImageService.php');
assert.match(imageService, /hash_init\('md5'\)/);
assert.match(imageService, /hash_init\('sha1'\)/);
assert.match(imageService, /hash_init\('sha256'\)/);
assert.match(imageService, /if \(! \$value\) \{\s*continue;/);
assert.match(imageService, /\[\$object, \$created\] = \$objectService->claimWithSource\(/);

const objectService = read('src/app/Services/ImageObjectService.php');
assert.match(objectService, /reserved_until/);
assert.match(objectService, /reservation_token/);
assert.match(objectService, /releaseReservation/);
assert.match(objectService, /claimWithSource/);
assert.match(objectService, /withContentLock/);

const compose = read('docker-compose.yaml');
assert.match(compose, /PHP_FPM_MAX_CHILDREN/);
assert.match(compose, /IMAGE_CACHE_LIMIT_MB/);
assert.match(read('src/config/image_delivery.php'), /FILTER_VALIDATE_BOOL/);

console.log('OK: image delivery architecture invariants');
