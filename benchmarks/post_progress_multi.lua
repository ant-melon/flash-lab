-- wrk Lua 脚本：进度上报 POST，多用户场景
--
-- 与 post_progress.lua 的区别：
--   post_progress.lua 固定 user_id（测「单用户高频心跳」的极限合并率）
--   本脚本每个请求随机取一个用户（测「多用户同时在线」的真实负载）
--
-- 为什么需要两种：
--   单用户场景能测出合并率上限（一个窗口一次写库，无论多少心跳）。
--   但它会高估真实收益 —— 真实业务里 50 个并发用户是 50 个不同的人，
--   每个用户各自开窗口，合并率取决于「单个用户的心跳频率」而非「总并发」。
--   本脚本用 1000 个用户循环，模拟 1000 人同时在线、每人每秒一次心跳。
--
-- 用户 ID 基数 1000 的选择：
--   太小（如 10）会被合并率掩盖真实写入量；
--   太大（如 10000）则每个用户心跳稀疏，合并窗口几乎不起作用。
--   1000 对应「一个热门课程的在线人数」，比较贴近教学项目的目标场景。

math.randomseed(os.time())

wrk.method = "POST"
wrk.headers["Content-Type"] = "application/json"

-- 预生成 payload 模板，request() 里只替换 user_id——
-- 避免每次请求都做字符串拼接与 json 编码，把 CPU 从被测目标上挪开。
local USER_BASE = 900000
local USER_SPAN = 1000

function request()
  local uid = USER_BASE + math.random(1, USER_SPAN)
  wrk.body = string.format(
    '{"user_id":%d,"course_id":900001,"chapter_id":1,"progress_percent":42,"last_position":1234}',
    uid
  )
  return wrk.format("POST", nil, nil, wrk.body)
end
