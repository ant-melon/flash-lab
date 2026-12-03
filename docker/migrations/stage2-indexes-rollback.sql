-- ============================================
-- 阶段2 索引回滚脚本（对照实验用）
--
-- 用途：临时删除阶段2 补的六条索引，跑一轮「干净数据 + 无索引」基线，
--      以便把「索引」和「数据量」两个变量彻底隔离开。
--
-- ⚠️ 删完一定要跑 migrate 恢复：
--      docker compose -f docker-compose.dev.yml exec -T mysql \
--        mysql -uroot edu_lab < migrations/stage2-indexes.sql
--
-- 执行方式（在 docker/ 目录下）：
--   docker compose -f docker-compose.dev.yml exec -T mysql \
--     mysql -uroot edu_lab < migrations/stage2-indexes-rollback.sql
-- ============================================

-- 1. chapters
ALTER TABLE chapters DROP INDEX idx_course_sort;

-- 2. progress
ALTER TABLE progress DROP INDEX idx_user_course_id;

-- 3. enrollments
ALTER TABLE enrollments DROP INDEX idx_user_course;

-- 4. courses slug 唯一
ALTER TABLE courses DROP INDEX uk_slug;

-- 5. courses status
ALTER TABLE courses DROP INDEX idx_status_id;

-- 6. live_rooms
ALTER TABLE live_rooms DROP INDEX idx_course_status;
