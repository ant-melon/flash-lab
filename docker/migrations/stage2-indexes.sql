-- ============================================
-- 阶段 2 索引补全（幂等版）
--
-- 为什么是幂等版：
--   原版用裸 ALTER TABLE ... ADD INDEX，重复执行会报
--   ERROR 1061 Duplicate key name，且会中断后续所有语句，
--   导致「部分完成」的中间状态难以判断。
--   MySQL 8.0+ 没有 CREATE INDEX IF NOT EXISTS，
--   所以这里先用 information_schema 判断，再用动态 SQL 执行。
--
-- 执行方式（在 docker/ 目录下）：
--   docker compose -f docker-compose.dev.yml exec -T mysql \
--     mysql -uroot edu_lab < migrations/stage2-indexes.sql
--
-- 可反复执行，结果一致。
-- ============================================

-- 1. chapters: 消除全表扫 + filesort（核心收益）
--    对应查询 SELECT * FROM chapters WHERE course_id=? ORDER BY sort_order
--    加索引前：type=ALL, rows=2000, Using where; Using filesort
--    加索引后期望：type=ref, rows≈10, Extra=NULL
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chapters'
                  AND INDEX_NAME = 'idx_course_sort');
SET @sql := IF(@exists = 0,
  'ALTER TABLE chapters ADD INDEX idx_course_sort (course_id, sort_order)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. progress: 消除主键反向全扫（最大收益）
--    对应查询 WHERE user_id=? AND course_id=? ORDER BY id DESC
--    id 放最后，让 ORDER BY id DESC LIMIT 1 能走索引反向扫，不产生 filesort
--    加索引前：type=index, key=PRIMARY, Backward index scan
--    加索引后期望：type=ref, key=idx_user_course_id
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'progress'
                  AND INDEX_NAME = 'idx_user_course_id');
SET @sql := IF(@exists = 0,
  'ALTER TABLE progress ADD INDEX idx_user_course_id (user_id, course_id, id)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. enrollments: 普通索引（UNIQUE 留到阶段 3，需先清洗重复数据）
--    种子数据里每个 (user_id, course_id) 有 20 条重复
--    （LCM(500,200)=1000，20000/1000=20 轮），现在加 UNIQUE 必然失败
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrollments'
                  AND INDEX_NAME = 'idx_user_course');
SET @sql := IF(@exists = 0,
  'ALTER TABLE enrollments ADD INDEX idx_user_course (user_id, course_id)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. courses: slug 唯一（业务约束）
--    已确认 slug 无重复（course-1 ~ course-200），可安全建立
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses'
                  AND INDEX_NAME = 'uk_slug');
SET @sql := IF(@exists = 0,
  'ALTER TABLE courses ADD UNIQUE INDEX uk_slug (slug)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5. courses: status 过滤（防御性）
--    压测没传 status 所以不影响当前数据，但真实流量会传
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses'
                  AND INDEX_NAME = 'idx_status_id');
SET @sql := IF(@exists = 0,
  'ALTER TABLE courses ADD INDEX idx_status_id (status, id)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 6. live_rooms: 为阶段 3 Reverb 弹幕铺路（20 行小表，收益微乎其微）
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_rooms'
                  AND INDEX_NAME = 'idx_course_status');
SET @sql := IF(@exists = 0,
  'ALTER TABLE live_rooms ADD INDEX idx_course_status (course_id, status)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 刷新统计信息，让优化器拿到准确基数
ANALYZE TABLE chapters, progress, enrollments, courses, live_rooms;

-- 自检：应输出 6 行
SELECT TABLE_NAME AS '表', INDEX_NAME AS '索引',
       GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS '列',
       IF(NON_UNIQUE, '普通', '唯一') AS '类型'
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME <> 'PRIMARY'
  AND TABLE_NAME IN ('chapters','progress','enrollments','courses','live_rooms')
GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE
ORDER BY TABLE_NAME, INDEX_NAME;
