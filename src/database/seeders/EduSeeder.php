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
 * 种子数据：规模刻意做大，让压测能暴露瓶颈。
 * - 200 门课程 / 2000 章节 / 50 电子书 / 500 用户
 * - 20000 选课记录 / 20000 进度记录 / 20 直播间 = 42770 业务表行
 *
 * ⚠️ 旧注释写的是「50000 进度记录（无索引，压测时直写库会打挂 MySQL）」，
 * 那是阶段1 的口径，已过时两处：
 *   1. 阶段3 给 progress 加了 uk_user_course 唯一索引，(user, course) 只能有一行。
 *      原 (i%500, i%200) 公式在 50000 条里只产生 1000 个唯一组合（重复 50 次），
 *      重播种时第 1001 条就会撞唯一键，所以进度口径改为 20000（与选课集合对齐）。
 *   2. 「无索引」是阶段1 故意保留的缺陷，阶段2/3 已补齐索引，
 *      现在压测打的不是全表扫描，而是索引 + 缓存 + 队列的真实形态。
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

        // ── 选课记录 20000 条 ──
        //
        // 【阶段3 回归修复】必须生成「唯一组合」，不能再用 (i%500, i%200)。
        //
        // 原实现：user_id = (i%500)+1、course_id = courseIds[i%200]，
        // i 从 0 递增到 19999。因为 500 与 200 有公因数 100，
        // 两个模运算的周期是最小公倍数 lcm(500,200) = 1000 ——
        // 也就是说 20000 条里只有 1000 个唯一组合，每条重复 20 次。
        //
        // 阶段1/2 时 enrollments 没有唯一约束，重复插入只是脏数据，
        // 所以这个问题一直没暴露。阶段3 为抢课原子性加了
        // uk_enrollments_user_course(user_id, course_id) 之后，
        // 第 1001 条必然撞唯一键，seeder 直接抛
        // UniqueConstraintViolationException 挂掉。
        //
        // 现改为：500 用户 × 40 门课 = 20000 个唯一组合，正好铺满。
        //
        // 公式 courseIdx = (round*5 + uid-1) % 200 的构造理由：
        //   固定 uid 时，round 从 0 到 39，courseIdx 以步长 5 递增，
        //   在模 200 下恰好覆盖 40 个互不相同的值 ——
        //   步长 5 与模数 200 的最大公约数是 5，40 × 5 = 200 刚好绕回起点，
        //   所以 40 个值必然不重复（若步长与模数互质，40 个值只覆盖 40/200，
        //   仍不重复但会挤在同一段区间；步长 5 让每个用户均匀铺满课程池）。
        //   因此 (uid, round) → (uid, courseIdx) 是单射，
        //   20000 条对应 20000 个唯一 (user_id, course_id)。
        $batch = [];
        for ($i = 0; $i < 20000; $i++) {
            $userId = ($i % 500) + 1;
            $round = intdiv($i, 500);              // 0..39（每个用户选 40 门课）
            $courseIdx = ($round * 5 + ($userId - 1)) % count($courseIds);

            $batch[] = [
                'user_id' => $userId,
                'course_id' => $courseIds[$courseIdx],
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
        $this->command?->info('选课记录 20000 OK（唯一组合 20000）');

        // ── 进度记录 50000 条 ──
        //
        // 【内存修复】原实现先把 50000 条塞进 $progress 数组再分批插入，
        // 单个数组约占 100MB，加上 PDO 参数绑定，默认 128MB 的 memory_limit
        // 直接爆掉（实测 fatal: Allowed memory size exhausted）。
        // 改为「攒满一批就插入并清空」，峰值内存从 100MB 降到约 2MB。
        //
        // 【阶段3 回归修复】与 enrollment 同样的坑，但更隐蔽：
        // 原来 (i%500, i%200) 在 50000 条里只产生 1000 个唯一组合（重复 50 次）。
        // 阶段3 把 progress 改成「一个 (user,course) 只保留一行」并加了
        // uk_progress_user_course 唯一索引后，第 1001 条就会撞键。
        //
        // 现在的口径要和 enrollment 对齐：500 用户 × 40 门课 = 20000 个组合，
        // 唯一索引下不可能有重复，所以这里取 20000 条而不是 50000 条。
        // 公式与 enrollment 完全一致 —— 同一个用户学同一批课程，
        // 这也更贴近真实业务：选过的课才有进度。
        // 备注：这会让「进度表 50000 行」的历史压测口径变成 20000 行，
        // 阶段4 报告里会注明，四阶段横向对比时以 v1 基线为参照即可。
        $batch = [];
        for ($i = 0; $i < 20000; $i++) {
            $userId = ($i % 500) + 1;
            $round = intdiv($i, 500);              // 0..39
            $courseIdx = ($round * 5 + ($userId - 1)) % count($courseIds);

            $batch[] = [
                'user_id' => $userId,
                'course_id' => $courseIds[$courseIdx],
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
        $this->command?->info('进度记录 20000 OK（唯一组合 20000，与选课对齐）');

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

        // ── 构建课程 id 布隆过滤器（缓存穿透治理）──
        //
        // 必须放在课程数据写完之后：BF 是基于当前 courses 表的位图。
        // 放在 seeder 里是为了「migrate:fresh --seed 后开箱即用」，
        // 避免忘了手动执行 courses:build-bloom 导致全站 404。
        //
        // try-catch 兜底：Redis 不可用时跳过（BF 层在那种环境本就不可用，
        // 项目会自动退化为「只有空值缓存」的一层防护，不会全站崩溃）。
        try {
            $ids = $courseIds; // seeder 前面已收集的全部课程 id
            app(\App\Services\CourseBloomFilter::class)->rebuild($ids);
            $this->command?->info('布隆过滤器构建 OK（'.count($ids).' 个课程 id）');
        } catch (\Throwable $e) {
            $this->command?->warn('布隆过滤器构建跳过：'.$e->getMessage());
        }
    }
}
