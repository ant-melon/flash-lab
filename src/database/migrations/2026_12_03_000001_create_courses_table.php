<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * [阶段1-地基版] 故意只建主键，不建任何业务索引。
     * 阶段2 将在 slug / status 上补索引，并通过压测对比 QPS 变化。
     */
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->string('slug', 200); // [阶段1缺陷] 无索引，阶段2 补 unique
            $table->text('description')->nullable();
            $table->string('teacher', 100);
            $table->decimal('price', 8, 2)->default(0);
            $table->string('cover_url', 500)->nullable();
            $table->tinyInteger('status')->default(1)->comment('1=上架, 0=下架'); // [阶段1缺陷] 无索引
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courses');
    }
};
