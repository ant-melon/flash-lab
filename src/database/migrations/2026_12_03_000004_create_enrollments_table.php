<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * [阶段1-地基版] 故意不加 (user_id, course_id) 唯一约束，可重复选课。
     * 阶段3 用 Cache::lock 做原子选课，并补唯一索引兜底。
     */
    public function up(): void
    {
        Schema::create('enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id'); // [阶段1缺陷] 无索引 / 无唯一约束
            $table->foreignId('course_id'); // [阶段1缺陷] 无索引
            $table->tinyInteger('status')->default(1)->comment('1=正常, 0=已退课');
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollments');
    }
};
