# 内部接口契约（多人并行开发必须遵守）

> 本文件是各模块之间的唯一接口约定。改动接口必须先改本文件。
> 运行环境：PHP 8.1（CLI：`D:\AIreport\runtime\php\php.exe`），MySQL 5.7.44（127.0.0.1:3307，root 空密码，库 `live_insight`）。
> 目标：同时兼容 MySQL 5.7 与 8.0（**禁止**使用窗口函数、CTE、JSON_TABLE）。
> 代码风格：严格类型、中文注释、PSR-4（`App\` → `app/`）、无 Composer 依赖、无外部库。

## 0. 命名与分层

- 核心：`app/Core/*`（已就绪，不要修改）
- 服务：`app/Services/**`（本契约涉及）
- 控制器：`app/Controllers/*`（由 lead 编写，服务层不要写 HTML）
- 视图：`app/Views/**`
- CLI：`bin/*.php`（必须先 `require app/bootstrap.php`）
- 数据库结构：`database/schema.sql`（**已冻结**，不要改表结构；如必须新增字段，先告知 lead）

数据表（已建立，`DESCRIBE 表名` 可查）：`app_user`、`audit_log`、`live_room`、`live_session`、`metric_fact`、`metric_processed`、`analysis_run`、`anomaly_event`、`peak_valley`、`forecast_result`、`segment_result`、`alert_rule`、`alert_event`、`data_source`、`ingest_job`、`ai_summary`、`ai_message`、`api_token`、`app_setting`、`report_file`。

可用基础设施：`App\Core\Db`（`all/one/value/insert/update/exec/begin/commit/rollback`）、`App\Core\Log`、`App\Core\Crypto`、`App\Core\Auth`、`App\Core\Session`、`App\Core\Response`、`App\Core\Request`，全局函数 `config()/e()/url()/setting()/ai_config()/fmt_*`。

数据库时间统一 `Y-m-d H:i:s`；金额 `DECIMAL`，PHP 侧转 `float`；比率存小数（0.0832 表示 8.32%）。

## 1. 数据采集（负责人：collector-agent）

### 1.1 归一化载荷（所有采集器的唯一输出格式）

```php
[
  'room' => [
    'platform'     => 'douyin',        // douyin|kuaishou
    'room_id'      => 'room-001',      // 平台直播间 id，字符串
    'room_name'    => '直播间名称',
    'anchor_name'  => '主播昵称',
    'category'     => '服饰内衣',       // 可空
    'follow_count' => 0,               // int
  ],
  'session' => [
    'title'          => '双11 预热场',
    'started_at'     => '2026-11-10 20:00:00',  // 必填
    'ended_at'       => '2026-11-10 22:00:00',  // 可空，空则用 metrics 最后一条推算
    'viewers_total'  => 0,   // 累计观看人次
    'uv'             => 0,   // 访客数（去重）
    'peak_online'    => 0,   // 可空，空则由 metrics 计算
    'avg_online'     => 0,   // 可空，空则由 metrics 计算
    'avg_stay_sec'   => 0,   // 人均停留秒数（平台口径）
    'new_followers'  => 0,
    'likes'          => 0,
    'comments'       => 0,
    'shares'         => 0,
    'gift_value'     => 0.0,
    'order_count'    => 0,
    'gmv'            => 0.0,
    'source'         => 'csv',        // 采集器 code
    'source_ref'     => '',           // 原始文件/请求 id，便于追溯
  ],
  'metrics' => [                       // 分钟级序列，可空数组；按 minute_idx 升序
    [
      'minute_idx' => 0, 'ts' => '2026-11-10 20:00:00',
      'online_viewers' => 3200, 'entering' => 120, 'leaving' => 80,
      'product_clicks' => 40, 'orders' => 3, 'gmv' => 268.0,
      'comments' => 12, 'likes' => 88, 'shares' => 4, 'followers_added' => 2,
    ],
  ],
]
```

### 1.2 采集器接口

```php
namespace App\Services\Collector;

interface Collector
{
    public static function code(): string;              // 'mock'|'csv'|'douyin_api'|'kuaishou_api'|'browser'
    public static function label(): string;             // 中文名
    public static function description(): string;       // 一句话说明
    public static function configFields(): array;       // 见下
    public static function sampleConfig(): array;       // 默认配置
    /** 执行采集，返回归一化载荷；失败抛 \RuntimeException（消息面向业务人员） */
    public static function collect(array $config): array;
    /** 连通性自检，不写库：['ok'=>bool,'message'=>string,'log'=>string[]] */
    public static function selfTest(array $config): array;
}
```

`configFields()` 返回：

```php
[ ['key'=>'room_id','label'=>'直播间ID','type'=>'text','required'=>true,'placeholder'=>'如 7321xxxx','help'=>'在直播间地址中获取'],
  // type: text|password|textarea|number|select|checkbox
  ['key'=>'mode','label'=>'模式','type'=>'select','required'=>false,'options'=>['a'=>'A','b'=>'B'],'default'=>'a'] ]
```

### 1.3 入库器

```php
namespace App\Services;

final class SessionIngestor
{
    /** @return array{session_id:int,room_id:int,rows:int,created:bool,job_id:int,message:string} */
    public static function ingest(array $payload, string $source, array $meta = []): array;
    /** 由 metrics 计算峰值/均值等，供录入后补全 */
    public static function recomputeAggregates(int $sessionId): array;
}
```

规则：`live_room` 按 `(platform, room_id)` upsert；`live_session` 按 `(room_id, started_at)` 去重，重复导入时**先删 `metric_fact`/`metric_processed` 再写入**（幂等）；每次写 `ingest_job` 记录（status=running→done/failed，rows_total/rows_ok/rows_fail/message）；`metrics` 中 `minute_idx` 必须唯一且从 0 起连续（缺的补 0 并置 `is_filled=1`）；写库失败必须回滚事务。

### 1.4 必须实现的采集器

| code | 说明 |
|---|---|
| `mock` | 演示/压测用。按 config 生成 40–240 分钟真实感曲线：晚高峰起伏、3–5 个活动爆点、转化滞后。同一 seed 结果可复现。 |
| `csv` | 解析上传的 CSV（格式见 `docs/DATA-SOURCES.md`）。支持 UTF-8 BOM、GBK 转码、中英文表头、缺失列。 |
| `douyin_api` | 抖音开放平台（open.douyin.com / 巨量）OAuth2 client_token 或 access_token + 可配置 endpoint 模板（`{room_id}` `{start_date}` 占位），GET/POST 均支持，自动重试与限速；字段映射集中在 `mapResponse()`。**无凭据时 collect 必须抛异常说明缺什么，不得返回伪造数据**。 |
| `kuaishou_api` | 快手开放平台（open.kuaishou.com）同构实现，签名按文档 `sign` 参数（app_id/app_secret/timestamp），字段映射独立。 |
| `browser` | 授权采集：接收用户从**自己有权访问**的浏览器会话导出的 JSON（结构见文档），校验后归一化；`config['enabled']` 默认 false，需显式开启；日志记录合规提示。 |

`docs/DATA-SOURCES.md` 必须写清：三种通道的准入条件、需要填哪些凭据、CSV 模板、抖音/快手字段可得性差异、合规红线（不得绕过平台鉴权、不得采集用户级个人信息、不得转售数据）。

## 2. 分析算法（负责人：analytics-agent）

```php
namespace App\Services\Analytics;

final class Series       { public static function load(int $sessionId): array; /* 读 metric_fact 升序 */ }
final class Cleaner      { public static function run(int $sessionId, array $opts = []): array; }
final class Features     { public static function build(int $sessionId): array; }
final class Anomaly      { public static function detect(int $sessionId, array $opts = []): array; }
final class PeakFinder   { public static function find(int $sessionId, array $opts = []): array; }
final class Forecaster   { public static function nextSession(int $roomId, ?int $sessionId = null, array $opts = []): array; }
final class Segmenter    { public static function run(int $sessionId): array; }
final class Funnel       { public static function run(int $sessionId): array; }
final class Clusterer    { public static function run(int $sessionId, int $k = 4): array; }
final class Correlation  { public static function run(int $sessionId): array; }
final class Regression   { public static function fit(int $roomId, ?int $sessionId = null): array; }
final class Summary      { public static function metrics(int $sessionId): array; /* 场次级聚合+环比，供 AI/看板 */ }
```

返回值（全部同时写 `analysis_run`，返回 `run_id`；结果可复算）：

- `Cleaner::run` → `['run_id','rows','filled','clipped','quality'=>['score'=>0-100,'level'=>'优|良|一般|警示','flags'=>[['code','label','detail','count']]],'series'=>[['minute_idx','ts','online_raw','online_sm','is_filled','is_clipped'],...]]`；写 `metric_processed`。规则：IQR(1.5倍)裁剪 → 缺失线性插值（首尾用最近值，**不得用首值复制**）→ 5 点滑动平均 → 标记 flag；quality 扣分规则写进代码注释。
- `Features::build` → 在 `metric_processed` 上补：momentum(Δ)、accel(Δ²)、engage_score=归一化(comment+like+share)/在线、participation_index=(互动/在线)、gmv_per_capita=gmv/在线、lag1、lag3、ma5、ma15、hour_sin/hour_cos（按 ts 的小时）。返回 `['run_id','rows']`。
- `Anomaly::detect` → P0 核心。滚动窗口 20、σ=2.5、3 连击抑制；对 online_sm 与 gmv 双序列。返 `['run_id','threshold'=>2.5,'window'=>20,'events'=>[['minute_idx','ts','metric','value','baseline','z_score','direction','level','rule']],'count']`，写 `anomaly_event`。level 规则：|z|>=4 critical，>=2.5 warn。
- `PeakFinder::find` → 至少间距 5 分钟、prominence>=15% 的局部极值；返 `['run_id','peaks'=>[['minute_idx','ts','value','prominence','width']],'valleys'=>[...]]`，写 `peak_valley`。
- `Forecaster::nextSession` → 用同直播间历史场次的 avg_online 序列训练 AR(5)（最小二乘求系数，无 numpy：自实现高斯消元），输出下一场预测值与 95% 区间；样本量 <6 时降级为加权移动平均并在结果里 `degraded=true`。返 `['run_id','pred','lower','upper','mae','rmse','mape','baseline_mape','samples','model','degraded','series']`，写 `forecast_result`。
- `Segmenter::run` → 时段价值分层（原 RFM 改造）：把场次按 10 分钟切桶，算 R=距开播时长、F=桶内互动/在线、M=桶内 GMV；各维度按 12/9/6 阈值分高/中/低，合成 3 档（高价值/中价值/低价值）；返 `['run_id','segments'=>[['bucket','segment_no','minute_from','minute_to','share','avg_online','avg_gmv','label']]]`，写 `segment_result`。
- `Funnel::run` → 漏斗：曝光→进入直播间→商品点击→下单→成交（每步 value、rate=down、drop_rate）。数据不足的步骤标 `estimated=true`。
- `Clusterer::run` → 对分钟级特征（online_sm、engage_score、gmv_per_capita、momentum）做标准化 + k-means（k=4 默认，k∈[2,6] 边界保护，禁止越界），返回 `['run_id','k','clusters'=>[['cluster','size','share','center'=>[],'label','minutes'=>[..最多20个]]],'silhouette'=>float]`。k 超范围自动收敛并说明。
- `Correlation::run` → Pearson 相关矩阵（online、entering、clicks、orders、gmv、comments、likes、shares），返 `['run_id','labels'=>[],'matrix'=>[[float]],'strong'=>[['a','b','r']]]`；|r|>=0.6 记 strong。
- `Regression::fit` → 多元线性回归预测场次 GMV（特征：avg_online、avg_stay_sec、click_rate、comments、session_no），返 `['run_id','coefficients'=>[['name','beta','std_err','t_value']],'r2','n','train_mape','predict'=>['value','lower','upper']]`，样本 <8 返回 `degraded=true` 仍然给结果。
- `Summary::metrics(int $sessionId)` → `['session'=>[...完整场次字段 + 平台/主播], 'series'=>[...精简分钟序列...], 'compare'=>['prev'=>[...]], 'alerts'=>[...], 'peaks'=>[...], 'ai_ready'=>true]`，供 AI 上下文与看板复用；不要写库。

所有算法必须对空数据、单条数据、全 0 数据、异常大值返回结构合法的空结果而不是报错。

## 3. AI 分析接口（负责人：ai-agent）

```php
namespace App\Services\Ai;

final class AiClient {
    public function __construct(array $cfg);                 // 见 ai_config()
    public function available(): bool;                        // 有 key 且 enabled
    public function provider(): string;
    public function model(): string;
    /** @return array{ok:bool,content:string,error:string,tokens_in:int,tokens_out:int,latency_ms:int,raw:array} */
    public function chat(array $messages, array $opts = []): array;
}

final class ContextBuilder {
    public static function build(int $sessionId): array;      // 组合 Summary::metrics + 异常 + 峰谷 + 预测 + 分层 + 相关性
    public static function compact(array $ctx, int $budget = 6000): array; // 控制 token
}

final class PromptBuilder {
    public static function summarize(array $ctx, string $style = 'standard'): array; // ['system'=>, 'user'=>]
    public static function chat(array $ctx, string $question, array $history = []): array;
    public static function anomalies(array $ctx): array;
}

final class RuleSummary {
    /** 无 AI Key / AI 失败时的确定性兜底，返回与 AI 相同 schema */
    public static function build(array $ctx): array;
}

final class AiService {
    /** 生成并落库 ai_summary；$force=false 时按 input_hash 复用 30 分钟内的结果 */
    public static function summarize(int $sessionId, string $style = 'standard', bool $force = false, int $userId = 0): array;
    public static function chat(int $sessionId, string $question, string $conversationId = '', int $userId = 0): array;
    public static function explainAnomalies(int $sessionId, int $runId = 0, int $userId = 0): array;
}
```

### 3.1 统一返回结构（`summarize`）

```php
['id'=>int,'text'=>string /*markdown*/,'json'=>array,'provider'=>'deepseek|offline','model'=>'',
 'offline'=>bool,'cached'=>bool,'tokens_in'=>int,'tokens_out'=>int,'latency_ms'=>int,'status'=>'done|failed','error'=>string]
```

`json` 固定 schema（离线兜底必须同构）：

```json
{
  "headline": "≤40字一句话结论",
  "health": {"score": 0, "level": "优|良|一般|警示"},
  "kpi": [{"label":"峰值在线","value":"1.2万","delta":"+8.3%","tone":"up|down|flat"}],
  "stage_analysis": [{"stage":"开场","minute_from":0,"minute_to":20,"summary":"","verdict":"good|warn|bad"}],
  "highlights": [{"title":"","detail":"","evidence":"20:12 峰值 12,300 人"}],
  "risks": [{"title":"","detail":"","level":"high|mid|low","evidence":""}],
  "recommendations": [{"action":"","reason":"","expected":"","owner":"运营|主播|投流"}],
  "next_session": {"pred_online": 0, "confidence":"高|中|低", "note":""},
  "compliance_note": "本结论由AI基于场内聚合数据生成，不含用户级个人信息"
}
```

`text` 由 `json` 渲染为中文 Markdown（含「一句话结论 / 关键指标 / 阶段复盘 / 亮点 / 风险 / 建议 / 下一场预判」），供页面直接展示；`json` 供前端卡片渲染。AI 返回非 JSON 时必须容错解析（提取 ```json 块 / 首个大括号区间），解析失败则回退 `RuleSummary` 并标明 `offline=true` 与原因。

`chat` 返回 `['ok','answer','conversation_id','provider','model','tokens_in','tokens_out','offline','error']`，历史消息取 `ai_message` 最近 10 条；落库 user/assistant 两条。

`explainAnomalies` 返回 `['ok','text','items'=>[['event_id','title','cause','action']],'provider']`。

### 3.2 调用约束

- 只走 OpenAI 兼容 `POST {base_url}/chat/completions`，头 `Authorization: Bearer {key}`；支持 `response_format:{"type":"json_object"}` 但失败要能重试不带该参数。
- 超时 60s，失败重试 2 次（指数退避 1s/3s），全部失败 → 返回 `ok=false`，由 `AiService` 回退 `RuleSummary` 并写 `ai_summary.status='failed'` + 错误摘要（不得把 key 写进日志）。
- 日志不含 prompt 全文（只记字符数、session_id、耗时）。
- 离线模式必须**完全可用**：无需任何 Key 也能生成一份专业、有具体数字、可执行的中文总结（这是演示与验收的保底线）。

## 4. 控制器 → 视图 数据契约（lead 维护，视图只读）

页面路由：`/`（总览）、`/sessions`、`/sessions/{id}`（复盘）、`/sessions/{id}/ai`（AI 分析）、`/ingest`（数据接入）、`/sources`（数据源）、`/alerts`、`/reports`、`/settings`、`/login`。

视图可直接使用的全局变量：`$user`（当前用户，`Auth::user()`）、`$appName`、`$flashes`、`$settings`。其余由各控制器显式传入，命名见各视图顶部注释。
