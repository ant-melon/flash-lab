<?php

use App\Models\Course;
use App\Services\CourseBloomFilter;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * 构建课程 id 布隆过滤器。
 *
 * 在课程数据变更（seed / 导入 / 手工增删）后必须执行，否则 BF 与实际
 * 课程表不一致：漏加 id 会让真实课程被误判为不存在（返回 404），
 * 多留 id 只会增加假阳性（由空值缓存兜底，不影响正确性）。
 *
 * 全量重建而非增量：BF 不支持删除，课程被删后旧位无法清除，
 * 只有整体重建才能保证准确。
 */
Artisan::command('courses:build-bloom', function () {
    $ids = Course::query()->pluck('id')->all();

    app(CourseBloomFilter::class)->rebuild($ids);

    $this->info(sprintf(
        '布隆过滤器构建完成：%d 个课程 id 已写入 bitmap %s',
        count($ids),
        CourseBloomFilter::BITMAP_KEY,
    ));
})->purpose('重建课程 id 布隆过滤器（课程数据变更后执行）');
