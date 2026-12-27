#!/bin/sh
# Redis Sentinel 容器启动脚本
#
# 为什么不在仓库里放 3 份 sentinel.conf 直接挂载：
#   Sentinel 在运行过程中会【原地重写自己的配置文件】（记录发现的从节点、
#   其他 Sentinel、以及故障转移后的新主地址）。若挂载仓库里的只读文件会
#   报错；若挂载可写文件则每次实验都会弄脏 git 工作区，3 个实例还会互相覆盖。
#   因此每个容器启动时从环境变量生成一份独立的 /tmp/sentinel.conf，
#   容器销毁即消失，仓库保持干净。
set -eu

PORT="${SENTINEL_PORT:-26379}"
MASTER_NAME="${SENTINEL_MASTER_NAME:-mymaster}"
MASTER_HOST="${SENTINEL_MASTER_HOST:-redis-master}"
MASTER_PORT="${SENTINEL_MASTER_PORT:-6379}"
QUORUM="${SENTINEL_QUORUM:-2}"
DOWN_AFTER_MS="${SENTINEL_DOWN_AFTER_MS:-5000}"
FAILOVER_TIMEOUT="${SENTINEL_FAILOVER_TIMEOUT:-10000}"

CONF=/tmp/sentinel.conf
cat > "$CONF" <<EOF
port $PORT
bind 0.0.0.0
dir /tmp

# quorum=2：3 个 Sentinel 中至少 2 个认为主节点客观下线（ODOWN）才发起选举。
# 这是「避免单点误判导致脑裂」的第一道门槛。
sentinel monitor $MASTER_NAME $MASTER_HOST $MASTER_PORT $QUORUM

# 主观下线（SDOWN）判定时间。5s 兼顾故障发现速度与网络抖动容忍度。
sentinel down-after-milliseconds $MASTER_NAME $DOWN_AFTER_MS

# 故障转移超时：若本 Sentinel 在 10s 内没能完成选举，稍后重试。
sentinel failover-timeout $MASTER_NAME $FAILOVER_TIMEOUT

# 切换后同时向新主发起同步的从节点数。设为 1 避免多个从节点同时全量
# 同步把新主打满（尤其 AOF/RDB 恢复期间）。
sentinel parallel-syncs $MASTER_NAME 1

# Docker 容器 IP 会随重建变化，必须让 Sentinel 动态解析主机名；
# 但不开 announce-hostnames —— 客户端需要拿到「新主的 IP」而不是
# 永远指向旧主容器的 redis-master 别名。
sentinel resolve-hostnames yes
sentinel deny-scripts-reconfig yes
EOF

if [ -n "${SENTINEL_MASTER_PASSWORD:-}" ]; then
    printf 'sentinel auth-pass %s %s\n' "$MASTER_NAME" "$SENTINEL_MASTER_PASSWORD" >> "$CONF"
fi

exec redis-server "$CONF" --sentinel
