#!/usr/bin/env bash
# ═══════════════════════════════════════════════════════════════════════
# Redis 高可用（主从 + Sentinel）故障转移验证
#
# 用法：
#   docker compose -f docker/docker-compose.dev.yml \
#                  -f docker/docker-compose.redis-ha.yml up -d
#   bash scripts/verify-redis-ha.sh
#
# 这条脚本要证明的不是「Sentinel 配置写对了」，而是一条完整的因果链：
#   1. 3 个 Sentinel 形成 quorum=2，1 主 2 从复制正常；
#   2. 应用通过 Sentinel 连接器写入探测数据，且数据已复制到 2 个从节点；
#   3. 硬性停掉主节点 → Sentinel 在 down-after-milliseconds 后选举新主；
#   4. 【不重启 app 容器】应用自动追随新主：故障前的数据读得到、
#      写操作成功、Cache::lock 的 Lua 脚本也正常；
#   5. 旧主回归后自动降级为新主的从节点，且补齐故障期间的新写入；
#   6. 停掉 1 个 Sentinel 时 ckquorum 仍 OK（证明法定人数冗余）。
#
# ⚠️ 脚本会 stop/start redis 容器并写若干 flash_lab:ha:* 探测 key，
#    只用于本地实验环境，退出前会清理自己写的 key。
# ═══════════════════════════════════════════════════════════════════════
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEV="$ROOT/docker/docker-compose.dev.yml"
HA="$ROOT/docker/docker-compose.redis-ha.yml"
COMPOSE=(docker compose -f "$DEV" -f "$HA")

TOKEN="ha-$(date +%s)-$$"
PROBE_KEY='flash_lab:ha:probe'
AFTER_KEY='flash_lab:ha:after_failover'
LOCK_KEY='flash_lab:ha:lock_probe'

step() { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
ok()   { printf '    \033[0;32m✓\033[0m %s\n' "$*"; }
fail() { printf '    \033[0;31m✗\033[0m %s\n' "$*" >&2; exit 1; }

cli() {
  "${COMPOSE[@]}" exec -T "$1" redis-cli "${@:2}"
}

sentinel() {
  cli redis-sentinel-1 -p 26379 sentinel "$@"
}

master_addr() {
  sentinel get-master-addr-by-name mymaster | paste -sd: -
}

wait_until() {
  local desc="$1" tries="$2"
  shift 2
  local i=1
  while (( i <= tries )); do
    if "$@" >/dev/null 2>&1; then
      ok "$desc"
      return 0
    fi
    sleep 1
    ((i++))
  done
  fail "超时：${desc}（等待 ${tries}s）"
}

# 当前主节点不一定是 redis 服务（故障转移后可能是某个 replica 被提升），
# 因此所有「主节点视角」的检查都按 Sentinel 给出的 IP:port 直连。
master_cli() {
  local addr="$1"
  shift
  cli redis-sentinel-1 -h "${addr%%:*}" -p "${addr##*:}" "$@"
}

run_id_of() {
  master_cli "$1" info server | tr -d '\r' | awk -F: '/^run_id:/ {print $2}'
}

slaves_of() {
  master_cli "$1" info replication | tr -d '\r' | awk -F: '/^connected_slaves:/ {print $2}'
}

role_of() {
  cli "$1" info replication | tr -d '\r' | awk -F: '/^role:/ {print $2}'
}

key_equals() {
  [[ "$(cli "$1" GET "$2" 2>/dev/null | tr -d '\r')" == "$3" ]]
}

# 根据 IP 反查当前主节点对应的 compose 服务名，避免硬编码 redis
service_of_addr() {
  local addr="$1"
  local ip="${addr%%:*}"
  local svc cid svc_ip
  for svc in redis redis-replica-1 redis-replica-2; do
    cid="$("${COMPOSE[@]}" ps -q "$svc" 2>/dev/null || true)"
    [[ -n "$cid" ]] || continue
    svc_ip="$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$cid")"
    if [[ "$svc_ip" == "$ip" ]]; then
      printf '%s' "$svc"
      return 0
    fi
  done
  fail "无法定位地址 ${addr} 对应的 compose 服务"
}

old_master_is_slave() {
  [[ "$(role_of "$OLD_MASTER_SERVICE")" == "slave" ]]
}

app_probe() {
  local phase="$1"
  "${COMPOSE[@]}" exec -T -e "PROBE_PHASE=$phase" -e "PROBE_TOKEN=$TOKEN" \
    -e "PROBE_KEY=$PROBE_KEY" -e "AFTER_KEY=$AFTER_KEY" -e "LOCK_KEY=$LOCK_KEY" \
    app php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$phase = getenv("PROBE_PHASE");
$token = getenv("PROBE_TOKEN");
$key   = getenv("PROBE_KEY");

$connector = new App\Redis\SentinelPhpRedisConnector;
$master = $connector->discoverMaster(config("database.redis.default"));
$conn = app("redis")->connection();
$raw = $conn->client();

echo "discovered_master={$master["host"]}:{$master["port"]}" . PHP_EOL;
echo "connected_host=" . $raw->getHost() . ":" . $raw->getPort() . PHP_EOL;
echo "key_prefix=" . config("database.redis.options.prefix") . PHP_EOL;

// 在全局命名空间里 Redis / Cache 必须写全限定名：
// 原生 phpredis 扩展已经占用了全局 \Redis 类，AliasLoader 无法覆盖它。
$R = \Illuminate\Support\Facades\Redis::class;
$C = \Illuminate\Support\Facades\Cache::class;

if ($phase === "before") {
    echo "set_result=" . ($R::setex($key, 300, $token) ? "OK" : "FAIL") . PHP_EOL;
    echo "probe_value=" . $R::get($key) . PHP_EOL;
} else {
    echo "probe_value=" . $R::get($key) . PHP_EOL;
    $after = getenv("AFTER_KEY");
    echo "set_after=" . ($R::setex($after, 300, $token) ? "OK" : "FAIL") . PHP_EOL;
    $lock = $C::store("redis")->lock(getenv("LOCK_KEY"), 10);
    $acquired = $lock->acquire();
    echo "lock_acquire=" . ($acquired ? "OK" : "FAIL") . PHP_EOL;
    if ($acquired) {
        $lock->release();
    }
    $C::store("redis")->put($after . ":cache", $token, 60);
    echo "cache_read=" . $C::store("redis")->get($after . ":cache") . PHP_EOL;
}
'
}

cleanup() {
  "${COMPOSE[@]}" exec -T app php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (["flash_lab:ha:probe", "flash_lab:ha:after_failover", "flash_lab:ha:after_failover:cache", "flash_lab:ha:lock_probe"] as $k) {
    try {
        \Illuminate\Support\Facades\Redis::del($k);
        \Illuminate\Support\Facades\Cache::store("redis")->forget($k);
    } catch (Throwable) {}
}
' >/dev/null 2>&1 || true
}
trap cleanup EXIT

# ─────────────────────────────────────────────────────────────────────
step '1. 拓扑基线：1 主 2 从 + 3 Sentinel（quorum=2）'
BEFORE_ADDR="$(master_addr)"
BEFORE_RUN_ID="$(run_id_of "$BEFORE_ADDR")"
ok "Sentinel 当前主节点：${BEFORE_ADDR}（run_id=${BEFORE_RUN_ID:0:8}…）"

SLAVES="$(slaves_of "$BEFORE_ADDR")"
[[ "$SLAVES" == "2" ]] || fail "期望 2 个在线从节点，实际 $SLAVES"
OTHER_SENTINELS="$(sentinel master mymaster | tr -d '\r' | awk '/^num-other-sentinels$/ {getline; print}')"
[[ "$OTHER_SENTINELS" == "2" ]] || fail "期望每个 Sentinel 发现 2 个同伴，实际 ${OTHER_SENTINELS}"
QUORUM="$(sentinel master mymaster | tr -d '\r' | awk '/^quorum$/ {getline; print}')"
[[ "$QUORUM" == "2" ]] || fail "期望 quorum=2，实际 $QUORUM"
ok "connected_slaves=2, num-other-sentinels=2, quorum=2"

step '2. 应用侧（Sentinel 连接器）写入，并等待复制到两个从节点'
BEFORE_PROBE="$(app_probe before)"
echo "$BEFORE_PROBE" | sed 's/^/    /'
echo "$BEFORE_PROBE" | grep -q 'set_result=OK' || fail '应用侧写入失败'
echo "$BEFORE_PROBE" | grep -q "probe_value=$TOKEN" || fail '应用侧读回值不符'

# Laravel 在 phpredis 层加了 options.prefix（edu-lab-database-），
# 用 redis-cli 直连从节点核验时必须带上同一层前缀。
PREFIX="$(printf '%s\n' "$BEFORE_PROBE" | awk -F= '/^key_prefix=/ {print $2}')"
[[ -n "$PREFIX" ]] || fail '读取 Redis key 前缀失败'

for replica in redis-replica-1 redis-replica-2; do
  wait_until "从节点 $replica 已同步探测数据" 15 key_equals "$replica" "${PREFIX}${PROBE_KEY}" "$TOKEN"
done

# ─────────────────────────────────────────────────────────────────────
step '3. 制造主节点故障：停止当前主节点所在容器'
OLD_MASTER_SERVICE="$(service_of_addr "$BEFORE_ADDR")"
"${COMPOSE[@]}" stop "$OLD_MASTER_SERVICE" >/dev/null 2>&1
ok "已停止原主节点容器 ${OLD_MASTER_SERVICE}（原地址 ${BEFORE_ADDR}）"

step '4. 等待 Sentinel 完成 ODOWN → SDOWN → 选举新主'
NEW_ADDR=""
for ((i=1; i<=30; i++)); do
  CANDIDATE="$(master_addr || true)"
  if [[ -n "$CANDIDATE" && "$CANDIDATE" != "$BEFORE_ADDR" ]]; then
    NEW_IP="${CANDIDATE%%:*}"
    NEW_PORT="${CANDIDATE##*:}"
    # 直接连新主 IP 验证其 role:master（Sentinel 容器自带 redis-cli）
    ROLE="$(cli redis-sentinel-1 -h "$NEW_IP" -p "$NEW_PORT" info replication 2>/dev/null | tr -d '\r' | awk -F: '/^role:/ {print $2}' || true)"
    if [[ "$ROLE" == "master" ]]; then
      NEW_ADDR="$CANDIDATE"
      break
    fi
  fi
  sleep 1
done
[[ -n "$NEW_ADDR" ]] || fail '30s 内没有选出可用新主'
ok "新主已选举：${NEW_ADDR}（切换耗时约 ${i}s）"

step '5. 【关键】不重启 app 容器，验证应用自动追随新主'
AFTER_PROBE="$(app_probe after)"
echo "$AFTER_PROBE" | sed 's/^/    /'
echo "$AFTER_PROBE" | grep -q "discovered_master=$NEW_ADDR" || fail '应用侧未通过 Sentinel 发现新主'
echo "$AFTER_PROBE" | grep -q "connected_host=$NEW_ADDR" || fail '应用侧 TCP 仍连在旧主'
echo "$AFTER_PROBE" | grep -q "probe_value=$TOKEN" || fail '故障转移后数据丢失'
echo "$AFTER_PROBE" | grep -q 'set_after=OK' || fail '故障转移后无法写入新主'
echo "$AFTER_PROBE" | grep -q 'lock_acquire=OK' || fail '故障转移后 Cache::lock 失效'
echo "$AFTER_PROBE" | grep -q "cache_read=$TOKEN" || fail '故障转移后缓存读写异常'
ok '数据未丢、写入恢复、Cache::lock(Lua) 与 Redis Cache 均正常'

step '6. 旧主回归：应被 Sentinel 降级为新主的从节点'
"${COMPOSE[@]}" start "$OLD_MASTER_SERVICE" >/dev/null 2>&1
wait_until '旧主已从 master 降级为 slave' 25 old_master_is_slave
wait_until '旧主从新主追平故障期间的新写入' 25 key_equals "$OLD_MASTER_SERVICE" "${PREFIX}${AFTER_KEY}" "$TOKEN"
ok '旧主已降级并补齐切换后的数据，拓扑恢复 1 主 2 从'

step '7. 法定人数因果验证：2/3 可切换，1/3 拒绝切换'
"${COMPOSE[@]}" stop redis-sentinel-3 >/dev/null 2>&1
sleep 6   # 等 Sentinel 彼此判定 SDOWN，避免读到过期视图
QUORUM_OK="$(sentinel ckquorum mymaster 2>&1 | tr '\n' ' ')"
echo "    2/3 在线 → $QUORUM_OK"
echo "$QUORUM_OK" | grep -q 'OK 2 usable Sentinels' || fail '剩余 2 个 Sentinel 未达成法定人数'

"${COMPOSE[@]}" stop redis-sentinel-2 >/dev/null 2>&1
sleep 6
QUORUM_NO="$(sentinel ckquorum mymaster 2>&1 | tr '\n' ' ')"
echo "    1/3 在线 → $QUORUM_NO"
echo "$QUORUM_NO" | grep -q 'NOQUORUM 1 usable Sentinels' || fail '仅剩 1 个 Sentinel 时竟允许切换（脑裂风险）'

"${COMPOSE[@]}" start redis-sentinel-2 redis-sentinel-3 >/dev/null 2>&1
ok 'quorum=2 生效：容忍 1 个 Sentinel 故障，2 个故障时拒绝自动故障转移'

printf '\n\033[1;32m=== Redis HA 故障转移验证全部通过 ===\n\033[0m'
