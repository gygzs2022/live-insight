# REST API 与 AI 接入说明（v1）

所有接口前缀 `/api/v1`，返回 `application/json; charset=utf-8`，结构统一为 `{"ok": true, ...}` / `{"ok": false, "error": "..."}`。时间一律 `Y-m-d H:i:s`（服务器时区），金额单位为元。

- `docs/INTERFACES.md`：内部服务层契约（采集/分析/AI 的 PHP 类签名）——扩展代码看它。
- 本文件：**对外 HTTP 接口**——给外部系统、脚本、AI Agent 看它。

---

## 1. 鉴权

`/api/v1/health` 公开；其余接口需要 Bearer 令牌：

```http
Authorization: Bearer lk_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

令牌在「系统设置 → API 令牌」创建，明文 **只显示一次**，库里只存 sha256。令牌带 scope：

| scope | 允许的接口 |
|---|---|
| `read` | GET 类：`sessions`、`sessions/{id}`、`metrics`、`context`、`analysis` |
| `write` | `POST /ingest`、`POST /alerts/{id}/ack` |
| `ai` | `POST /sessions/{id}/summary`、`POST /sessions/{id}/chat` |

创建时按需勾选，一个令牌可同时具备多个 scope。

错误码：

| code | 含义 |
|---|---|
| 400 | 请求体格式错误（如 `POST /ingest` 不是 JSON） |
| 401 | 缺少/无效令牌（`未授权：请提供 Bearer 令牌…`） |
| 403 | 令牌 scope 不足 |
| 404 | 场次/告警不存在 |
| 422 | 业务校验失败（如载荷字段不合法、`question` 为空） |
| 500 | 服务端异常（AI 调用失败会回退离线结果，不会 500） |
| 503 | `health` 数据库不可用 |

---

## 2. 健康检查（公开）

```http
GET /api/v1/health
```

```json
{
  "ok": true, "service": "live-insight", "version": "1.0.0", "api": "v1",
  "time": "2026-11-15T20:10:00+08:00", "db": "up", "sessions": 12,
  "auth": "Bearer token (see /settings → API 令牌)"
}
```

---

## 3. 场次列表

```http
GET /api/v1/sessions?platform=douyin&room_id=7&from=2026-11-01&to=2026-11-30&limit=20&offset=0
```

| 参数 | 说明 |
|---|---|
| `platform` | `douyin` / `kuaishou` / 空=全部 |
| `room_id` | `live_room.id`（不是平台房间号） |
| `from` / `to` | 按 `started_at` 过滤，`YYYY-MM-DD` |
| `limit` / `offset` | 默认 20 / 0，`limit` 上限 200 |

```json
{
  "ok": true, "total": 12, "limit": 20, "offset": 0,
  "data": [{
    "id": 4, "session_no": 3, "title": "双十一当天·主推套装",
    "platform": "douyin", "room_name": "示例美妆旗舰店", "anchor_name": "主播A",
    "started_at": "2026-11-11 19:00:00", "ended_at": "2026-11-11 21:30:00",
    "duration_sec": 9000, "uv": 48210, "peak_online": 12840, "avg_online": 7680,
    "avg_stay_sec": 412, "gmv": 1284310.55, "order_count": 4821,
    "conversion_rate": 0.1, "click_rate": 0.28, "quality_score": 92
  }]
}
```

---

## 4. 单场详情

```http
GET /api/v1/sessions/{id}
```

```json
{
  "ok": true,
  "data": {
    "session": { "...同上场次字段全部返回..." },
    "kpi": {
      "gmv": 1284310.55, "orders": 4821, "uv": 48210,
      "peak_online": 12840, "avg_online": 7680, "avg_stay_sec": 412,
      "conversion_rate": 0.1, "click_rate": 0.28,
      "interaction_rate": 0.1321, "gmv_per_capita": 26.64,
      "rpm": 26641.0, "short_stay_ratio": 0.313
    },
    "counts": {"minutes": 150, "anomalies": 11, "peaks": 5},
    "latest_ai": {
      "style": "standard", "provider": "offline", "model": "rule-engine",
      "summary": { "headline": "...", "health": {"score": 86}, "kpi": [], "risks": [] },
      "created_at": "2026-11-15 20:05:12"
    }
  }
}
```

> 指标口径：`conversion_rate = orders / uv`；`interaction_rate = (comments+likes+shares)/uv`；`short_stay_ratio` = 停留 <10 分钟占比（替代平台不提供的“跳出率”）；`rpm = gmv / uv × 1000`。

---

## 5. 分钟级序列

```http
GET /api/v1/sessions/{id}/metrics?limit=1500
```

```json
{
  "ok": true, "count": 150, "columns": ["minute_idx","ts","online_viewers","gmv","orders","comments"],
  "data": [
    {"minute_idx": 0, "ts": "2026-11-11 19:00:00", "online_viewers": 5120, "gmv": 3210.5,
     "orders": 12, "comments": 88, "likes": 320, "shares": 12,
     "product_clicks": 140, "entering": 260, "leaving": 120, "is_filled": 0}
  ]
}
```

---

## 6. AI 上下文（给 LLM 用）

```http
GET /api/v1/sessions/{id}/context
```

一次性返回“让模型能看懂这场直播”的结构化数据，可直接塞进 prompt：

```json
{
  "ok": true,
  "data": {
    "session": {"title": "...", "platform": "douyin", "started_at": "...", "duration_sec": 9000},
    "kpi": {"gmv": 1284310.55, "peak_online": 12840, "...": "..."},
    "timeline": {"points": [{"idx": 0, "ts": "...", "online": 5120, "gmv": 3210.5}], "step": 1},
    "anomalies": [{"minute": 47, "metric": "online_sm", "value": 4100, "baseline": 8600, "z": -3.8, "direction": "down", "level": "critical"}],
    "peaks": [{"minute": 47, "value": 12840}],
    "segments": [{"bucket": "high", "label": "高价值·黄金时段", "from": 40, "to": 59, "share": 0.32}],
    "correlation": {"labels": ["online", "clicks", "orders", "gmv"], "matrix": [[1, 0.72, 0.61, 0.66]]},
    "history": [{"started_at": "2026-11-10 20:00:00", "gmv": 981220.0, "peak_online": 11020}],
    "forecast": {"target": "avg_online", "pred_value": 7910, "lower_bound": 6900, "upper_bound": 8920, "mape": 0.11, "baseline_mape": 0.22, "model": "ar5"},
    "ai_ready": true
  }
}
```

---

## 7. 分析结果

```http
GET /api/v1/sessions/{id}/analysis
```

返回该场次各算法最近一次运行结果（`type` → 结果对象），便于外部核对：

```json
{"ok": true, "data": {"clean": {...}, "anomaly": {"count": 11}, "funnel": {...}, "corr": {...},
  "segment": {...}, "cluster": {...}, "regression": {...}, "forecast": {...}}}
```

---

## 8. 生成 AI 总结

```http
POST /api/v1/sessions/{id}/summary
Authorization: Bearer lk_...（scope=ai）
Content-Type: application/json

{"style": "standard", "force": false}
```

| 参数 | 说明 |
|---|---|
| `style` | `brief`（速览）/ `standard`（默认）/ `deep`（详版） |
| `force` | `true` 跳过 30 分钟缓存强制重算 |

```json
{
  "ok": true, "id": 57, "text": "## 一句话结论\n…", "json": {"headline": "...", "health": {"score": 86, "level": "优"}},
  "provider": "offline", "model": "rule-engine", "offline": true, "cached": false,
  "tokens_in": 0, "tokens_out": 0, "latency_ms": 0, "error": ""
}
```

说明：未配置 Key 或调用失败时 `offline=true`、`provider=offline`，`json._error` 带失败原因，`text` 仍是完整可用的规则总结 —— **外部系统无需区分在线/离线**。

---

## 9. 追问

```http
POST /api/v1/sessions/{id}/chat
Authorization: Bearer lk_...（scope=ai）
Content-Type: application/json

{"question": "这场直播中段掉人，最可能的原因是什么？", "conversation_id": ""}
```

- `question` 必填，≤500 字。
- `conversation_id` 留空则新建（返回 32 位 hex），续接同一会话直接回传上次的值。
- 历史自动带最近 10 轮上下文。

```json
{"ok": true, "answer": "…", "conversation_id": "8f3a…", "provider": "offline", "offline": true, "tokens_in": 0, "tokens_out": 0}
```

---

## 10. 数据接入（写入）

```http
POST /api/v1/ingest
Authorization: Bearer lk_...（scope=write）
Content-Type: application/json
```

请求体为**归一化载荷**（与采集器 `collect()` 输出一致，详见 `docs/INTERFACES.md` §1）：

```json
{
  "source": "api",
  "session": {
    "platform": "douyin",
    "room_id": "73000000001",
    "room_name": "示例美妆旗舰店",
    "anchor": "主播A",
    "title": "双十二预热·精华专场",
    "started_at": "2026-12-01 20:00:00",
    "ended_at": "2026-12-01 22:10:00"
  },
  "metrics": [
    {"minute_idx": 0, "online_viewers": 5120, "entering": 260, "leaving": 120,
     "product_clicks": 140, "orders": 12, "gmv": 3210.5, "comments": 88, "likes": 320,
     "shares": 12, "followers_added": 6}
  ]
}
```

- 幂等：同一 `(room_id, started_at)` 重复提交会**覆盖**该场次分钟数据，不会产生重复场次。
- 字段可缺省：`ts` 由 `started_at + minute_idx` 推算；`session` 只给场次级字段时按聚合落库（无分钟行）。
- 入库后自动重算场次聚合、跑完整分析链、评估告警规则。

```json
{"ok": true, "session_id": 61, "rows": 120, "created": 1, "message": "导入成功：写入 120 分钟数据…"}
```

---

## 11. 告警确认

```http
POST /api/v1/alerts/{id}/ack
Authorization: Bearer lk_...（scope=write）
```

```json
{"ok": true, "id": 12, "status": "ack"}
```

---

## 12. 用 curl 走一遍

```bash
BASE=http://127.0.0.1:8080
TOKEN=lk_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx

curl -s $BASE/api/v1/health | jq .
curl -s -H "Authorization: Bearer $TOKEN" "$BASE/api/v1/sessions?limit=3" | jq '.data[0]'
curl -s -H "Authorization: Bearer $TOKEN" $BASE/api/v1/sessions/4/context | jq '.data.kpi'
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
     -d '{"style":"brief"}' $BASE/api/v1/sessions/4/summary | jq -r .text
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
     -d '{"question":"哪一分钟掉人最多？"}' $BASE/api/v1/sessions/4/chat | jq -r .answer
```

把 `context` 的输出拼进自己的 prompt、或直接调 `summary`/`chat`，就是“让 AI 读直播数据并给总结”的两种接法。

---

## 13. 页面级接口（供前端 AJAX，非公开 API）

以下接口用 **会话 Cookie + CSRF**（`X-CSRF-Token` 头或 `_csrf` 字段）鉴权，供站内页面调用，不建议外部集成：

| 方法 | 路径 | 说明 |
|---|---|---|
| POST | `/sessions/{id}/analyze` | 重跑分析链（perm: analytics） |
| POST | `/sessions/{id}/delete` | 删除场次及关联数据（perm: session.write） |
| POST | `/sessions/{id}/ai/summary` | 同 `/api/v1/.../summary`，返回结构一致 |
| POST | `/sessions/{id}/ai/chat` | 同上 |
| POST | `/sessions/{id}/ai/anomalies` | 异常归因（原因假设 + 应对动作） |
| POST | `/ingest/csv` | 上传 CSV（multipart，≤8MB） |
| POST | `/ingest/manual` | 手工录入（含分钟明细文本） |
| POST | `/ingest/mock` | 生成模拟场次（仅在 `collect.mock_enabled=true` 的开发/演示环境可用，默认 302 回接入页并提示已关闭） |
| POST | `/ingest/run` | 同步某个已配置数据源 |
| POST | `/sources/save` / `/sources/test` | 保存凭据 / 连通性自检 |
| POST | `/alerts/ack` | 确认告警 |
| POST | `/reports/generate` | 生成可打印 HTML 报告并跳转下载 |
| GET | `/reports/export/{id}` | 导出该场 CSV |
| POST | `/settings/ai` / `/settings/ai/test` | 保存 AI 配置 / 测试连通性 |
| POST | `/settings/token/create` | 创建 API 令牌 |
