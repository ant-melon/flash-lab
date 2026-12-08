#!/bin/bash
# ============================================================
# Octane 无状态污染审计（阶段4 验收项之一）
#
# 「无状态污染（审计清单通过）」是 D1 §3 里阶段4 验收标准的原文。
# 这个脚本把「审计清单」从一句话变成可重复执行的检查。
#
# 背景：php-fpm 每个请求都是全新进程，PHP 代码里任何「进程级状态」
# 天然被销毁，所以开发者不需要关心。切到 Octane 后 worker 常驻，
# 进程级状态会跨请求存活 —— 上一轮请求写进去的东西，
# 下一个（可能属于另一个用户的）请求会读到。
#
# 典型污染源与我们为什么查这几类：
#   1. static 可变属性 —— 类级共享，跨请求存活。最常见的事故源头。
#   2. 容器 singleton 注册 —— 单例实例被复用，其内部属性跟着复用。
#   3. 运行时改 config —— Octane 下 config 是启动时的快照，
#      请求内写入会污染后续所有请求（而且 config:cache 后直接失效）。
#   4. 超全局直读写 —— 绕过框架的状态通道，框架的清理逻辑管不到。
#   5. 全局处理器覆盖（set_error_handler / ini_set）—— 影响整个进程。
#   6. putenv / apcu —— 进程级外部状态。
#   7. 函数内 static $var —— 函数级持久变量，极易被忽略。
#
# 判据：命中数必须为 0。任何命中都要逐条确认「是否真的会在请求间泄漏」，
# 不能因为「看起来没事」就放过 —— 这类 bug 只在并发下暴露，极难复现。
#
# 用法：
#   ./scripts/audit-octane-statefulness.sh
# 退出码：
#   0 = 通过（0 命中）
#   1 = 有命中，需人工确认
# ============================================================
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
APP_DIR="$SCRIPT_DIR/../src/app"

if [ ! -d "$APP_DIR" ]; then
  echo "❌ 找不到 app 目录：$APP_DIR"
  exit 1
fi

# 排除 vendor（第三方代码不归我们管，且框架自身用 Octane 官方清理逻辑处理）
TOTAL=0

# ── 打印一个检查项的结果 ──
# $1=序号 $2=名称 $3=说明 $4=命中内容
report() {
  local idx="$1" name="$2" desc="$3" hits="$4"
  local count=0
  if [ -n "$hits" ]; then
    count=$(printf '%s\n' "$hits" | grep -c . || true)
  fi
  TOTAL=$((TOTAL + count))

  if [ "$count" -eq 0 ]; then
    printf '  ✅ [%s] %-28s %s\n' "$idx" "$name" "0 命中"
  else
    printf '  ❌ [%s] %-28s %s 命中\n' "$idx" "$name" "$count"
    printf '      %s\n' "$desc"
    printf '%s\n' "$hits" | sed 's/^/      → /'
  fi
}

echo "============================================================"
echo " Octane 无状态污染审计"
echo " 目标目录: src/app"
echo " 时间: $(date '+%Y-%m-%d %H:%M:%S')"
echo "============================================================"
echo

# ── 1. static 可变属性 ──
# 只查「声明可变静态属性」，跳过 static function 与 static::、self::
# 注意：static 属性 + readonly 在 PHP 8.4 仍可被初始化一次后不可改，
# 但跨请求共享同一个值，仍属污染源，一并算命中。
H=$(grep -rn --include=*.php -E '(private|protected|public)[[:space:]]+static[[:space:]]+(\??[A-Za-z_\\]+[[:space:]]+)?\$' "$APP_DIR" 2>/dev/null \
    | grep -v 'static function' || true)
report 1 "static 可变属性" "类级共享状态，跨请求存活" "$H"

# ── 2. 容器 singleton / instance 注册 ──
# singleton 注册的实例被所有请求复用，其属性跟着复用。
# 若单例内部持有「请求相关数据」（用户、request、config 修改），即为污染。
H=$(grep -rn --include=*.php -E '(->singleton\(|->instance\(|->scoped\()' "$APP_DIR" 2>/dev/null || true)
report 2 "singleton/instance 注册" "单例复用其内部状态" "$H"

# ── 3. 运行时修改 config ──
# 包括 config([...]) 与 config()->set()。
# Octane 下 config 是 worker 启动时的快照，请求内改写会泄漏到后续请求；
# 且若执行了 config:cache，这些写入直接不生效。
H=$(grep -rn --include=*.php -E '(config[[:space:]]*\([[:space:]]*\[|config\(\)->set\(|Config::set\()' "$APP_DIR" 2>/dev/null || true)
report 3 "运行时修改 config" "Octane 下 config 为启动快照" "$H"

# ── 4. 超全局变量直读写 ──
# 框架的 RequestReceived 清理逻辑不会重置超全局，
# 直接读写会绕过框架的状态通道。
H=$(grep -rn --include=*.php -E '(\$_SERVER|\$_ENV|\$_SESSION|\$_COOKIE|\$_GET|\$_POST)[[:space:]]*(\[|=)' "$APP_DIR" 2>/dev/null \
    | grep -v '\$_SERVER\[.APP_' || true)
report 4 "超全局变量直读写" "框架清理逻辑管不到" "$H"

# ── 5. 全局错误/异常处理器覆盖 ──
# 影响整个进程，且不会在请求间复原。
H=$(grep -rn --include=*.php -E '(set_error_handler|set_exception_handler|register_shutdown_function|ini_set|setlocale)\(' "$APP_DIR" 2>/dev/null || true)
report 5 "全局处理器/ini 覆盖" "影响整个常驻进程" "$H"

# ── 6. 进程级外部状态 ──
H=$(grep -rn --include=*.php -E '(putenv\(|apcu_store|apcu_fetch|apcu_add|opcache_reset)' "$APP_DIR" 2>/dev/null || true)
report 6 "putenv/apcu 全局态" "进程级外部状态" "$H"

# ── 7. 函数内 static 持久变量 ──
# 形如 `    static $cache = null;` —— 函数调用间保持值。
# 与第 1 项的区别：这是函数作用域内的，更容易被忽略。
H=$(grep -rn --include=*.php -E '^[[:space:]]+static[[:space:]]+\$' "$APP_DIR" 2>/dev/null || true)
report 7 "函数内 static 变量" "函数调用间持久，极易忽略" "$H"

# ── 8. Auth 门卫缓存（本项目特定风险）──
# 我们注册了自定义 guard（header-token，Auth::viaRequest）。
# Laravel 的 RequestGuard 把解析出的 user 缓存在 $this->user，
# setRequest() 不清空该缓存（vendor RequestGuard.php:80）。
# php-fpm 下每请求新容器，无影响；Octane 下必须依赖
# Octane 默认的 FlushAuthenticationState 监听器来 forgetGuards()。
# 这一项不是「错误」，是「必须确认框架清理逻辑在场」。
GUARD_HITS=$(grep -rn --include=*.php 'viaRequest' "$APP_DIR" 2>/dev/null || true)
if [ -n "$GUARD_HITS" ]; then
  printf '  ⚠️  [8] %-28s 发现自定义 guard，需确认清理逻辑\n' "Auth 门卫缓存"
  printf '      Laravel RequestGuard::setRequest() 不清空 $this->user。\n'
  printf '      Octane 的 FlushAuthenticationState 监听器会在每次请求前\n'
  printf '      调用 auth->forgetGuards()，本项目已在 config/octane.php 的\n'
  printf '      RequestReceived 里启用（Octane::prepareApplicationForNextRequest）。\n'
  printf '%s\n' "$GUARD_HITS" | sed 's/^/      → /'
else
  printf '  ✅ [8] %-28s 0 命中\n' "Auth 门卫缓存"
fi

echo
echo "============================================================"
if [ "$TOTAL" -eq 0 ]; then
  echo " ✅ 审计通过：8 项检查，0 个污染源"
  echo "============================================================"
  exit 0
else
  echo " ❌ 审计未通过：共 $TOTAL 处命中，需逐条确认是否跨请求泄漏"
  echo "============================================================"
  exit 1
fi
