#!/bin/bash
# 冒烟压测：5 秒快速验证服务是否活着、接口是否通
BASE="${1:-http://localhost:8081}"
echo "=== 冒烟压测 (5秒/20连接) ==="
for path in "/api/health" "/api/v1/courses" "/api/v1/courses/1" "/api/v1/ebooks/1"; do
  echo "--- $path ---"
  wrk -t2 -c20 -d5s --timeout 2s "$BASE$path" 2>&1 | grep -E "requests in|Transfer|Socket errors|Non-2xx"
done
