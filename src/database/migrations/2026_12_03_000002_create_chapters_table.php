<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * [阶段1-地基版] course_id 故意不建索引，课程详情查询将产生全表扫描。
     * 阶段2 补 (course_id, sort_order) 复合索引，并加 Redis 缓存。
     */
    public function up(): void
    {
        Schema::create('chapters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id'); // [阶段1缺陷] 无索引
            $table->string('title', 200);
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->string('video_url', 500)->nullable();
            $table->boolean('is_free')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chapters');
    }
};
