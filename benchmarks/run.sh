#!/bin/bash
# 统一压测入口：四阶段使用完全相同的场景与参数，保证数据可比。
#
# 用法: ./run.sh <stage-tag> [base-url]
#   ./run.sh v1-foundation                    # 默认走 Docker wrk（推荐）
#   WRK_MODE=local ./run.sh v1-foundation     # 走本机 wrk
#
# 可用环境变量覆盖（不改默认值，保证历史数据基准不变）：
#   WRK_THREADS=4      线程数
#   WRK_CONNS=100      并发连接数
#   WRK_DURATION=30s   每场景时长
#   WRK_TIMEOUT=3s     单请求超时
#
#   例：低负载对照测试（避开机器饱和）
#     WRK_CONNS=30 ./run.sh v2-cache-c30
#
# 说明：
# - Docker 模式下目标地址自动改为 127.0.0.1:80（共享 nginx 容器网络），
#   此时第二个参数 base-url 只在 local 模式下生效。
# - local 模式下默认 http://localhost:8081。
# - 输出文件名会带上非默认参数后缀，避免覆盖基准数据。

set -e
STAGE="${1:-dev}"
WRK_MODE="${WRK_MODE:-docker}"

THREADS="${WRK_THREADS:-4}"
CONNS="${WRK_CONNS:-100}"
DURATION="${WRK_DURATION:-30s}"
TIMEOUT="${WRK_TIMEOUT:-3s}"

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
RESULTS_DIR="$SCRIPT_DIR/results"
mkdir -p "$RESULTS_DIR"

# 非默认参数时在文件名加后缀，防止误覆盖基准数据
SUFFIX=""
[ "$THREADS" != "4" ]    && SUFFIX="${SUFFIX}-t${THREADS}"
[ "$CONNS" != "100" ]    && SUFFIX="${SUFFIX}-c${CONNS}"
[ "$DURATION" != "30s" ] && SUFFIX="${SUFFIX}-d${DURATION//s/}"
[ "$TIMEOUT" != "3s" ]   && SUFFIX="${SUFFIX}-to${TIMEOUT//s/}"

OUT="$RESULTS_DIR/${STAGE}${SUFFIX}-wrk.txt"
PARAMS="wrk -t${THREADS} -c${CONNS} -d${DURATION} --timeout ${TIMEOUT} --latency"

if [ "$WRK_MODE" = "docker" ]; then
  BASE="http://127.0.0.1:80"
  WRK="$SCRIPT_DIR/wrk-docker.sh"
  MODE_DESC="Docker wrk（共享 nginx 容器网络，127.0.0.1:80）"
else
  BASE="${2:-http://localhost:8081}"
  WRK="wrk"
  MODE_DESC="本机 wrk"
fi

# 记录压测开始时的系统负载，作为数据可信度的参考
LOAD_START="$(sysctl -n vm.loadavg 2>/dev/null | tr -d '{}' | awk '{print $1}' || echo 'N/A')"

echo "=== 压测阶段: $STAGE ==="
echo "运行方式: $MODE_DESC"
echo "目标: $BASE"
echo "输出: $OUT"
echo "参数: ${THREADS}线程 / ${CONNS}连接 / ${DURATION} / 超时${TIMEOUT}"
echo "起始负载: ${LOAD_START}"
echo

{
  echo "# 压测报告: $STAGE"
  echo "# 时间: $(date '+%Y-%m-%d %H:%M:%S')"
  echo "# 运行方式: $MODE_DESC"
  echo "# 目标: $BASE"
  echo "# 参数: ${PARAMS}"
  echo "# 起始负载(1min): ${LOAD_START}"
  echo

  echo "## 1. 课程列表 GET /api/v1/courses"
  $WRK -t"$THREADS" -c"$CONNS" -d"$DURATION" --timeout "$TIMEOUT" --latency "$BASE/api/v1/courses"
  echo

  echo "## 2. 课程详情 GET /api/v1/courses/1"
  $WRK -t"$THREADS" -c"$CONNS" -d"$DURATION" --timeout "$TIMEOUT" --latency "$BASE/api/v1/courses/1"
  echo

  echo "## 3. 电子书详情 GET /api/v1/ebooks/1"
  $WRK -t"$THREADS" -c"$CONNS" -d"$DURATION" --timeout "$TIMEOUT" --latency "$BASE/api/v1/ebooks/1"
  echo

  echo "## 4. 进度上报 POST /api/v1/progress (写压力)"
  # wrk 4.x 的 -d 是 duration，POST body 必须通过 -s Lua 脚本注入
  $WRK -t"$THREADS" -c"$CONNS" -d"$DURATION" --timeout "$TIMEOUT" --latency \
    -s "$SCRIPT_DIR/post_progress.lua" \
    "$BASE/api/v1/progress"
  echo

  echo "## 5. 进度查询 GET /api/v1/progress/1/1"
  $WRK -t"$THREADS" -c"$CONNS" -d"$DURATION" --timeout "$TIMEOUT" --latency "$BASE/api/v1/progress/1/1"
} 2>&1 | tee "$OUT"

echo
echo "结果已保存: $OUT"
echo "结束负载(1min): $(sysctl -n vm.loadavg 2>/dev/null | tr -d '{}' | awk '{print $1}' || echo 'N/A')"
