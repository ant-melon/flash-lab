#!/usr/bin/env bash
# ─────────────────────────────────────────────────────────────────────
# Reverb 多节点同步 · 一键对照实验
#
#   bash scripts/verify-reverb-scaling.sh
#
# 做三件事：
#   1. 起双节点（scaling=true），确认 Redis 频道有 2 个订阅者
#   2. 连节点 B、从节点 A 发广播 → 期望【收到】
#   3. 关 scaling 重启两节点 → 同样操作期望【收不到】
#   4. 无论成败，最后恢复日常开发的单节点主编排
#
# 为什么必须有第 3 步：只看「收到了」无法排除消息是走别的路径
# （比如客户端其实连到了节点 A）。关掉 scaling 后同一脚本应当收不到，
# 才能证明第 2 步的到达确实依赖 Redis 跨节点同步。
# ─────────────────────────────────────────────────────────────────────
set -uo pipefail

cd "$(dirname "$0")/.."
MAIN="docker/docker-compose.dev.yml"
OVERRIDE="docker/docker-compose.reverb-scaling.yml"
# 用固定路径而非 mktemp：BSD mktemp 要求 XXXXXX 在模板末尾，
# 写 `/tmp/x-XXXXXX.yml` 会把 X 当字面字符，第二次运行就报
# "File exists"，导致对照用的 override 为空、实验静默失效。
NO_SCALING="/tmp/reverb-no-scaling.yml"
rm -f "$NO_SCALING"

main() { docker compose -f "$MAIN" "$@"; }
scaled() { docker compose -f "$MAIN" -f "$OVERRIDE" "$@"; }

wait_healthy() {
  local svc="$1" i
  for i in $(seq 1 40); do
    local status
    status="$(docker inspect --format='{{.State.Health.Status}}' "$(scaled ps -q "$svc")" 2>/dev/null || echo missing)"
    [ "$status" = "healthy" ] && return 0
    sleep 1
  done
  echo "✗ 服务 $svc 未能在 40s 内变为 healthy" >&2
  return 1
}

restore() {
  echo ""
  echo "── 恢复单节点主编排 ──"
  scaled rm -sf reverb-2 >/dev/null 2>&1 || true
  main up -d --no-build --force-recreate reverb >/dev/null 2>&1 || true
  rm -f "$NO_SCALING"
  echo "✓ 已恢复（reverb 单节点，scaling=false）"
}
trap restore EXIT

cat > "$NO_SCALING" <<'EOF'
# 对照用：只在最外层覆盖 scaling 开关，其余沿用 override 的配置
services:
  reverb:
    environment:
      REVERB_SCALING_ENABLED: "false"
  reverb-2:
    environment:
      REVERB_SCALING_ENABLED: "false"
EOF

echo "═══ 1. 启动双节点（scaling=true）═══"
# --no-build：主 reverb 服务带 build 段，若不加这个，compose 在
# override 组合下会重新走一遍 Dockerfile（拉 composer:2 + 编译扩展），
# 实测能卡数分钟。镜像早已存在，直接复用即可。
scaled up -d --no-build --force-recreate reverb reverb-2 2>&1 | tail -6
wait_healthy reverb && wait_healthy reverb-2 || exit 1

echo ""
echo "═══ 2. Redis 频道订阅者数（应为 2：两个 Reverb 节点）═══"
SUBS="$(main exec -T redis redis-cli PUBSUB NUMSUB reverb | tail -1)"
echo "  PUBSUB NUMSUB reverb → $SUBS"
[ "$SUBS" = "2" ] || { echo "✗ 订阅者数不是 2，scaling 可能没生效" >&2; exit 1; }

echo ""
echo "═══ 3. 跨节点验证：客户端在节点 B，广播从节点 A 发出 ═══"
node scripts/verify-reverb-scaling.js --expect=receive || exit 1

echo ""
echo "═══ 4. 对照：关掉 scaling 重启两节点，重复同一操作 ═══"
docker compose -f "$MAIN" -f "$OVERRIDE" -f "$NO_SCALING" \
  up -d --no-build --force-recreate reverb reverb-2 2>&1 | tail -4
wait_healthy reverb && wait_healthy reverb-2 || exit 1
sleep 2
node scripts/verify-reverb-scaling.js --expect=none || exit 1

echo ""
echo "═══ 对照实验通过：Redis 跨节点同步是节点 B 能收到消息的唯一原因 ═══"
