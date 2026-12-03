#!/bin/bash
# 三组对照轮转压测（对抗宿主机负载漂移）
#
# 问题背景：本机宿主机 load 长期 10~18（其他进程占用），
# 单次顺序跑三组的话，先跑的组和后跑的组处在不同的环境状态下，
# 差异里混进了环境漂移，无法判断是索引/缓存的效果还是负载变化。
#
# 解法：交替轮转。按 A→B→C→A→B→C→A→B→C 的顺序跑，
# 环境漂移被三组均摊，每组取多轮中位数，差异就只剩配置本身。
#
# 用法：./rotate.sh [rounds]
#   默认 3 轮。每轮每组 5 场景 × 15s ≈ 75s，总约 12 分钟。

set -u
ROUNDS="${1:-3}"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
LAB="$(cd "$SCRIPT_DIR/.." && pwd)"
DC="docker compose -f $LAB/docker/docker-compose.dev.yml"
OUTDIR="$SCRIPT_DIR/results/rotate"
mkdir -p "$OUTDIR"

CONNS=10
DUR=15s

# ── 配置切换函数 ─────────────────────────────────────────

apply_v1() {
  # 无索引 + 无缓存
  $DC exec -T mysql mysql -uroot -D edu_lab < "$LAB/docker/migrations/stage2-indexes-rollback.sql" >/dev/null 2>&1
  set_cache false
}

apply_index() {
  # 有索引 + 无缓存
  $DC exec -T mysql mysql -uroot -D edu_lab < "$LAB/docker/migrations/stage2-indexes.sql" >/dev/null 2>&1
  set_cache false
}

apply_cache() {
  # 有索引 + 有缓存
  $DC exec -T mysql mysql -uroot -D edu_lab < "$LAB/docker/migrations/stage2-indexes.sql" >/dev/null 2>&1
  set_cache true
  # 清空课程详情缓存，保证每轮都从冷启动开始测
  $DC exec -T redis redis-cli --scan --pattern '*flash_lab:course:detail*' 2>/dev/null \
    | while read -r k; do [ -n "$k" ] && $DC exec -T redis redis-cli DEL "$k" >/dev/null 2>&1; done
}

set_cache() {
  local val=$1
  python3 - "$LAB/src/.env" "$val" <<'PY'
import sys
p, v = sys.argv[1], sys.argv[2]
lines = open(p).read().splitlines()
out, found = [], False
for ln in lines:
    if ln.startswith('COURSE_CACHE_ENABLED='):
        out.append(f'COURSE_CACHE_ENABLED={v}'); found = True
    else:
        out.append(ln)
if not found:
    out.append(f'COURSE_CACHE_ENABLED={v}')
open(p, 'w').write('\n'.join(out) + '\n')
PY
}

# ── 单组压测 ─────────────────────────────────────────────

run_suite() {
  local tag=$1
  local f="$OUTDIR/${tag}-r${ROUND}-c${CONNS}.txt"
  rm -f "$f"   # 覆盖式写入，避免脚本重跑时旧数据被追加
  {
    echo "# tag=$tag round=$ROUND conns=$CONNS dur=$DUR"
    echo "# load=$(sysctl -n vm.loadavg | tr -d '{}')"
    for spec in \
      "list:/api/v1/courses" \
      "detail:/api/v1/courses/1" \
      "ebook:/api/v1/ebooks/1" \
      "write:/api/v1/progress" \
      "query:/api/v1/progress/1/1"
    do
      name="${spec%%:*}"
      path="${spec#*:}"
      if [ "$name" = "write" ]; then
        res=$("$SCRIPT_DIR/wrk-docker.sh" -t2 -c"$CONNS" -d"$DUR" --latency \
              -s "$SCRIPT_DIR/post_progress.lua" "http://127.0.0.1:80$path" 2>&1)
      else
        res=$("$SCRIPT_DIR/wrk-docker.sh" -t2 -c"$CONNS" -d"$DUR" --latency \
              "http://127.0.0.1:80$path" 2>&1)
      fi
      rps=$(echo "$res" | awk '/^Requests\/sec:/{print $2}')
      p50=$(echo "$res" | awk '/^     50%/{print $2}')
      p99=$(echo "$res" | awk '/^     99%/{print $2}')
      err=$(echo "$res" | awk '/Socket errors/{print}')
      echo "$name rps=${rps:-0} p50=${p50:-NA} p99=${p99:-NA} ${err}"
    done
  } >> "$f"
}

echo "=== 三组对照轮转开始：$ROUNDS 轮 × C=$CONNS × $DUR ==="
echo "输出目录: $OUTDIR"
echo

for ROUND in $(seq 1 "$ROUNDS"); do
  echo "───── 第 $ROUND 轮 ─────"
  for cfg in v1 index cache; do
    case $cfg in
      v1)    apply_v1 ;;
      index) apply_index ;;
      cache) apply_cache ;;
    esac
    # 每组切换后预热，让 opcache 与连接池就绪
    for _ in 1 2 3 4 5; do curl -s -o /dev/null http://localhost:8081/api/v1/courses/1; done
    printf "  %-6s " "$cfg"
    run_suite "$cfg"
    tail -1 "$OUTDIR/${cfg}-r${ROUND}-c${CONNS}.txt" | sed 's/^/    query: /'
  done
done

echo
echo "=== 汇总（每组各指标中位数）==="
echo

python3 - "$OUTDIR" "$ROUNDS" "$CONNS" <<'PY'
import sys, os, statistics
d, rounds, conns = sys.argv[1], int(sys.argv[2]), sys.argv[3]
metrics = ['list', 'detail', 'ebook', 'write', 'query']

print(f"{'配置':<8}" + ''.join(f"{m + ' RPS':>13}" for m in metrics))
print('-' * (8 + 13 * len(metrics)))

# 同时统计「全部轮次」与「仅低负载轮次」两组，后者更可信。
# 本机宿主机负载 10~47 剧烈漂移，负载高的轮次会把 RPS 压低，
# 但只要三组用同一套筛选规则，比较仍然成立。
for label, thresh in [('全部', None), ('负载<20', 20.0)]:
    if thresh is not None:
        print()
        print(f"[{label}]")
        print(f"{'配置':<8}" + ''.join(f"{m + ' RPS':>13}" for m in metrics))
        print('-' * (8 + 13 * len(metrics)))
    for tag in ['v1', 'index', 'cache']:
        vals = {m: [] for m in metrics}
        for r in range(1, rounds + 1):
            f = os.path.join(d, f'{tag}-r{r}-c{conns}.txt')
            if not os.path.exists(f):
                continue
            load_val = None
            for ln in open(f):
                if ln.startswith('# load='):
                    try:
                        load_val = float(ln.split('=')[1].split()[0])
                    except (IndexError, ValueError):
                        pass
                parts = ln.split()
                if not parts or parts[0] not in vals:
                    continue
                if thresh is not None and load_val is not None and load_val > thresh:
                    continue
                for p in parts[1:]:
                    if p.startswith('rps='):
                        try:
                            vals[parts[0]].append(float(p[4:]))
                        except ValueError:
                            pass
        row = f"{tag:<8}"
        for m in metrics:
            v = vals[m]
            row += f"{statistics.median(v):>13.1f}" if v else f"{'NA':>13}"
        print(row)
print()
print("注：中位数取多轮，已抗环境漂移。RPS 越高越好。")
PY
