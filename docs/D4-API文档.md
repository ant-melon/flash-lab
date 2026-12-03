# D4 · API 文档

Base URL：`http://localhost:8081`

所有响应为 JSON。阶段1 无认证（技术储备项目，聚焦压测）。

## GET /api/health

健康检查。

```json
{ "status": "ok", "stage": 1 }
```

## GET /api/v1/courses

课程列表，分页。

| 参数 | 类型 | 默认 | 说明 |
|---|---|---|---|
| status | int | - | 按状态过滤 |
| per_page | int | 20 | 每页条数，上限 100 |

```json
{
  "data": [{ "id": 1, "title": "课程1：高并发架构", "slug": "course-1", "price": "99.00", "status": 1, "...": "..." }],
  "meta": { "current_page": 1, "total": 200, "per_page": 20 }
}
```

## GET /api/v1/courses/{id}

课程详情 + 章节列表。

> `[阶段1缺陷]` N+1 查询：章节单独查，无预加载、无缓存。

```json
{
  "data": {
    "id": 1, "title": "...",
    "chapters": [
      { "id": 1, "course_id": 1, "title": "第1章", "sort_order": 1, "is_free": true, "...": "..." }
    ]
  }
}
```

## GET /api/v1/ebooks/{id}

电子书元数据。

> `[阶段1缺陷]` `download_url` 直接返回本地路径，阶段2 改签名 URL + CDN。

```json
{
  "data": {
    "id": 1, "title": "电子书1：PHP 高并发实战",
    "file_key": "ebooks/1.pdf", "file_size": 4194304, "page_count": 203,
    "download_url": "/storage/ebooks/1.pdf"
  }
}
```

## POST /api/v1/progress

进度上报（心跳）。

> `[阶段1缺陷]` 每次请求一条 INSERT 直写库，无节流、无队列、无唯一约束。

| 字段 | 类型 | 校验 | 说明 |
|---|---|---|---|
| user_id | int | required,min:1 | 学员 ID |
| course_id | int | required,min:1 | 课程 ID |
| chapter_id | int | nullable | 章节 ID |
| progress_percent | int | required,0-100 | 进度 |
| last_position | int | required,min:0 | 视频秒数/页码 |

请求示例：
```bash
curl -X POST http://localhost:8081/api/v1/progress \
  -H 'Content-Type: application/json' \
  -d '{"user_id":1,"course_id":1,"chapter_id":1,"progress_percent":42,"last_position":1234}'
```

响应 `201`：
```json
{ "data": { "id": 50001, "user_id": 1, "...": "...", "created_at": "..." } }
```

## GET /api/v1/progress/{userId}/{courseId}

查询某学员某课程的全部进度记录。

> `[阶段1缺陷]` 无索引全表扫描，且返回所有重复历史记录（无 upsert）。

```json
{ "data": [{ "id": 123, "progress_percent": 42, "last_position": 1234, "...": "..." }] }
```
