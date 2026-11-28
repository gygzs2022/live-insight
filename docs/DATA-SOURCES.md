# 数据来源与采集通道（DATA-SOURCES）

> 本文档定义本系统**允许**的数据来源、准入条件、需要的凭据、CSV 模板、平台字段差异与合规红线。
> 与 `docs/INTERFACES.md` §1（采集接口契约）配套使用；入库行为见 §6，实现见
> `app/Services/Collector/*`、`app/Services/SessionIngestor.php`、`bin/collect.php`。
>
> 一句话原则：**能拿到官方授权的走官方 API，拿不到就用自有后台导出的 CSV，绝不绕过平台鉴权、
> 绝不采集观众个人信息、绝不返回伪造数据。**

---

## 0. 三条通道总览

| 通道 | code | 层级 | 准入条件 | 需要的凭据 | 粒度 | 默认状态 |
|---|---|---|---|---|---|---|
| CSV 导入 | `csv` | L0 保底 | 有本企业直播后台的**导出权限**即可 | 无 | 场次级或分钟级（取决于导出文件） | ✅ 开箱可用（保底主通道） |
| 抖音开放平台 | `douyin_api` | L1 官方 | 企业主体 + 开放平台应用 + 直播间数据权限包；GMV/订单还需抖店店铺授权 | `client_key` + `client_secret`，或 `access_token` | 场次级；分钟级通常需大屏导出 | ⛔ 未配置凭据时**直接报错** |
| 快手开放平台 | `kuaishou_api` | L1 官方 | 企业开发者 + 应用 + 直播数据能力；GMV/订单还需快手小店授权 | `app_id` + `app_secret`（sign 签名） | 场次级；分钟级需罗盘导出 | ⛔ 未配置凭据时**直接报错** |
| 授权浏览器导出 | `browser` | L2 人工 | 已取得直播间**书面/邮件授权**，且数据来自自己有权访问的后台 | 无 API 凭据，但需授权人/授权时间/授权范围 | 任意（以导出文件为准） | ⛔ `enabled=false`（默认关闭） |
| 粘贴表格 | `csv`（复用解析器） | L0 保底 | 能在**自己账号**的后台页面看到表格即可，不需要导出权限 | 无 | 分钟级（以复制的范围为准） | ✅ 开箱可用（`POST /ingest/paste`） |
| Excel 报表 | `csv`（`.xlsx`） | L0 保底 | 后台有「下载 / 整场数据下载」按钮 | 无 | 场次级（抖音整场报表）或分钟级（表格型） | ✅ 开箱可用（文件上传选 .xlsx，见 §0.3） |
| 抖店订单归因 | `douyin_shop` | L1 官方（订单级） | 抖店开放平台**自用型应用** + 店铺授权（主体强关联） | `app_key`（= app_id）+ `app_secret` + `shop_id` | 订单级明细 → 按支付时间归因到场次 | ⛔ 未配置凭据时**直接报错**；见 §0.4 |
| 模拟数据 | `mock` | 演示 | 仅用于演示与压测 | 无 | 分钟级（40–240 分钟） | ⛔ 默认关闭（`collect.mock_enabled=false`，界面与定时任务都不出现；容器内测试直接调用类，不经注册表） |

通道优先级（也是降级顺序）：

```
官方 API（douyin_api / kuaishou_api）
        │ 无企业资质 / 未开通权限 / 分钟级字段缺失
        ▼
CSV 导入（csv）—— 保底主通道，永远可用
        │ 需要后台页面才有的字段（如分钟级在线曲线）
        ▼
授权浏览器导出（browser）—— 默认关闭，必须人工确认授权
```

### 0.1 免手工的自动化入口

| 入口 | 命令 / 操作 | 说明 |
|---|---|---|
| 页面一键同步 | 「数据接入」页 →「同步全部已启用通道」 | 同步所有已启用的官方接口数据源，结果写 `ingest_job` |
| 单通道同步 | 「数据接入」页每个通道卡 →「立即同步」 | 只拉一个数据源，适合排错 |
| 定时同步 | `php bin/sync.php [--days=N] [--source=douyin_api,kuaishou_api] [--json]` | cron / 任务计划挂起来，`--days` 覆盖配置里的日期窗口；退出码 0/1/2 可接监控 |
| 导出目录自动导入 | `php bin/import_dir.php --dir=storage/inbox [--watch]` | 官方后台导出的 CSV 丢进目录即自动入库并归档到 `done/`；按内容哈希去重 |
| 告警回填 | `php bin/alerts.php --backfill=20` | 幂等，按 `dedupe_key` 去重 |

以上入口最终都走 `App\Services\SourceSync` / `SessionIngestor`：入库时自动补零并重算场次级聚合，首次打开该场次的复盘页时会自动补齐 11 步分析链（清洗→特征→异常→峰谷→分层→漏斗→聚类→相关→回归→预测）并评估告警，不需要手工点「重算」。

### 0.2 从页面复制粘贴（`粘贴表格`，不抓取）

**适用场景**：拿不到开放平台凭据，但能在自己账号的抖店罗盘 / 快手小店后台看到「直播明细」表格（比如本系统里 `live_room_id=7100000000000000001` 这类罗盘页面）。

**操作（30 秒）**

1. 打开那个页面，把**表头 + 数据行**一起框选（`Ctrl+A` 只选中表格区域即可）；
2. `Ctrl+C`；
3. 回到本系统「数据接入 → 粘贴表格」，粘贴进输入框；
4. 填「直播间 ID」（罗盘链接里的 `live_room_id`）→「解析并导入」。

**能识别什么**：Tab / 逗号 / 竖线分隔都行；中文列名按 [§2.2 表头别名]（节选） 映射，例如
`时间 / 在线人数 / 进入人数 / 离开人数 / 商品点击人数 / 成交订单数 / 成交金额 / 评论数 / 点赞数 / 分享数 / 新增关注 / 观看人次 / 访客数 / 人均停留`；
认不出的列自动忽略（`转化率`、`千次观看成交金额` 这类派生列会被忽略，系统自己算）。

**它不是什么**：系统**不登录任何平台、不请求任何页面、不保存 Cookie**。这条通道的全部输入就是使用者粘贴的文本，等价于「把导出的文件内容贴进来」。因此它不构成网页抓取，也不绕过任何鉴权。

**必须说清的风险**：能不能把页面上的数据复制出来、能不能用于你的分析，取决于你与平台的**服务协议与数据使用条款**（很多后台条款限制批量导出/自动化采集）。请用自己的账号、按平台允许的方式取数；不要用第三方爬虫工具代抓，也不要猜测/复用他人 Cookie —— 那属于 §4 合规红线里明确不做的部分。

**为什么不直接抓页面（技术层面）**：`compass.jinritemai.com` 的直播间数据是登录后由带签名的 XHR 接口返回的，服务端直接 `GET` 这个 URL 只会拿到登录跳转或空壳 HTML，拿不到表格；要拿到数据必须持有你的登录态并复现签名参数——既不可靠，也正是平台风控专门打击的行为（轻则封接口、重则封店）。所以系统只做「你看得到 → 你复制 → 系统解析」。

### 0.3 官方后台导出的 Excel（`文件上传 → .xlsx`）

**适用场景**：平台不给开放接口凭据，但后台页面有「下载 / 整场数据下载」按钮。

**抖音整场数据报表（实测 2026-11）**：直播间详情页点「整场数据下载」得到的 `.xlsx`，包含 6 个工作表。系统按下列映射读：

| 工作表 | 取什么 | 落到哪 |
|---|---|---|
| `基本信息` | `直播时间`（`2026/11/15 15:21:43-2026/11/15 16:05:43`）、`直播时长`（`44分41秒`）、`达人昵称` | 场次开播/结束时间、时长、直播间名与主播 |
| `整体看板` | `直播间观看人数`、`平均在线人数`、`最高在线人数`、`商品点击人数`、`人均观看时长`、`新增粉丝数` | `viewers_total` / `avg_online` / `peak_online` / `click_count` / `avg_stay_sec` / `new_followers` |
| `流量分析-流量转化` | `直播间进入人数` | `uv`（转化率、点击率的分母） |
| `流量分析-渠道分析` | 「整体」行的 `用户支付金额`、`成交订单数` | `gmv` / `order_count` |
| `商品分析-商品明细`、`流量分析-短视频引流` | 不读取（只保留在文件里） | — |

**三个必须知道的限制**

1. **没有分钟级明细**：这份报表是场次汇总，导入后在线曲线、异常点、峰谷、时段分层、漏斗的分钟部分都会是空态；复盘页与 AI 结论会明确写「本场缺少分钟级明细」。想要曲线请用 §0.2 粘贴分钟表，或用 §1.3 的 CSV/目录导入。
2. **报表里没有直播间 ID**：上传时必填一次（罗盘链接里的 `live_room_id`），它决定场次挂到哪个直播间。
3. **0 元就是这个真的 0 元**：报表成交为 0 时系统按 0 记，不显示「数据不足」；但报表也没给评论/点赞/分享的**次数**（只给人数与互动率），所以互动相关指标按 0 记录并在总结里说明。

**其它表格型 .xlsx**：不认识的报表会取「行数最多的工作表」转成 TSV，再走 CSV 通道的中文列名映射（见 §2.2）。如果首行不是表头 / 列名认不出来，页面会给出提示，建议先导出成 CSV 再上传。

**安全说明**：解析器只用 `zip` + `SimpleXML` 读本地文件，不联网、不执行宏；上传文件落在 `storage/imports/`（文档根之外），单文件上限 8MB。`.xls`（Excel 97-2003 二进制）不支持，请先另存为 `.xlsx`。

### 0.4 抖店订单归因（`douyin_shop`）——要订单级数据才走这条

**为什么有这条通道**：官方问答明确「电商罗盘接口未开放，不支持对接使用」，所以罗盘那张「整场数据下载」永远没有 API；但**订单接口是开放的**。于是走订单：拉订单明细 → 按支付时间落库 → 归因到场次，得到比报表更权威的场次成交额与订单数。

**准入条件**

1. 抖店（`op.jinritemai.com`）注册开发者，主体与店铺主体**强关联**（同法人 / 母子 / 控股）；
2. 申请类目资质「电商后台应用 → 商家后台系统」，提交系统功能说明书、软件著作权、绑定店铺（审核 1–3 工作日）；
3. 创建自用型应用（`app_id` 与 `appkey` 同值），拿到 `app_secret`；
4. 店铺侧在服务市场打开授权开关，开放平台「授权管理 → 添加店铺授权」。

**凭据**：`app_key`（= app_id）+ `app_secret` + `shop_id`（抖店后台 店铺设置 → 基本信息）。自用型应用用 `grant_type=authorization_self` + `shop_id` 直接换 `access_token`，无需授权码页面。

**它给你什么 / 不给你什么**

| | 内容 |
|---|---|
| 给 | 订单号、支付金额、支付时间、订单状态、商品名、（部分权限包给）直播间 ID |
| 不给 | 罗盘那张直播报表（在线曲线、渠道结构、商品曝光点击率）—— 那些仍靠 §0.2 粘贴或 §0.3 导入 |
| 不覆盖 | 平台上报的场次 `gmv` / `order_count` **不动**；归因结果单独写 `live_session.order_attr_count` / `order_attr_gmv` / `order_attr_at`，两套口径并列展示 |

**归因规则**

1. 只有「支付时间落在场次 `started_at` ~ `ended_at` 之间」的订单才算该场；
2. 订单带直播间 ID 时，还要与本场直播间 ID 一致（不带则按时间归属，兼容官方没给 ID 的权限包）；
3. 默认排除 `cancel|close|closed|refund|取消|退款` 状态（可在配置里改 `exclude_status`）；
4. 每次同步后重算最近 `days` 天（默认 7 天）的场次归因，退款与补单延迟都能覆盖；重复同步幂等（`shop_order` 以 `shop_id + order_id` 唯一）。

**配置项**（「数据源」页 → 抖店订单归因卡片）

| 字段 | 说明 |
|---|---|
| `app_key` / `app_secret` / `shop_id` | 三项必填，缺一直接报错，绝不伪造数据 |
| `room_id` | 可选；一店多号时只归因到指定直播间 |
| `days` | 每次回溯天数，1–90，默认 7 |
| `orders_method` | 订单接口方法名，默认 `order.searchList`（不同权限包方法名可能不同，按平台文档填） |
| `page_size` / `max_pages` | 每页条数（≤100）与最多翻页数（默认 30，防止误配拉爆配额） |

**调用方式**：页面「立即同步」/「同步全部已启用通道」/ `php bin/sync.php --source=douyin_shop` / 计划任务 `LiveInsightSync`。同步结果写 `ingest_job`（`source=douyin_shop`）。

**安全**：`app_secret` 用 AES-256-GCM 加密落库、页面只显示掩码；请求只允许发往 `openapi-fxg.jinritemai.com` / `openapi.jinritemai.com`（SSRF 白名单）；错误信息只回显平台错误码与简短消息，不回显原始报文。

---

## 1. 各通道准入条件与凭据清单

### 1.1 抖音开放平台（`douyin_api`）

**准入条件**

1. 企业主体（个人开发者通常拿不到直播数据类权限）；
2. 在 [抖音开放平台](https://developer.open-douyin.com/) 创建应用并通过审核；
3. 申请「直播开放能力 → 直播间数据」权限包，并完成**自有直播间**的授权；
4. 需要 GMV / 订单 / 商品点击等交易类字段时，另需抖店侧（`openapi-fxg.jinritemai.com`）的店铺授权。

**凭据（二选一）**

| 凭据 | 说明 | 何时用 |
|---|---|---|
| `access_token` | 已授权店铺/应用拿到的用户级 token | 已有授权、想跳过换 token 步骤 |
| `client_key` + `client_secret` | 应用凭据，采集器用 `grant_type=client_credential` 换 `client_token` | 长期服务端调用（推荐） |

**其它配置**

| 配置项 | 必填 | 说明 |
|---|---|---|
| `room_id` | ✅ | 平台侧直播间 ID（不是自建编号） |
| `endpoint` | | 数据接口模板，占位符 `{room_id}` `{start_date}` `{end_date}` `{access_token}` |
| `token_endpoint` | | 换 token 接口，默认 `https://open.douyin.com/oauth/client_token/` |
| `start_date` / `end_date` | | 采集区间，默认近 7 天 |
| `rate_limit_ms` | | 请求最小间隔，默认 1200ms（平台频控较严） |
| `timeout` | | 默认 20s；失败自动重试 **2 次**（4xx 除 429 不重试） |

```bash
D:\AIreport\runtime\php\php.exe bin/collect.php --source=douyin \
  --config='{"room_id":"7123456789012345678","client_key":"awxxxx","client_secret":"xxxx"}'
```

> `endpoint` 默认值只是**占位模板**，请替换为你已获批权限包对应的真实路径；
> 字段名差异全部集中在 `DouyinApiCollector::mapResponse()` 里维护，不要在别处硬编码。

### 1.2 快手开放平台（`kuaishou_api`）

**准入条件**

1. 企业开发者（[快手开放平台](https://open.kuaishou.com/) 注册 → 创建应用 → 审核）；
2. 申请「直播数据」/「电商罗盘-直播」能力；
3. 需要 GMV / 订单时，完成快手小店（`openapi.kwaixiaodian.com`）店铺授权。

**凭据**

| 凭据 | 必填 | 说明 |
|---|---|---|
| `app_id` | ✅ | 应用 ID，参与签名 |
| `app_secret` | ✅ | 应用密钥，参与签名（加密存储） |
| `sign_style` | | `sign` 的拼接顺序，见下表；默认 `app_timestamp_secret` |
| `access_token` | | 部分接口除 sign 外还需用户级 token |

`sign` 计算方式（`KuaishouApiCollector::sign()`）：

| `sign_style` | 参与拼接顺序 | 结果 |
|---|---|---|
| `app_timestamp_secret`（默认） | `app_id + timestamp + app_secret` | `md5(...)` 32 位 |
| `secret_app_timestamp` | `app_secret + app_id + timestamp` | `md5(...)` |
| `app_timestamp_room` | `app_id + timestamp + room_id + app_secret` | `md5(...)` |
| `app_room_timestamp` | `app_id + room_id + timestamp + app_secret` | `md5(...)` |

> 不同接口组对签名参与字段的要求不完全一致，**以你所接接口的文档为准**，选错会导致 `sign 校验失败`。

```bash
D:\AIreport\runtime\php\php.exe bin/collect.php --source=ks \
  --config='{"room_id":"ks_123","app_id":"1234567","app_secret":"xxxx","sign_style":"app_timestamp_secret"}'
```

### 1.3 CSV 导入（`csv`，保底主通道）

**准入条件**：只需要「能导出数据的后台账号」，不需要任何开放平台资质。这也是本项目
**L0 保底方案**：任何情况下都能靠 CSV 把一场直播的数据录进来。

**支持的输入**

- `path`（文件路径）或 `content`（CSV 文本），`content` 优先；
- 编码自动识别：UTF-8（含 BOM）、GBK/GB18030 → 统一转 UTF-8；
- 分隔符自动识别：`,` `\t` `;` `|`；
- 表头中英文别名（见 §2.2），大小写、下划线、括号说明都不敏感；
- 缺列容错：只要求能定位「分钟或时间」+「直播间ID」，其余列缺失按 0 处理；
- 逐行错误收集（行号 + 原因），有效行 < 40% 时整体拒绝并列出前 5 条错误；
- 含昵称/手机/地址等个人信息的列会被**识别并忽略**（不入库，记在 `ignored` 里）。

```bash
D:\AIreport\runtime\php\php.exe bin/collect.php --source=csv \
  --config='{"path":"D:\\exports\\douyin-20261110.csv","room_id":"room-001"}'
```

### 1.4 授权浏览器导出（`browser`，默认关闭）

**准入条件**

1. 数据来自**你自己有权访问**的后台页面（抖音创作者中心 / 巨量百应大屏 / 快手小店罗盘），人工导出；
2. 已取得该直播间的导出授权（授权人、授权时间、授权范围可追溯）；
3. 导出内容不含观众个人级信息。

**为什么默认关闭**：这条通道最容易越界（自动化抓取、模拟登录、绕过签名）。系统把
`enabled` 默认设为 `false`，并强制二次确认 `confirm_authorized`，就是为了让每一次使用
都经过一次人工判断。

**开启方式**

```bash
# 1) 先做结构自检（不写库）
D:\AIreport\runtime\php\php.exe bin/collect.php --self-test --source=browser \
  --config='{"enabled":true,"confirm_authorized":true,"path":"D:\\exports\\room.json"}'

# 2) 采集入库
D:\AIreport\runtime\php\php.exe bin/collect.php --source=browser \
  --config='{"enabled":true,"confirm_authorized":true,"path":"D:\\exports\\room.json"}'
```

**导出 JSON 结构**（字段与 `BrowserCaptureCollector::schema()` 一致）

```json
{
  "format": "live-insight-browser-capture",
  "version": 1,
  "exported_at": "2026-11-10 23:10:00",
  "authorization": {
    "granted_by": "运营负责人-张三",
    "granted_at": "2026-11-01",
    "scope": "本企业自有直播间 7123456789012345678",
    "proof": "内部授权邮件《直播数据导出授权》2026-11-01"
  },
  "room": {
    "platform": "douyin",
    "room_id": "7123456789012345678",
    "room_name": "冬季羽绒服专场",
    "anchor_name": "小助理",
    "category": "服饰",
    "follow_count": 128000
  },
  "session": {
    "title": "冬季羽绒服专场",
    "started_at": "2026-11-10 20:00:00",
    "ended_at": "2026-11-10 23:00:00",
    "viewers_total": 19778,
    "uv": 17558,
    "peak_online": 7443,
    "avg_online": 4052,
    "avg_stay_sec": 186,
    "new_followers": 620,
    "likes": 21000,
    "comments": 3200,
    "shares": 780,
    "gift_value": 1200.00,
    "order_count": 1272,
    "gmv": 191389.73,
    "click_count": 5044
  },
  "metrics": [
    {"minute_idx": 0, "ts": "2026-11-10 20:00:00", "online_viewers": 2600, "entering": 2600,
     "leaving": 0, "product_clicks": 210, "orders": 8, "gmv": 1520.00,
     "comments": 45, "likes": 180, "shares": 12, "followers_added": 30}
  ]
}
```

- `authorization.granted_by` 与 `granted_at` 缺失 → **拒绝导入**（无法追溯授权等于未授权）；
- `metrics` 可为空数组（只要有 `session.started_at` 就能按场次级落库）；
- 原始 JSON 会完整写入 `live_session.raw_json`，作为审计留痕。

---

## 2. CSV 模板

### 2.1 标准模板（11 列，可直接另存为 `template.csv`）

```csv
分钟,时间,在线人数,进入人数,离开人数,商品点击,订单数,成交金额,评论数,点赞数,分享数,新增关注
0,2026-11-10 20:00:00,2600,2600,0,210,8,1520.00,45,180,12,30
1,2026-11-10 20:01:00,3600,1400,400,380,26,4980.00,62,240,18,44
2,2026-11-10 20:02:00,4200,1200,600,420,33,6100.00,71,260,21,51
```

| 列 | 含义 | 缺失时 |
|---|---|---|
| 分钟 | `minute_idx`，从 0 起；也可用「时间」反推 | 若有「时间」列则可省 |
| 时间 | 该分钟的 `ts`（`Y-m-d H:i:s`） | 若有「分钟」列则由开播时间推算 |
| 在线人数 | `online_viewers` | 0 |
| 进入人数 / 离开人数 | `entering` / `leaving` | 0 |
| 商品点击 | `product_clicks` | 0 |
| 订单数 | `orders` | 0 |
| 成交金额 | `gmv`（元，可带千分位） | 0 |
| 评论数 / 点赞数 / 分享数 | `comments` / `likes` / `shares` | 0 |
| 新增关注 | `followers_added` | 0 |

**场次汇总模式**：如果文件里没有「分钟/时间」列，但有一行包含 UV、GMV、订单等场次级字段，
则按「一场直播一行」导入（此时「在线人数」列当 `avg_online` 用，最高在线/平均在线会按 §6 规则补算）。

### 2.2 表头别名（节选）

| 归一化字段 | 可用表头写法 |
|---|---|
| `minute_idx` | 分钟 / 分钟序号 / minute / minute_idx |
| `ts` | 时间 / 开播时间 / ts / time / datetime |
| `online_viewers` | 在线人数 / 在线 / 实时在线 / online_viewers / online / online_user |
| `entering` | 进入人数 / 进场 / 新进人数 / entering / enter |
| `leaving` | 离开人数 / 退出人数 / leaving / leave |
| `product_clicks` | 商品点击 / 点击 / 商品点击人数 / product_clicks / click_count |
| `orders` | 订单数 / 成交单量 / orders / order_count |
| `gmv` | 成交金额 / GMV / 销售额 / gmv / pay_amount |
| `comments` `likes` `shares` | 评论数 / 点赞数 / 分享数（英文同义：comment_count / like_count / share_count） |
| `followers_added` | 新增关注 / 涨粉 / 新增粉丝 / followers_added |
| `uv` / `viewers_total` | 访客数 / UV / 观看人次 / PV |
| `peak_online` / `avg_online` | 最高在线 / 峰值在线 / 平均在线 / 平均在线人数 |
| `room_id` / `platform` | 直播间ID / 直播间编号 / room_id；平台 / platform |

### 2.3 清洗规则

| 原始值 | 结果 |
|---|---|
| `12%` | `0.12`（若目标字段是比率） |
| `1,234` | `1234` |
| `3.5万` / `1.2w` | `35000` / `12000` |
| `abc` / 空 | 该字段记为该行错误（错误清单里写明「××不是数字」），整行按无效行计 |
| ` 3200 ` / 全角数字 | 去空白后按数字解析 |

阈值与错误报告：

- 有效行 / 总行数 **< 40%** → 整批拒绝，异常消息里带「有效 x / 共 y 行（占比）」与前 5 条错误；
- 有效行 ≥ 40% → 有效行入库，无效行数量与明细写入 `ingest_job.rows_fail` / `detail`。

---

## 3. 抖音 vs 快手：字段可得性差异

> 口径统一：本项目 `avg_online` / `peak_online` 一旦有分钟级数据，就**按分钟序列重算**
> （`SessionIngestor::recomputeAggregates()`），避免平台口径混用；无分钟数据时才保留接口原值。

| 指标 | 抖音开放平台 | 快手开放平台 | 本项目处理 |
|---|---|---|---|
| 场次开始/结束时间 | ✅ 可得 | ✅ 可得 | 必填，缺失则拒绝导入 |
| 累计观看人次 PV | ✅ 可得 | ✅ 可得 | `viewers_total`；缺失用 `Σentering + 首分钟在线` 推算 |
| 访客数 UV（去重） | ✅ 可得（按权限包） | ⚠️ 部分接口可得，常缺失 | 缺失时按观看人次兜底并在结果里 `notice` 说明 |
| 最高在线 | ✅ 可得 | ✅ 可得 | 有分钟数据则取 `max(online_viewers)` |
| 平均在线 | ✅ 可得 | ⚠️ 多数接口不直接给，需由分钟序列派生 | 有分钟数据则用算术平均 |
| 人均停留时长 | ✅ 可得（秒） | ⚠️ 多数接口不给，需罗盘页面/CSV 补 | `avg_stay_sec`；接口给分钟时自动 ×60 |
| 评论数 / 点赞数 / 分享数 | ✅ 可得 | ✅ 可得 | 求和类指标 |
| 新增关注 | ✅ 可得 | ✅ 可得 | `new_followers` |
| GMV / 订单数 | ✅ 仅自家店铺授权后可得（抖店） | ✅ 仅快手小店授权后可得 | 缺则 0，不做估算（禁止编数） |
| 商品点击 | ⚠️ 部分权限包/罗盘才有 | ⚠️ 部分能力才有 | 缺失 0；点击率 = `click_count / uv` |
| 分钟级在线人数 | ⚠️ 平台 API 一般不给，需大屏导出 → CSV | ⚠️ 需罗盘导出 → CSV | 分钟级分析的前提，优先 CSV |
| 分钟级 GMV | ⚠️ 同上 | ⚠️ 同上 | `metric_fact.gmv` |
| 跳出率 | ❌ 平台不提供 | ❌ 平台不提供 | 用 `leaving/entering` 自算代理指标，界面注明「派生」 |
| 观众昵称/头像/画像 | ❌ 不提供 | ❌ 不提供 | **禁止采集**（见 §4） |

---

## 4. 合规红线（不可协商）

| 编号 | 红线 | 具体含义 | 系统层面的落实 |
|---|---|---|---|
| C1 | 只采**本企业自有**直播间 | 不得采集竞品/第三方直播间数据 | `room` 必须来自自己的授权店铺；浏览器通道强制填 `authorization` |
| C2 | 不得**绕过**平台鉴权 | 不逆向 `x-bogus` / `a-bogus` / `sign` 算法，不模拟登录、不做高频自动抓取、不伪造 UA/设备指纹 | 官方通道只走平台发布的 OAuth2/sign 流程；缺口一律走人工 CSV 导出 |
| C3 | 不得采集**个人级**数据 | 昵称、头像、手机号、收货地址、设备号、聊天内容等一律不采、不存 | CSV 中此类列被识别并忽略；浏览器导出结构只有聚合指标 |
| C4 | 数据**不得转售**/对外提供 | 仅限本企业内部经营分析 | 数据留痕到 `live_session.raw_json` + `ingest_job`，便于审计 |
| C5 | 不得**伪造**数据 | 没凭据就是不可用，不能用随机数冒充真实数据 | 官方通道无凭据时 `collect()` 抛 `RuntimeException`；`mock` 通道 `source='mock'` 全程可识别 |

`mock` 通道是唯一会"造数据"的通道，它的 `source` 固定为 `mock`、`source_ref` 形如
`mock:seed=42:minutes=120`，界面上必须与真实数据区分展示。

---

## 5. 如何切换主通道

"主通道"决定日常调度（定时采集/「同步数据」按钮）默认走哪条路。

**方式一：命令行（推荐用于手工与脚本）**

```bash
D:\AIreport\runtime\php\php.exe bin/collect.php --list                 # 看所有通道与必填项
D:\AIreport\runtime\php\php.exe bin/collect.php --self-test            # 全部通道探活
D:\AIreport\runtime\php\php.exe bin/collect.php --source=csv --config-file=cfg.json
```

**方式二：后台「数据源」**（`data_source` 表：`name` / `platform` / `type` / `config_enc` / `enabled`）

| 目标 | `type` | 备注 |
|---|---|---|
| 切到 CSV | `csv` | 填导出目录/文件路径；保底，随时可回退 |
| 切到抖音官方 | `douyin_api` | 填 `client_key` + `client_secret`，`config_enc` 由 `Crypto` 加密存储 |
| 切到快手官方 | `kuaishou_api` | 填 `app_id` + `app_secret` + `sign_style` |
| 切到授权导出 | `browser` | 必须同时置 `enabled=true` 与 `confirm_authorized=true` |

**推荐切换顺序**：先 `--self-test` 确认新通道 `ok=true` → 再用 `--dry-run` 拉一次预览
（不写库）→ 最后正式采集。任何一步失败都不需要回滚：`csv` 通道随时可用。

**降级规则**：`douyin_api` / `kuaishou_api` 失败时**不会**自动退回 mock；系统只会报错并提示
改用 CSV（避免"看起来成功但其实用了假数据"）。

---

## 6. 入库行为（幂等 / 补零 / 聚合）

`SessionIngestor::ingest($payload, $source, $meta)`：

1. **校验**：`session.started_at` 必须是 `Y-m-d H:i:s`；数值不能为负、不能超上限；`minute_idx` 0–1439；
2. **事务**：整批写入在一个事务里，任何异常 → 回滚 + `ingest_job.status='failed'`；
3. **幂等**：`live_room` 按 `(platform, room_id)` upsert；`live_session` 按 `(room_id, started_at)`
   查重，**重复导入时保留 `live_session.id`**，先 `DELETE metric_fact/metric_processed` 再重写 → 行数不增、id 不变；
4. **补零**：`minute_idx` 空洞按 0 补齐并置 `is_filled=1`（缺的分钟不会被"插值"成假数据）；
5. **聚合**：有分钟数据时 `peak_online=max`、`avg_online=均值`、`viewers_total=Σentering+首分钟在线`、
   `gmv/orders/clicks/... = 求和`；`uv<=0` 时按 `viewers_total` 兜底并给出 `notice`；
   `conversion_rate = order_count / uv`、`click_rate = click_count / uv`，**uv=0 时一律 0（禁止除零）**；
6. **任务记录**：`ingest_job`（`running` → `done`/`failed`，含 `rows_total` / `rows_ok` / `rows_fail` /
   `message` / `detail`），`message` 面向业务人员，可直接在界面展示。

---

## 7. 常见报错与处理

| 场景 | 真实报错文案（节选） | 处理 |
|---|---|---|
| 抖音未配凭据 | `抖音官方 API 通道缺少凭据：client_key、client_secret（或者填写 access_token）。申请入口：https://developer.open-douyin.com/ ；所需权限：「直播开放能力 → 直播间数据」权限包…本采集器不会返回任何模拟数据。` | 按提示去开放平台申请；或改用 CSV |
| 快手未配凭据 | `快手官方 API 通道缺少凭据：app_id、app_secret（快手没有 client_token 机制，必须提供 app_id + app_secret 用于生成 sign）。…本采集器不会返回任何模拟数据。` | 同上 |
| 授权导出未开启 | `授权浏览器导出通道未开启（enabled=false），已拒绝导入。原因：该通道需要人工从自有后台导出数据…开启方式：把 config.enabled 置为 true 并勾选 confirm_authorized…` | 确认已获授权后再开启 |
| CSV 有效行太少 | `CSV 有效行不足：有效 1 / 共 4 行（25.0%，要求 ≥ 40%）。前 3 条错误：第 3 行 在线人数「abc」不是数字；…` | 修正导出文件，或确认列映射 |
| CSV 缺直播间 | `CSV 未提供「直播间ID」列，且配置中也没有填写 room_id；无法确定数据归属直播间` | 补 `room_id` 列或加 `--config` |
| 时间格式错 | `开播时间 session.started_at 缺失或格式不合法：2026/11/10 20:00；要求 Y-m-d H:i:s（例：2026-11-10 20:00:00）` | 统一时间格式 |
| sign 校验失败 | `快手接口拉取数据失败：code=…，message=sign invalid；sign 校验失败：请核对 app_secret 与 sign_style 拼接顺序…` | 按接口文档调 `sign_style` |
