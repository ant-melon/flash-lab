<?php

namespace Database\Seeders;

use App\Models\Chapter;
use App\Models\Course;
use App\Models\Ebook;
use App\Models\Enrollment;
use App\Models\LiveRoom;
use App\Models\Progress;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * 阶段1 种子数据：规模刻意做大，让压测能暴露瓶颈。
 * - 200 门课程 / 2000 章节 / 50 电子书 / 500 用户
 * - 20000 选课记录 / 50000 进度记录（无索引，压测时直写库会打挂 MySQL）
 */
class EduSeeder extends Seeder
{
    public function run(): void
    {
        // 用户
        $users = [];
        for ($i = 1; $i <= 500; $i++) {
            $users[] = [
                'name' => "学员{$i}",
                'email' => "student{$i}@edu-lab.test",
                'password' => Hash::make('password'),
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        foreach (array_chunk($users, 100) as $chunk) {
            User::insert($chunk);
        }
        $this->command?->info('用户 500 条 OK');

        // 课程 + 章节（故意让 chapter.course_id 无索引）
        $courseIds = [];
        for ($i = 1; $i <= 200; $i++) {
            $course = Course::create([
                'title' => "课程{$i}：高并发架构",
                'slug' => "course-{$i}",
                'description' => str_repeat('这是一门关于在线教育高并发的课程。', 8),
                'teacher' => "讲师" . (($i % 20) + 1),
                'price' => 99 + ($i % 5) * 50,
                'cover_url' => "/covers/{$i}.jpg",
                'status' => 1,
                'published_at' => now()->subDays($i),
            ]);
            $courseIds[] = $course->id;

            $chapters = [];
            for ($j = 1; $j <= 10; $j++) {
                $chapters[] = [
                    'course_id' => $course->id,
                    'title' => "第{$j}章",
                    'sort_order' => $j,
                    'duration_seconds' => 600 + $j * 60,
                    'video_url' => "/videos/{$i}/{$j}.m3u8",
                    'is_free' => $j === 1,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            Chapter::insert($chapters);
        }
        $this->command?->info('课程 200 / 章节 2000 OK');

        // 电子书
        $ebooks = [];
        for ($i = 1; $i <= 50; $i++) {
            $ebooks[] = [
                'title' => "电子书{$i}：PHP 高并发实战",
                'author' => "作者" . (($i % 10) + 1),
                'description' => '一本讲 PHP 高并发的书',
                'file_key' => "ebooks/{$i}.pdf",
                'file_size' => 1024 * 1024 * (2 + $i % 10),
                'page_count' => 200 + $i * 3,
                'published_at' => now()->subDays($i),
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        Ebook::insert($ebooks);
        $this->command?->info('电子书 50 OK');

        // 选课记录 20000 条
        // 同样改成分批边生成边插入，避免整数组驻留内存（原因见下方进度记录处）。
        $batch = [];
        for ($i = 0; $i < 20000; $i++) {
            $batch[] = [
                'user_id' => ($i % 500) + 1,
                'course_id' => $courseIds[$i % 200],
                'status' => 1,
                'enrolled_at' => now()->subDays($i % 90),
                'created_at' => now(), 'updated_at' => now(),
            ];

            if (count($batch) >= 1000) {
                Enrollment::insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            Enrollment::insert($batch);
        }
        $this->command?->info('选课记录 20000 OK');

        // 进度记录 50000 条（阶段1 直接写库，无索引，压测时会成为瓶颈）
        //
        // 【内存修复】原实现先把 50000 条塞进 $progress 数组再分批插入，
        // 单个数组约占 100MB，加上 PDO 参数绑定，默认 128MB 的 memory_limit
        // 直接爆掉（实测 fatal: Allowed memory size exhausted）。
        // 改为「攒满一批就插入并清空」，峰值内存从 100MB 降到约 2MB。
        $batch = [];
        for ($i = 0; $i < 50000; $i++) {
            $batch[] = [
                'user_id' => ($i % 500) + 1,
                'course_id' => $courseIds[$i % 200],
                'chapter_id' => ($i % 10) + 1,
                'progress_percent' => $i % 101,
                'last_position' => ($i * 37) % 3600,
                'created_at' => now()->subDays($i % 30), 'updated_at' => now(),
            ];

            if (count($batch) >= 1000) {
                Progress::insert($batch);
                $batch = []; // 关键：及时释放，否则等同于原实现
            }
        }
        if ($batch !== []) {
            Progress::insert($batch);
        }
        $this->command?->info('进度记录 50000 OK');

        // 直播房间
        $rooms = [];
        for ($i = 1; $i <= 20; $i++) {
            $rooms[] = [
                'course_id' => $courseIds[$i - 1],
                'title' => "直播课{$i}",
                'online_count' => rand(0, 500),
                'starts_at' => now()->addHours($i),
                'ends_at' => now()->addHours($i + 2),
                'status' => $i % 3,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        LiveRoom::insert($rooms);
        $this->command?->info('直播房间 20 OK');
    }
}
