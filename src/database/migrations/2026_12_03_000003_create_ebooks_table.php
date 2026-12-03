<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * [阶段1-地基版] 电子书元数据表。文件内容放对象存储，这里只存 key。
     * 阶段2 将加临时签名 URL（Storage::temporaryUrl）与 CDN 分发。
     */
    public function up(): void
    {
        Schema::create('ebooks', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->string('author', 100);
            $table->text('description')->nullable();
            $table->string('file_key', 500); // 对象存储 key，阶段2 改用签名 URL
            $table->unsignedBigInteger('file_size')->default(0);
            $table->unsignedInteger('page_count')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ebooks');
    }
};
