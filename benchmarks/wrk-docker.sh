#!/bin/bash
# wrk 容器封装：用 Docker 里的 wrk 跑压测，完全不依赖本机 wrk。
#
# 设计要点：
# 1. 用 --network container:<nginx容器> 共享 nginx 的网络命名空间，
#    因此目标地址是 127.0.0.1:80（nginx 容器内部端口），零 NAT 开销，数据最纯净。
# 2. Lua 脚本目录挂载进容器，保证 POST 场景可用。
# 3. 参数透传：本脚本接受的参数与原生 wrk 完全一致。
#
# 用法（替代直接调用 wrk）：
#   ./wrk-docker.sh -t4 -c100 -d30s --timeout 3s --latency http://127.0.0.1/api/v1/courses
#   ./wrk-docker.sh -s /scripts/post_progress.lua -t4 -c100 -d30s http://127.0.0.1/api/v1/progress

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
WRK_IMAGE="${WRK_IMAGE:-skandyla/wrk:latest}"
NGINX_CONTAINER="${NGINX_CONTAINER:-docker-nginx-1}"

# 前置检查：目标 nginx 容器必须存在且运行中
if ! docker inspect -f '{{.State.Running}}' "$NGINX_CONTAINER" 2>/dev/null | grep -q true; then
  echo "错误：容器 $NGINX_CONTAINER 未运行，无法共享其网络。请先启动编排：" >&2
  echo "  cd $(dirname "$SCRIPT_DIR")/docker && docker compose -f docker-compose.dev.yml up -d" >&2
  exit 1
fi

# 参数预处理：把脚本路径替换为容器内路径（挂载在 /scripts）
ARGS=()
for a in "$@"; do
  if [[ "$a" == *.lua ]]; then
    ARGS+=("/scripts/$(basename "$a")")
  else
    ARGS+=("$a")
  fi
done

exec docker run --rm \
  --network "container:${NGINX_CONTAINER}" \
  -v "${SCRIPT_DIR}:/scripts:ro" \
  "$WRK_IMAGE" "${ARGS[@]}"
