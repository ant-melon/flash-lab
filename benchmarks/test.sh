#!/bin/bash
# 运行 PHPUnit（安全版）
#
# 为什么需要这个脚本，而不是直接 php artisan test 或 ./vendor/bin/phpunit：
#
#   事故背景（2026-12-07）：
#     docker/docker-compose.dev.yml 的 environment: 把 DB_CONNECTION=mysql
#     硬写进了容器环境变量。Docker 环境变量优先级高于 .env 与 .env.testing，
#     所以 phpunit.xml 里的 DB_CONNECTION=sqlite 完全不生效。
#     结果 RefreshDatabase 连上真实开发库执行 migrate:fresh，
#     把 6 张表、5 万条种子数据全部清空。
#
#   本脚本的做法：
#     在 docker compose exec 时用 -e 显式覆盖那几个决定连接的变量，
#     把执行环境强制拉到 sqlite::memory:。
#
#   为什么用 -e 而不是改 compose 文件：
#     开发容器需要 mysql，测试容器需要 sqlite，两者不能同时满足。
#     在调用点覆盖是最小侵入的做法，且意图明确。
#
# 用法：
#   ./benchmarks/test.sh                       # 跑全部
#   ./benchmarks/test.sh tests/Feature/ApiExceptionTest.php   # 跑单个文件
#   ./benchmarks/test.sh --filter=test_xxx     # 跑单个用例

set -euo pipefail

LAB_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
COMPOSE="$LAB_ROOT/docker/docker-compose.dev.yml"

# 测试用 APP_KEY：必须是固定值，否则每次运行会话/加密测试结果不可复现。
# 这个 key 只用于测试环境，不代表任何生产秘密，可以进版本库。
TEST_APP_KEY="base64:OVnDLkK+/GaVfvnR66dsmPAR5SlWbug+OTLL68FbUkc="

# 先清配置缓存：若 bootstrap/cache/config.php 存在，dotenv 与 -e 都会被它盖住。
if [ -f "$LAB_ROOT/src/bootstrap/cache/config.php" ]; then
  echo ">>> 检测到配置缓存，先清除（否则会连真实库）"
  docker compose -f "$COMPOSE" exec -T app php artisan config:clear >/dev/null
fi

echo ">>> 测试环境：sqlite::memory:"
echo ">>> 参数：${*:-（全部）}"

docker compose -f "$COMPOSE" exec -T \
  -e APP_ENV=testing \
  -e APP_KEY="$TEST_APP_KEY" \
  -e DB_CONNECTION=sqlite \
  -e DB_DATABASE=":memory:" \
  -e CACHE_STORE=array \
  -e SESSION_DRIVER=array \
  -e QUEUE_CONNECTION=sync \
  app ./vendor/bin/phpunit "$@"
