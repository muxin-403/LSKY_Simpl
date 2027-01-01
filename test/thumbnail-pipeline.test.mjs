import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

const thumbnail = read('src/app/Services/ThumbnailService.php');
assert.match(thumbnail, /vipsthumbnail/);
assert.match(thumbnail, /--size=%dx%d>/);
assert.match(thumbnail, /--rotate/);
assert.match(thumbnail, /\[Q=%d,strip\]/);
assert.match(thumbnail, /VIPS_CONCURRENCY/);
assert.match(thumbnail, /setTimeout\(30\)/);
assert.match(thumbnail, /generateWithImagick/);
assert.match(thumbnail, /encode\('webp', self::QUALITY\)/);
assert.match(thumbnail, /rename\(\$temporary, \$destination\)/);
assert.match(thumbnail, /IMAGETYPE_WEBP/);
assert.match(thumbnail, /thumbnails\/%s-%d-q%d\.webp/);

const imageService = read('src/app/Services/ImageService.php');
assert.match(imageService, /app\(ThumbnailService::class\)->generate/);
assert.doesNotMatch(imageService, /encode\('png', 60\)/);

const image = read('src/app/Models/Image.php');
assert.match(image, /thumbnailVariantPath/);
assert.match(image, /ThumbnailService::class/);

const objectService = read('src/app/Services/ImageObjectService.php');
assert.match(objectService, /deleteThumbnailIfUnreferenced/);
assert.match(objectService, /thumbnail_path', \$path/);

const command = read('src/app/Console/Commands/MakeThumbnails.php');
assert.match(command, /lsky:thumbnails \{--chunk=100\} \{--force\}/);
assert.match(command, /readStream/);
assert.match(command, /chunkById\(\$chunk/);
assert.match(command, /return \$failed > 0 \? self::FAILURE : self::SUCCESS/);

const nginx = read('nginx.conf.template');
assert.match(nginx, /location ~\* \^\/thumbnails\/ \{[\s\S]*?max-age=31536000, immutable/);
assert(nginx.includes('location ~* ^/(?:css|js|fonts|static)/ {'));
assert.doesNotMatch(nginx, /\^\/\(css\|js\|fonts\|static\|thumbnails\)\//);

const imagesView = read('src/resources/views/user/images.blade.php');
assert.match(imagesView, /loading="lazy" decoding="async"/);
assert.match(imagesView, /data-max-edge="2560"/);
assert.match(imagesView, /maxEdge: keepOriginal \? null : 2560/);

const adminView = read('src/resources/views/admin/image/index.blade.php');
assert.match(adminView, /loading="lazy" decoding="async"/);

const dockerfile = read('Dockerfile');
assert.match(dockerfile, /libvips-tools/);
assert.match(dockerfile, /vipsthumbnail '--size=400x400>'/);
assert.match(dockerfile, /Imagick::queryFormats\("WEBP"\)/);

console.log('Thumbnail pipeline: libvips, fallback, cache, lazy loading and backfill contract passed');
