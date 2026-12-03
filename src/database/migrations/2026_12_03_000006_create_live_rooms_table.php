<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * [阶段1-地基版] 直播房间元数据。弹幕实时通道在阶段3 用 Reverb 接入。
     * [阶段1缺陷] course_id / status 无索引，阶段3 补。
     */
    public function up(): void
    {
        Schema::create('live_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id'); // [阶段1缺陷] 无索引
            $table->string('title', 200);
            $table->unsignedInteger('online_count')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->tinyInteger('status')->default(0)->comment('0=未开始, 1=直播中, 2=已结束');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_rooms');
    }
};
