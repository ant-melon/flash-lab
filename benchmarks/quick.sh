#!/bin/bash
# 冒烟压测：5 秒快速验证服务是否活着、接口是否通
# 默认走 Docker wrk；WRK_MODE=local 可切回本机 wrk
#
# 注意：曾经因为 wrk-docker.sh 缺执行位 + grep 吞掉 stderr，导致这里「静默失败」
#      （只打印场景标题、零数据、退出码 1）。所以：
#      1) 开头加 set -o pipefail，管道里任一环节失败都算失败
#      2) 失败时把原始输出打出来，不再被 grep 藏掉
set -o pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
WRK_MODE="${WRK_MODE:-docker}"
FAIL=0

if [ "$WRK_MODE" = "docker" ]; then
  BASE="http://127.0.0.1:80"
  WRK="$SCRIPT_DIR/wrk-docker.sh"
  echo "=== 冒烟压测 (5秒/20连接) | Docker wrk ==="
else
  BASE="${1:-http://localhost:8081}"
  WRK="wrk"
  echo "=== 冒烟压测 (5秒/20连接) | 本机 wrk ==="
fi

for path in "/api/health" "/api/v1/courses" "/api/v1/courses/1" "/api/v1/ebooks/1"; do
  echo "--- $path ---"
  # 先完整捕获输出，再筛选；这样失败时能拿到原始信息
  OUT=$($WRK -t2 -c20 -d5s --timeout 2s "$BASE$path" 2>&1)
  RC=$?
  if echo "$OUT" | grep -qE "requests in|Transfer"; then
    echo "$OUT" | grep -E "requests in|Transfer|Socket errors|Non-2xx"
  else
    # 没匹配到正常输出 = 出错了，原样打印
    echo "$OUT"
  fi
  if [ $RC -ne 0 ]; then
    echo "  [失败] wrk 退出码 $RC"
    FAIL=1
  fi
done

if [ $FAIL -ne 0 ]; then
  echo "=== 冒烟压测存在失败项 ==="
  exit 1
fi
echo "=== 冒烟压测全部通过 ==="
