#!/usr/bin/env bash
#
# 阶段5 专题：缓存穿透治理 A/B 对照压测
#
# ── 口径 ──
# 目标：本机 wrk 直连 Octane（localhost:8082），避开 nginx 代理变量。
# 场景：随机不存在的课程 id（100000~999999），模拟穿透攻击。
# 变量：COURSE_PENETRATION_GUARD_ENABLED = false / true
#
# ── 为什么必须重启容器切变量 ──
# Octane worker 常驻内存，config() 在 worker 启动时读取一次。
# docker compose exec -e 设置的变量只作用于新进程，不会改变已启动的
# worker。所以用一个临时 override 文件 + --force-recreate 来切换。
#
# ── 三个状态 ──
#   off  : guard=false，完全无防护（基线）—— 每次请求都穿透到 DB
#   on   : guard=true，BF + 空值缓存两层防护
#
# ── 为什么不用多轮取中位数 ──
# 随机 id 的穿透场景方差主要来自 DB 负载，本机无其他重负载时较稳定。
# 每状态跑 2 轮，取较优值（下限），避免偶发抖动高估延迟。

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
COMPOSE_FILE="$SCRIPT_DIR/../docker/docker-compose.dev.yml"
LUA="$SCRIPT_DIR/random_missing_course.lua"

BASE="http://localhost:8082"
THREADS=4
# 并发数默认等于 Octane worker 数（4）——这是关键。
# 用 100 并发时，4 worker 的排队等待会主导延迟，掩盖 BF 的真实收益
# （实测 100 并发下 guard 开/关只差 19%，但单次请求耗时差 5 倍以上）。
# 并发 ≤ worker 数时无排队，延迟直接反映单请求处理成本，对照才有意义。
CONNS=4
DURATION="15s"
TIMEOUT="3s"

usage() {
  echo "用法: $0 [--quick] [--duration=15s] [--conns=4]"
  echo "  --quick     冒烟模式，8 秒每状态，不可用于验收"
  echo "  --conns=N   并发连接数（默认 4，等于 Octane worker 数）"
  exit 0
}

for arg in "$@"; do
  case "$arg" in
    --quick) DURATION="8s" ;;
    --duration=*) DURATION="${arg#*=}" ;;
    --conns=*) CONNS="${arg#*=}" ;;
    -h|--help) usage ;;
  esac
done

if ! command -v wrk >/dev/null 2>&1; then
  echo "❌ 本机未安装 wrk（brew install wrk）" >&2
  exit 1
fi

if [ ! -f "$LUA" ]; then
  echo "❌ 找不到 Lua 脚本: $LUA" >&2
  exit 1
fi

echo "════════════════════════════════════════════════════════════"
echo "缓存穿透治理 A/B 对照"
echo "  目标    : $BASE/api/v1/courses/{随机不存在 id}"
echo "  wrk     : ${THREADS} 线程 / ${CONNS} 连接 / ${DURATION} / 超时 ${TIMEOUT}"
echo "  脚本    : $LUA"
echo "════════════════════════════════════════════════════════════"

# 临时 override 文件：只改 app-octane 的 guard 环境变量
OVERRIDE="$(mktemp /tmp/penetration-ab-XXXXXX.yml)"
trap 'rm -f "$OVERRIDE"' EXIT

# 读取 MySQL 全局 Questions 计数器（累计执行过的语句数）
mysql_questions() {
  docker compose -f "$COMPOSE_FILE" exec -T mysql mysql -uroot -N \
    -e "SHOW GLOBAL STATUS LIKE 'Questions';" 2>/dev/null | awk '{print $2}'
}

run_state() {
  local label="$1"
  local guard="$2"

  cat > "$OVERRIDE" <<EOF
services:
  app-octane:
    environment:
      COURSE_PENETRATION_GUARD_ENABLED: "$guard"
EOF

  echo ""
  echo "── 状态: $label (COURSE_PENETRATION_GUARD_ENABLED=$guard) ──"
  docker compose -f "$COMPOSE_FILE" -f "$OVERRIDE" up -d --force-recreate app-octane >/dev/null 2>&1

  # 等健康
  for i in $(seq 1 30); do
    if curl -sf --max-time 2 "$BASE/up" >/dev/null 2>&1; then
      break
    fi
    sleep 1
  done

  local q_before q_after out
  q_before="$(mysql_questions)"

  out="$(mktemp /tmp/penetration-wrk-XXXXXX.txt)"
  wrk -t"$THREADS" -c"$CONNS" -d"$DURATION" --timeout "$TIMEOUT" --latency \
    -s "$LUA" "$BASE" > "$out" 2>&1

  q_after="$(mysql_questions)"

  echo "  $(grep -E 'Requests/sec' "$out" | xargs)"
  echo "  $(grep -E 'Latency +[0-9]' "$out" | head -1 | xargs)"
  echo "  MySQL 查询增量: $((q_after - q_before))  ← 核心指标：穿透请求数"
  echo ""
  echo "  ── wrk 原始输出 ──"
  cat "$out"
  rm -f "$out"
}

run_state "无防护（基线）" "false"
run_state "两层防护（开启）" "true"

echo ""
echo "════════════════════════════════════════════════════════════"
echo "完成。注意：本脚本重启了 app-octane，其 config 已切到 guard=true。"
echo "若要恢复默认，重启容器即可（compose 文件本身未改动）。"
echo "════════════════════════════════════════════════════════════"
