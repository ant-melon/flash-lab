#!/bin/bash
# 统一压测入口：四阶段使用完全相同的场景与参数，保证数据可比。
#
# 用法: ./run.sh <stage-tag> [base-url]
#   ./run.sh v1-foundation                    # 默认走 Docker wrk（推荐）
#   WRK_MODE=local ./run.sh v1-foundation     # 走本机 wrk
#
# 说明：
# - Docker 模式下目标地址自动改为 127.0.0.1:80（共享 nginx 容器网络），
#   此时第二个参数 base-url 只在 local 模式下生效。
# - local 模式下默认 http://localhost:8081。

set -e
STAGE="${1:-dev}"
WRK_MODE="${WRK_MODE:-docker}"

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
RESULTS_DIR="$SCRIPT_DIR/results"
mkdir -p "$RESULTS_DIR"
OUT="$RESULTS_DIR/${STAGE}-wrk.txt"

if [ "$WRK_MODE" = "docker" ]; then
  BASE="http://127.0.0.1:80"
  WRK="$SCRIPT_DIR/wrk-docker.sh"
  MODE_DESC="Docker wrk（共享 nginx 容器网络，127.0.0.1:80）"
else
  BASE="${2:-http://localhost:8081}"
  WRK="wrk"
  MODE_DESC="本机 wrk"
fi

echo "=== 压测阶段: $STAGE ==="
echo "运行方式: $MODE_DESC"
echo "目标: $BASE"
echo "输出: $OUT"
echo "参数: 4线程 / 100连接 / 30秒 / 超时3秒"
echo

{
  echo "# 压测报告: $STAGE"
  echo "# 时间: $(date '+%Y-%m-%d %H:%M:%S')"
  echo "# 运行方式: $MODE_DESC"
  echo "# 目标: $BASE"
  echo "# 参数: wrk -t4 -c100 -d30s --timeout 3s --latency"
  echo

  echo "## 1. 课程列表 GET /api/v1/courses"
  $WRK -t4 -c100 -d30s --timeout 3s --latency "$BASE/api/v1/courses"
  echo

  echo "## 2. 课程详情 GET /api/v1/courses/1"
  $WRK -t4 -c100 -d30s --timeout 3s --latency "$BASE/api/v1/courses/1"
  echo

  echo "## 3. 电子书详情 GET /api/v1/ebooks/1"
  $WRK -t4 -c100 -d30s --timeout 3s --latency "$BASE/api/v1/ebooks/1"
  echo

  echo "## 4. 进度上报 POST /api/v1/progress (写压力)"
  # wrk 4.x 的 -d 是 duration，POST body 必须通过 -s Lua 脚本注入
  $WRK -t4 -c100 -d30s --timeout 3s --latency \
    -s "$SCRIPT_DIR/post_progress.lua" \
    "$BASE/api/v1/progress"
  echo

  echo "## 5. 进度查询 GET /api/v1/progress/1/1"
  $WRK -t4 -c100 -d30s --timeout 3s --latency "$BASE/api/v1/progress/1/1"
} 2>&1 | tee "$OUT"

echo
echo "结果已保存: $OUT"
