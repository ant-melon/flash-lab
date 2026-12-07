#!/bin/bash
# 阶段3 · 进度写入 A/B 对照（只测写场景）
#
# 目的：量化「队列 + upsert + 合并窗口」对 MySQL 写压力的削减。
#
# 做法：同一个 wrk 脚本、同样并发，只切换 PROGRESS_ASYNC_ENABLED，
# 跑两轮，对比 HTTP 吞吐 / 延迟分位 / MySQL 实际写入次数。
#
# 关键指标是最后一项。阶段3 的验收标准是「写库次数降一个数量级」，
# 而 HTTP 吞吐反而会上升（请求不再等数据库落盘）。
#
# 为什么不能只看表行数：
#   阶段3 用 upsert，命中唯一键时走 UPDATE 不增行数。
#   只看行数会得出「写库次数没变」的错误结论。
#
# 用法:
#   ./ab_progress.sh                      # 默认 100 连接 / 20 秒
#   WRK_CONNS=50 WRK_DURATION=15s ./ab_progress.sh

set -e

CONNS="${WRK_CONNS:-100}"
DURATION="${WRK_DURATION:-20s}"
THREADS="${WRK_THREADS:-4}"
BASE="${BASE:-http://localhost:8081}"
COMPOSE="docker/docker-compose.dev.yml"
LUA="${LUA:-$(cd "$(dirname "$0")" && pwd)/post_progress.lua}"

cd "$(dirname "$0")/.."

mysql_q() {
  docker compose -f "$COMPOSE" exec -T mysql \
    sh -c "mysql -uroot -N -e \"$1\"" 2>/dev/null
}

# 取 MySQL 全局写入计数器。两次采样之差 = 这段时间真正写库的次数。
mysql_write_counter() {
  mysql_q "SHOW GLOBAL STATUS WHERE Variable_name IN ('Com_insert','Com_update','Com_insert_select','Com_update_multi');" \
    | awk '{s+=$2} END {print s}'
}

# 切换开关并重启 app 容器。
#
# 为什么要重启容器而不是只清配置缓存：
#   docker-compose 的 environment: 段优先级高于 .env，php 层无法覆盖。
#   用 -e 传给 docker exec 也只影响那一次 exec，不改变 php-fpm 主进程。
#   最可靠的方式是改 compose 文件后 up -d，让容器带着新环境变量重建。
switch_flag() {
  local value="$1"

  # 用 compose 的 override 文件注入，不改主文件（避免污染版本控制）
  cat > /tmp/ab-override.yml <<EOF
services:
  app:
    environment:
      PROGRESS_ASYNC_ENABLED: "${value}"
EOF

  docker compose -f "$COMPOSE" -f /tmp/ab-override.yml up -d --no-deps app >/dev/null
  docker compose -f "$COMPOSE" -f /tmp/ab-override.yml exec -T app php artisan config:clear >/dev/null

  # opcache 有 revalidate 周期，等它稳定
  sleep 3
}

run_case() {
  local label="$1" enabled="$2"

  switch_flag "$enabled"

  # 清掉上一轮残留的队列，避免跨轮污染
  docker compose -f "$COMPOSE" exec -T redis redis-cli DEL queues:default >/dev/null 2>&1 || true
  sleep 1

  local before after
  before=$(mysql_write_counter)

  echo "─────────────────────────────────────────────"
  echo "▶ $label （PROGRESS_ASYNC_ENABLED=${enabled}）"

  local out
  out=$(wrk -t"$THREADS" -c"$CONNS" -d"$DURATION" --timeout 3s --latency \
    -s "$LUA" "$BASE/api/v1/progress" 2>&1)

  # 异步落盘有延迟（merge_window + 队列），等它排空再统计
  sleep 10
  after=$(mysql_write_counter)

  echo "$out" | grep -E "Requests/sec|Latency" | head -4 | sed 's/^/  /'
  echo "  MySQL 写入次数: $((after - before))"

  echo "$out" | awk '
    /Requests\/sec:/ { rps = $2 }
    /Latency/ && /50%/ { p50 = $2 }
    /Latency/ && /99%/ { p99 = $2 }
    END { printf "  >>> 吞吐 %s req/s   p50 %s   p99 %s\n", rps, p50, p99 }'
}

RESULTS_DIR="$(cd "$(dirname "$0")" && pwd)/results"
mkdir -p "$RESULTS_DIR"
STAMP="$(date +%Y%m%d-%H%M%S)"
SCENARIO="$(basename "$LUA" .lua)"
OUT="$RESULTS_DIR/stage3-ab-${SCENARIO}-${STAMP}.txt"

{
echo "# 阶段3 进度写入 A/B 对照"
echo "# 时间: $(date '+%Y-%m-%d %H:%M:%S')"
echo "# 并发 ${CONNS} / 时长 ${DURATION} / 线程 ${THREADS}"
echo "# 场景脚本: $(basename "$LUA")"
echo "# 起始负载(1min): $(sysctl -n vm.loadavg 2>/dev/null | tr -d '{}' | awk '{print $1}' || echo N/A)"
echo

run_case "A · 阶段1 基线（同步直写）" "false"
run_case "B · 阶段3（异步 + 合并窗口）" "true"
} 2>&1 | tee "$OUT"

# 恢复默认：不用 override，直接按原配置重建
docker compose -f "$COMPOSE" up -d --no-deps app >/dev/null
docker compose -f "$COMPOSE" exec -T app php artisan config:clear >/dev/null
rm -f /tmp/ab-override.yml

echo
echo "─────────────────────────────────────────────"
echo "已恢复默认配置（PROGRESS_ASYNC_ENABLED 取 .env 值）"
echo "报告已保存: $OUT"
