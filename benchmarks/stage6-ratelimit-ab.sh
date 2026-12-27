#!/usr/bin/env bash
# ═══════════════════════════════════════════════════════════════════════
# 限流专题：开 / 关入口限流 A/B 对照 + Redis 故障降级实测
#
# 用法：./benchmarks/stage6-ratelimit-ab.sh [--duration=15s] [--conns=100]
#
# ── 口径 ──
# 目标：本机 wrk 打 nginx(8081) → app(PHP-FPM) → /api/v1/courses（read 层）
# 变量：API_RATE_LIMIT_ENABLED = false / true
# 参数：read 层 capacity=120、refill=2.0/s；100 并发持续洪峰必然超桶。
#
# ── 为什么用临时 override 文件切换 ──
# app 容器内的 config() 在进程启动时读取，docker compose exec -e 只影响
# 新起的 CLI 进程，不会改变已经在跑的 php-fpm worker。用临时 override
# + --force-recreate app 才是干净的 A/B（与阶段5 脚本同款做法）。
#
# ── 三个状态 ──
#   off       : 无限流基线，所有请求直达后端
#   on        : 令牌桶开启，超桶请求返回 429 + Retry-After
#   degraded  : 停掉 redis 容器，验证 fail-open 放行 + 课程缓存降级查 DB
# ═══════════════════════════════════════════════════════════════════════
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
DEV="$ROOT/docker/docker-compose.dev.yml"
OVERRIDE="/tmp/flash-lab-ratelimit-ab.yml"
URL="http://localhost:8081/api/v1/courses"

DURATION="15s"
CONNS="100"
THREADS="4"

for arg in "$@"; do
  case "$arg" in
    --duration=*) DURATION="${arg#*=}" ;;
    --conns=*) CONNS="${arg#*=}" ;;
    -h|--help) head -18 "$0"; exit 0 ;;
  esac
done

if ! command -v wrk >/dev/null 2>&1; then
  echo "❌ 本机未安装 wrk（brew install wrk）" >&2
  exit 1
fi

step() { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }

restore() {
  rm -f "$OVERRIDE"
  docker compose -f "$DEV" start redis >/dev/null 2>&1 || true
  docker compose -f "$DEV" up -d --force-recreate app >/dev/null 2>&1 || true
}
trap restore EXIT

write_override() {
  cat > "$OVERRIDE" <<EOF
services:
  app:
    environment:
      API_RATE_LIMIT_ENABLED: "$1"
      API_RATE_LIMIT_FAIL_OPEN: "true"
      API_RATE_LIMIT_READ_CAPACITY: "120"
      API_RATE_LIMIT_READ_REFILL: "2.0"
EOF
  docker compose -f "$DEV" -f "$OVERRIDE" up -d --force-recreate app >/dev/null 2>&1
  sleep 2
}

run_wrk() {
  local label="$1"
  local before after
  step "$label"
  # nginx 官方镜像把 access.log 软链到 stdout，用 docker logs 按行号切片
  # 就能拿到本轮压测的精确状态码分布（wrk 4.2 的 Lua response 回调不触发）
  before="$(docker logs docker-nginx-1 2>&1 | wc -l | tr -d ' ')"
  wrk -t"$THREADS" -c"$CONNS" -d"$DURATION" --timeout 3s "$URL" \
    | grep -E 'Requests/sec|Latency|Non-2xx' || true
  after="$(docker logs docker-nginx-1 2>&1 | wc -l | tr -d ' ')"
  echo "    STATUS: $(docker logs docker-nginx-1 2>&1 | tail -n +$((before + 1)) | awk '{print $9}' | sort | uniq -c | tr '\n' ' ')"
}

# ── off：基线 ──
write_override false
run_wrk 'A. 无限流基线（API_RATE_LIMIT_ENABLED=false）'

# ── on：令牌桶生效 ──
write_override true
run_wrk 'B. 入口令牌桶开启（capacity=120, refill=2/s）'

step 'C. 检查 429 响应头（Retry-After / X-RateLimit-Remaining）'
curl -s -D - -o /dev/null "$URL" | grep -iE '^(HTTP/|retry-after:|x-ratelimit-remaining:|x-request-id:)' || true

# ── degraded：Redis 故障，验证 fail-open + 缓存降级 ──
step 'D. Redis 故障降级（停 redis，fail-open=true）'
docker compose -f "$DEV" stop redis >/dev/null 2>&1
sleep 1
for i in 1 2 3; do
  CODE="$(curl -s -o /dev/null -w '%{http_code}' --max-time 3 "$URL")"
  echo "    第 $i 次请求 → HTTP $CODE"
done
docker compose -f "$DEV" start redis >/dev/null 2>&1

printf '\n\033[1;32m=== 限流 A/B 与降级验证完成（已恢复默认编排）===\n\033[0m'
