-- wrk Lua 脚本：进度上报 POST 请求
--
-- 【重要】user_id / course_id 故意用 900001 / 900001 —— 一个种子数据里不存在的组合。
--
-- 原因（2026-12-03 发现的压测污染问题）：
-- 原脚本固定发 user_id:1, course_id:1，而 run.sh 第 5 个场景读的正是 GET /progress/1/1。
-- 于是每跑一次压测，就往「被读的那个 key」里插几千条重复行：
--   17:05 → 8,639 条
--   19:20 → 13,475 条（跑一次涨 4,836 条）
-- 导致各阶段压测的数据集本身在变，v1 / v2-index-only / v2-cache 之间无法可比。
--
-- 现在写压测落到孤立组合，读场景的返回行数恒定，数据才可比。
-- 若以后要专门测「大结果集」场景，应该另建一个独立的、行数可控的场景，而不是靠污染。
--
-- wrk 4.x 不支持 -d 传 body，POST body 必须通过脚本的 request() 方法
wrk.method = "POST"
wrk.body   = '{"user_id":900001,"course_id":900001,"chapter_id":1,"progress_percent":42,"last_position":1234}'
wrk.headers["Content-Type"] = "application/json"
