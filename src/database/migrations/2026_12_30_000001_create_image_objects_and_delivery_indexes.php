<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('image_objects', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('strategy_id');
            $table->char('sha256', 64);
            $table->unsignedBigInteger('byte_size');
            $table->string('md5', 32);
            $table->string('sha1', 40);
            $table->text('source_path');
            $table->string('thumbnail_path')->nullable();
            $table->boolean('thumbnail_available')->default(false);
            $table->timestamp('reserved_until')->nullable();
            $table->string('reservation_token', 32)->nullable();
            $table->timestamps();

            $table->unique(
                ['strategy_id', 'sha256', 'byte_size'],
                'image_objects_content_unique'
            );
            $table->index(
                ['strategy_id', 'md5', 'sha1'],
                'image_objects_legacy_digest_idx'
            );
            $table->index('reserved_until', 'image_objects_reserved_idx');
        });

        Schema::table('images', function (Blueprint $table) {
            $table->unsignedBigInteger('object_id')->nullable();
            $table->index('object_id', 'images_object_idx');
            $table->index(['user_id', 'created_at'], 'images_user_created_idx');
            $table->index(['user_id', 'album_id', 'created_at'], 'images_user_album_created_idx');
            $table->index(['uploaded_ip', 'user_id', 'created_at'], 'images_uploader_created_idx');
            $table->index(['user_id', 'size'], 'images_user_size_idx');
            $table->index('created_at', 'images_created_idx');
        });
    }

    public function down()
    {
        Schema::table('images', function (Blueprint $table) {
            $table->dropIndex('images_object_idx');
            $table->dropIndex('images_user_created_idx');
            $table->dropIndex('images_user_album_created_idx');
            $table->dropIndex('images_uploader_created_idx');
            $table->dropIndex('images_user_size_idx');
            $table->dropIndex('images_created_idx');
            $table->dropColumn('object_id');
        });

        Schema::dropIfExists('image_objects');
    }
};
