<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * [阶段1-地基版] 进度上报心跳直接写库，每次心跳一条 INSERT。
     * [阶段1缺陷] 无 (user_id, course_id) 唯一约束 -> 产生大量重复行；
     * [阶段1缺陷] 无任何索引 -> 压测时这张表会把 MySQL 打挂。
     * 阶段3 改为「客户端节流 30s + 入队聚合批量 upsert」。
     */
    public function up(): void
    {
        Schema::create('progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id'); // [阶段1缺陷] 无索引
            $table->foreignId('course_id'); // [阶段1缺陷] 无索引
            $table->foreignId('chapter_id')->nullable();
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->unsignedInteger('last_position')->default(0)->comment('视频秒数 / 电子书页码');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('progress');
    }
};
