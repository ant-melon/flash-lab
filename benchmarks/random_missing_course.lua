-- wrk Lua 脚本：随机不存在的课程 id（缓存穿透攻击模拟）
--
-- 背景：课程 id 是 1~200。用 100000~999999 的随机 id 模拟「攻击者
-- 用随机 id 刷接口」的场景 —— 每个 id 都是第一次出现，无法被缓存命中，
-- 这正是缓存穿透治理要挡的流量形态。
--
-- 为什么不用固定 id：固定 id 第一次穿透后就会被空值缓存记住，第二次起
-- 全部命中，测不出真实攻击下的防护效果。随机 id 才能保证每个请求都是
-- 「新的无效 id」。
--
-- wrk 的 math.random 在每个线程独立播种，配合不同请求能覆盖大范围 id。

math.randomseed(os.time())

request = function()
  local id = math.random(100000, 999999)
  return wrk.format("GET", "/api/v1/courses/" .. id)
end
