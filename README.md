# Edu Lab · PHP 高并发技术储备项目

基于 Laravel 12 的在线学习平台，用**四阶段演进 + 压测数据**把高并发技术从"名词清单"变成"可验证的实证"。

## 快速开始

```bash
cd docker
docker compose -f docker-compose.dev.yml up -d --build

# 等 MySQL healthy 后初始化数据（约 7.3 万行）
docker compose -f docker-compose.dev.yml exec app php artisan migrate:fresh --seed

# 验证
curl http://localhost:8081/api/health
```

## 接口

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/api/health` | 健康检查 |
| GET | `/api/v1/courses` | 课程列表（分页） |
| GET | `/api/v1/courses/{id}` | 课程详情 + 章节 |
| GET | `/api/v1/ebooks/{id}` | 电子书详情 |
| POST | `/api/v1/progress` | 进度上报（写压力） |
| GET | `/api/v1/progress/{userId}/{courseId}` | 进度查询（全表扫描） |

## 压测

```bash
cd benchmarks
./quick.sh                        # 冒烟：5 秒 × 4 接口
./run.sh v1-foundation            # 完整：30 秒 × 5 场景（约 3 分钟）
```

结果保存到 `benchmarks/results/<stage>-wrk.txt`。

wrk 为源码编译的官方 4.2.0 版（`/usr/local/bin/wrk`，支持 `--latency` 和 Lua 脚本）。

## 四阶段路线

| 阶段 | 状态 | 核心手段 | 标记 |
|---|---|---|---|
| 0 骨架 | ✅ | Docker + Laravel 12 + D1-D4 文档 | - |
| 1 地基版 | 🔄 进行中 | PHP-FPM + MySQL，故意留缺陷拿基线 | `v1-foundation` |
| 2 缓存+分发 | ⏳ | Redis 缓存 + 索引 + 签名 URL + CDN | `v2-cache` |
| 3 隔离+实时 | ⏳ | 队列聚合写 + Cache::lock + Reverb | `v3-isolation` |
| 4 常驻内存 | ⏳ | Octane + FrankenPHP + Pulse | `v4-octane` |

**当前是阶段 1**：所有业务表故意无索引、课程详情 N+1、进度心跳直写库、无缓存——这些都是**刻意保留的缺陷**，代码里有 `[阶段1缺陷]` 注释标注，后续逐阶段修复。

## 目录

```
docs/         D1 需求 / D2 架构 / D3 数据字典 / D4 API 文档
docker/       Dockerfile + compose.dev + nginx
src/          Laravel 12 项目
benchmarks/   run.sh / quick.sh / results/
```

## 关键决策

- **教育场景 ≠ 电商秒杀**：主战场是持续读 + 大文件分发 + 长连接互动，不是瞬时写洪峰；
- **运行时选 FrankenPHP**（阶段4）：I/O 密集但单请求下游少，协程收益有限，部署简单、状态泄漏风险低；
- **队列选 Redis**（必要时切 Streams）：Laravel 一等公民，零新增组件；
- **K8s 是条件项**：先用 CDN + 队列 + Reverb 解决尖峰，学习阶段用 kind 体验即可。
