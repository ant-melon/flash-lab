#!/bin/bash
# ============================================================
# 阶段4 · FPM vs Octane 双轨对照压测
#
# ── 为什么单独写脚本而不是复用 run.sh ──
# run.sh 的口径是「走 Docker wrk + 共享 nginx 容器网络 + 127.0.0.1:80」，
# 这个设计的前提是「所有请求都经 nginx 到 php-fpm」。
# 但 Octane(FrankenPHP) 自己内置 Caddy 直接监听 HTTP，不经 nginx ——
# 如果硬套 run.sh，Octane 那一路要额外加一层 nginx 反代，
# 引入的代理开销会污染对照结果（P95 里混进了 nginx 的时间）。
#
# 所以本脚本改走【本机 wrk + 直连宿主机端口】：
#   8081 → app(php-fpm)，经 nginx 到 fastcgi
#   8082 → app-octane(FrankenPHP)，直连
#
# ⚠️ 这里有一个必须诚实交代的口径不对称：
#   FPM 那一路多了一跳 nginx，Octane 那一路直连。
#   严格说这不是纯粹的「运行时对照」，nginx 的转发开销会计入 FPM。
#   但这个不对称是【业务真实形态】的反映：生产里 FPM 必然在 nginx 后面，
#   Octane 则自带 HTTP 服务、通常不再套 nginx。
#   所以对照结果回答的是「两种部署形态谁更快」，
#   而不是「剥离一切网络因素后纯框架开销谁更快」。
#   报告里会明确这一点。
#
# 另外为了减小不对称，FPM 一路也不走 Docker wrk 的容器网络，
# 统一用本机 wrk 打 localhost —— 两路的网络路径都是
# 「本机 → Docker 端口映射 → 容器」，这个共同开销被抵消掉了。
#
# 用法：
#   ./stage4-ab-octane.sh              # 全场景对照（3 轮，取中位数）
#   ./stage4-ab-octane.sh --rounds=1    # 单轮（数据噪声大，仅参考）
#   ./stage4-ab-octane.sh --quick      # 缩短时长做冒烟
#
# ── 为什么默认跑 3 轮取中位数 ──
# 这台开发机同时跑着别的项目（实测 ant_im 的 kafka 常驻 200%+ CPU），
# 单轮数据会被邻居负载随机拉偏。中位数对离群值不敏感，
# 比平均值更能代表「这台机器在当前生态下的真实水平」。
# 报告里会同时给出三轮的原始值，让读者自己判断离散度。
# ============================================================
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
RESULTS_DIR="$SCRIPT_DIR/results"
mkdir -p "$RESULTS_DIR"

# 压测口径：与 D1 §4 固定口径一致（4 线程 / 100 连接 / 30 秒 / 3 秒超时）
THREADS=4
CONNS=100
DURATION="30s"
TIMEOUT="3s"
ROUNDS=3

# 解析参数
for arg in "$@"; do
  case "$arg" in
    --quick) DURATION="8s"; ROUNDS=1 ;;
    --rounds=*) ROUNDS="${arg#*=}" ;;
  esac
done

if [ "$DURATION" = "8s" ]; then
  echo "⚡ 冒烟模式：时长 ${DURATION} 单轮，数据不可用于验收"
  echo
elif [ "$ROUNDS" -gt 1 ]; then
  echo "📊 多轮模式：$ROUNDS 轮，取中位数"
  echo
fi

FPM_BASE="http://localhost:8081"
OCTANE_BASE="http://localhost:8082"
TAG="stage4-ab-$(date +%Y%m%d-%H%M%S)"

# ── 前置检查 ──
if ! command -v wrk >/dev/null 2>&1; then
  echo "❌ 本机未安装 wrk（brew install wrk）" >&2
  exit 1
fi

check_up() {
  local name="$1" url="$2"
  if ! curl -s -o /dev/null --max-time 5 "$url/up"; then
    echo "❌ $name 未就绪（$url/up 无响应）" >&2
    exit 1
  fi
}
check_up "php-fpm(8081)" "$FPM_BASE"
check_up "octane(8082)"  "$OCTANE_BASE"

# ── 记录环境信息，保证数据可追溯 ──
php_ver_fpm=$(curl -s --max-time 5 "$FPM_BASE/up" -o /dev/null -w '%{http_code}')
CPU=$(sysctl -n hw.ncpu 2>/dev/null || nproc)
LOAD=$(sysctl -n vm.loadavg 2>/dev/null | tr -d '{}' | awk '{print $1}')

echo "============================================================"
echo " 阶段4 对照压测：php-fpm vs Octane(FrankenPHP)"
echo " 时间      : $(date '+%Y-%m-%d %H:%M:%S')"
echo " 口径      : wrk ${THREADS} 线程 / ${CONNS} 连接 / ${DURATION} / 超时 ${TIMEOUT}"
echo " CPU 核数  : $CPU"
echo " 起始负载  : $LOAD"
echo " FPM       : $FPM_BASE  (php-fpm → nginx → fastcgi)"
echo " Octane    : $OCTANE_BASE  (FrankenPHP 内置 Caddy，直连)"
echo "============================================================"
echo

# 五个固定场景（与 D1 §4 一致，保证与历史报告可比）
#   格式：场景名|路径|wrk 额外参数
SCENARIOS=(
  "courses|/api/v1/courses|"
  "course_detail|/api/v1/courses/1|"
  "ebook_detail|/api/v1/ebooks/1|"
  "progress_post|/api/v1/progress|-s $SCRIPT_DIR/post_progress.lua"
  "progress_get|/api/v1/progress/1/1|"
)

# 汇总表用
RAW="$RESULTS_DIR/${TAG}-raw.tsv"
SUMMARY="$RESULTS_DIR/${TAG}-summary.txt"

# 每轮每目标每场景一行，全部保留原始值（便于事后看离散度）
: > "$RAW"

for round in $(seq 1 "$ROUNDS"); do
  echo "══════ 第 $round / $ROUNDS 轮 ══════"

  for target in fpm octane; do
    if [ "$target" = "fpm" ]; then BASE="$FPM_BASE"; else BASE="$OCTANE_BASE"; fi

    echo "───── 目标：$target ($BASE) ─────"

    for entry in "${SCENARIOS[@]}"; do
      IFS='|' read -r name path extra <<< "$entry"
      out="$RESULTS_DIR/${TAG}-r${round}-${target}-${name}.txt"

      echo -n "  $name ... "
      # shellcheck disable=SC2086
      wrk -t$THREADS -c$CONNS -d$DURATION --timeout $TIMEOUT --latency $extra "$BASE$path" > "$out" 2>&1

      # 提取 Requests/sec 与延迟分位
      rps=$(grep -E '^Requests/sec:' "$out" | awk '{print $2}')
      p50=$(grep -E '^[[:space:]]*50%' "$out" | awk '{print $2}')
      p99=$(grep -E '^[[:space:]]*99%' "$out" | awk '{print $2}')
      echo "RPS=$rps  P50=$p50  P99=$p99"

      printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$round" "$target" "$name" "${rps:-0}" "${p50:-0}" "${p99:-0}" >> "$RAW"
    done
    echo
  done
done

# ── 汇总：按 (target, scenario) 取中位数 ──
# 中位数用 awk 排序后取中间项；偶数个取中间两项平均。
# 延迟分位 P50/P99 带 ms 单位后缀，先剥掉再算，输出时补回。
{
  printf '%-8s %-16s %10s %10s %10s\n' "目标" "场景" "RPS中位" "P50中位" "P99中位"
  printf '%-8s %-16s %10s %10s %10s\n' "--------" "----------------" "----------" "----------" "----------"

  for target in fpm octane; do
    for entry in "${SCENARIOS[@]}"; do
      IFS='|' read -r name path extra <<< "$entry"

      med_rps=$(awk -F'\t' -v t="$target" -v s="$name" '$2==t && $3==s {print $4}' "$RAW" \
                | sort -n | awk '{a[NR]=$1} END{ if(NR==0){print 0} else if(NR%2){print a[(NR+1)/2]} else {print (a[NR/2]+a[NR/2+1])/2} }')
      med_p50=$(awk -F'\t' -v t="$target" -v s="$name" '$2==t && $3==s {gsub(/ms|s/,"",$5); print $5}' "$RAW" \
                | sort -n | awk '{a[NR]=$1} END{ if(NR==0){print 0} else if(NR%2){print a[(NR+1)/2]} else {print (a[NR/2]+a[NR/2+1])/2} }')
      med_p99=$(awk -F'\t' -v t="$target" -v s="$name" '$2==t && $3==s {gsub(/ms|s/,"",$6); print $6}' "$RAW" \
                | sort -n | awk '{a[NR]=$1} END{ if(NR==0){print 0} else if(NR%2){print a[(NR+1)/2]} else {print (a[NR/2]+a[NR/2+1])/2} }')

      printf '%-8s %-16s %10.1f %10.1f %10.1f\n' "$target" "$name" "$med_rps" "$med_p50" "$med_p99"
    done
  done
} | tee "$SUMMARY"

echo
echo "============================================================"
echo " 结果已保存："
echo "   中位数汇总 : $SUMMARY"
echo "   原始逐轮   : $RAW"
echo "   单场景详情 : $RESULTS_DIR/${TAG}-r*-*.txt"
echo "   $RESULTS_DIR/${TAG}-{fpm,octane}-*.txt"
echo "============================================================"
