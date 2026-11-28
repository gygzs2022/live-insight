# 直播数据洞察（Live Insight）

电商直播间访客行为数据挖掘与趋势研判系统 —— **PHP 8.1 + MySQL 5.7/8.0**，原生实现，无框架、无前端依赖（图表为自研 SVG 组件），可在任意支持 PHP 的虚拟主机或云服务器上跑起来。

核心链路：**采数据 → 洗数据 → 算指标 → 找异常 → 做预测 → AI 出复盘**。

---

## 1. 它解决什么问题

直播运营在每场直播后面临三个重复问题：

| 问题 | 系统给出的答案 |
|---|---|
| 这场直播到底怎么样？ | 5 个核心 KPI + 质量分 + 异常清单 + 峰谷定位，**播后 10 分钟内**可完成复盘 |
| 流量为什么掉？什么时候掉？ | 掉人点检测（连续 ≥3 分钟净流出）+ 分钟级异常事件（Z 分数 / 断崖）+ 对应对策建议 |
| 下一场能不能更好？ | 峰谷时段价值分层 + 漏斗转化 + 指标相关性 + 下一场在线人数预测（含置信区间与降级说明） |

外加 **AI 复盘总结**（一句话结论 + 健康分 + 阶段复盘 + 亮点/风险/建议 + 下一场预判），既可以在线调用大模型，也可以在**完全不联网**的情况下用内置规则引擎产出同样结构的总结。

---

## 2. 技术栈与目录

```
live/
├── public/                 唯一对外目录（Web 根）
│   ├── index.php           单一入口：路由 + CSRF + 分发
│   └── assets/             app.css / app.js / charts.js（零依赖）
├── app/
│   ├── bootstrap.php       常量、自动加载、日志、会话、错误处理
│   ├── routes.php          全部页面路由 + REST API 路由
│   ├── config/config.php   数据库/加密/AI 配置（安装时生成）
│   ├── Core/               Db Router Request Response Session Log View Auth Csrf Crypto Audit
│   ├── Controllers/        Auth Dashboard Session Ai Ingest Source Alert Report Settings Api
│   ├── Install/Installer.php   网页安装向导的后端（原生 PDO，零配置可跑）
│   ├── Services/
│   │   ├── Collector/      mock csv douyin_api kuaishou_api browser + HttpClient
│   │   ├── Analytics/      Cleaner Features Anomaly PeakFinder Segmenter Funnel Clusterer
│   │   │                   Correlation Regression Forecaster Summary Series
│   │   ├── Ai/             AiClient ContextBuilder PromptBuilder RuleSummary AiService
│   │   ├── Shop/           抖店订单归因（ShopApiClient / ShopOrderSync / DouyinShopChannel）
│   │   ├── SessionIngestor.php   归一化载荷 → 落库 + 聚合重算（幂等）
│   │   └── AlertEngine.php       告警规则评估（drop_pct / gt / lt）
│   └── Views/              overview sessions ai ingest sources alerts reports settings login
├── public/
│   ├── index.php           单入口
│   └── install.php         网页安装向导（装完自动删除 + storage/install.lock 兜底）
├── database/schema.sql     23 张表（MySQL 5.7 兼容，无窗口函数）
├── bin/
│   ├── install.php         建库建表 + 账号 + 默认告警规则（默认不导入任何模拟数据）
│   └── collect.php         命令行采集（--list / --self-test / --source=xxx）
├── tests/                  analytics_test / collector_test / xlsx_test / shop_test / ai_test
├── tools/                  冒烟测试与开发期探针
├── docs/                   INTERFACES.md / DATA-SOURCES.md / API.md
└── storage/                logs / imports / exports（需可写）
```

依赖：PHP ≥ 8.0（pdo_mysql、curl、mbstring、openssl、json）、MySQL ≥ 5.7。无 Composer 依赖。

---

## 3. 安装与启动

**方式一：网页安装向导（推荐，不用终端）**

1. 解压到站点目录，Web 根指向 `public/`。
2. 浏览器打开 `http://你的域名/install.php`（Apache 下 `/install` 也行）。
3. 四步：环境检查 → 数据库 → 管理员 → 完成。向导会自动建库建表、生成 `app/config/config.php`（随机密钥、权限 600）、写安装锁，并**删除自己**。
4. 之后即使文件没删掉，`storage/install.lock` 也让向导永久返回 403；重装需删除 `app/config/config.php` 与该锁文件。

**方式二：命令行（自动化 / CI）**

```bash
# 1) 配置数据库（首次安装会据此生成 app/config/config.php）
cp app/config/config.sample.php app/config/config.php   # 修改 db.host/port/database/username/password

# 2) 建库建表 + 初始化账号（默认不导入任何模拟数据，装完即可接真实数据）
php bin/install.php            # 加 --reset 会先删表重建（危险）
php bin/install.php --demo     # 仅在演示/培训环境额外生成 12 场模拟场次

# 3) 启动（开发）
php -S 127.0.0.1:8080 -t public

# 生产：Apache/Nginx 把站点根指向 public/，其余目录不可直接访问
#   Apache: DocumentRoot /path/to/live/public  + mod_rewrite 非必需（单入口）
#   Nginx : root /path/to/live/public; location / { try_files $uri /index.php?$query_string; }
```

访问 <http://127.0.0.1:8080> 进入登录页。

### 账号与首次登录

安装时创建管理员（默认用户名 `admin`，口令由你设置，或让安装器随机生成并只打印一次）。
演示角色账号（supervisor / operator / analyst / viewer）同样使用**随机口令**，安装结束时一次性打印。

**所有账号首次登录都会被强制跳转到「修改口令」**，设置符合策略的新口令后才能进入业务页面。

| 角色 | 账号前缀 | 能做什么 |
|---|---|---|
| 系统管理员 | `admin` | 全部权限，含用户管理、数据源凭据、API 令牌、运维操作、审计日志 |
| 操盘手主管 | `supervisor` | 看全部数据、配置数据源、确认告警、导出报告；不能改 AI Key / 签令牌 / 运维 |
| 直播运营 | `operator` | 录入/导入、写复盘结论、跑分析、AI 复盘、导出、确认告警 |
| 数据分析师 | `analyst` | 看数据、导入、跑分析、AI、导出（用于验证模型） |
| 只读观察者 | `viewer` | 只看总览与场次明细，无 AI 对话与导出 |

> 忘记口令：管理员可在「用户管理 → 重置口令」生成一次性临时口令（同样强制下次登录修改）。
> 上线前请按 `docs/SECURITY.md` §3 的清单逐项确认。

---

## 4. 数据从哪来

三条通道，按可靠性从高到低，**永不使用浏览器抓取**（详见 `docs/DATA-SOURCES.md` 与系统内「数据源」页的合规说明）：

| 通道 | 粒度 | 说明 |
|---|---|---|
| **CSV 上传** | 分钟级 | 最通用。抖音/快手后台、第三方工具的导出表都能吃；自动识别 BOM/GBK、中英文表头、`1,234`/`12%`/`3.5万` 等写法 |
| **Excel 上传（.xlsx）** | 场次级（抖音整场报表）或分钟级（表格型） | 抖音后台「直播间详情页 → 整场数据下载」的多工作表报表直接上传即可：自动读 `基本信息`/`整体看板`/`流量分析-*` 汇总成场次；其它表格型 .xlsx 取行数最多的工作表按中文列名解析。注意该报表**没有分钟明细**，曲线/异常/峰谷/分层会是空态 |
| **官方开放平台** | 场次级（通常 T+1） | 抖音 OAuth2 client_token、快手 app_id+app_secret 签名；配置凭据后一键同步 |
| **抖店订单归因** | 订单级 → 归因成场次 | 抖店自用型应用（`app_key`/`app_secret`/`shop_id`，需企业主体与店铺强关联）：拉订单明细，按支付时间归因到场次，得到更权威的场次成交额与订单数；**不覆盖**平台上报的 GMV，两套口径并列，复盘页可见订单明细。罗盘直播报表本身没有 API（官方口径），仍走 .xlsx / 粘贴 |
| **粘贴表格** | 分钟级（以复制范围为准） | 在自己账号的罗盘/后台页面框选「表头 + 数据行」复制，粘进「数据接入 → 粘贴表格」即可；系统不访问页面、不存 Cookie |
| **手工录入** | 场次级 + 可选分钟行 | 没有导出文件时的兜底 |

> 默认安装**没有任何模拟数据**，界面上也不出现「模拟生成」入口：`config('collect.mock_enabled')` 为 `false`，安装器只有显式加 `--demo`（演示/培训用）才会写入 12 场模拟场次，且不会打开界面入口。生产环境请勿开启。

合规红线（系统内已固化提示，代码层面也做了限制）：

1. 只采本企业自有直播间；不采观众个人级数据（昵称/头像/手机号/地址/设备号）。
2. 不绕过任何鉴权：不逆向 `x-bogus`/`a_bogus`，不做模拟登录与高频抓取。
3. 数据不转售、不对外提供。
4. 浏览器通道默认关闭，开启需填写授权人/授权时间/授权范围，否则拒绝导入。

采集通道缺凭据时**直接报错并给出申请入口与所需权限**，绝不返回伪造数据。

### 免手工：几种「不用一条条录」的方式

| 方式 | 怎么做 | 适用 |
|---|---|---|
| **抖音后台整场报表（Excel）** | 罗盘/直播间详情页点「整场数据下载」拿到 .xlsx → 「数据接入 → 文件上传」选文件 + 填直播间 ID → 导入 | 只能看报表、拿不到 API 凭据。注意报表是场次级汇总，没有分钟曲线 |
| **官方接口定时同步** | 「数据源」页填抖音/快手凭据并启用 → 「数据接入」页点「同步全部已启用通道」，或挂 `php bin/sync.php --days=2` 到计划任务 | 已有企业资质与开放平台应用（拉到的场次级数据 T+1 自动入库并自动跑完分析链） |
| **抖店订单归因** | 「数据源」页填 `app_key` / `app_secret` / `shop_id` 并启用 → 同步（页面按钮 / `bin/sync.php --source=douyin_shop` / 计划任务） | 已拿到抖店自用型应用；要订单级成交明细，且想在复盘页看到具体订单 |
| **导出目录自动导入** | 官方后台点「导出」把 CSV 丢进 `storage/inbox/`，运行 `php bin/import_dir.php --dir=storage/inbox --watch` | 拿不到 API 凭据；仍是官方导出，零手工录入且不碰合规红线 |
| **页面复制粘贴** | 罗盘/后台直播明细页框选表格 → `Ctrl+C` → 「数据接入 → 粘贴表格」→ 填直播间 ID → 解析导入 | 没有导出权限、也拿不到 API 凭据，但页面上的数字看得见 |
| **第三方 CSV** | 直接把第三方工具导出的表传到「数据接入 → 文件上传」 | 需要分钟级明细 |

除纯场次级报表外，入库时都会自动补零并重算场次级聚合，首次打开该场次复盘页会补齐 11 步分析链，页面上直接看到结果。

---

## 5. 分析能力

数据处理链（`app/Services/Analytics/`），全部结果落 `analysis_run` 以便追溯：

1. **清洗**（Cleaner）：缺失补零/插值、异常值截断、去重、质量标记。
2. **特征**（Features）：平滑、动量、加速度、参与度、人均 GMV、滞后项、5/15 分钟均线、时段周期编码。
3. **异常检测**（Anomaly）：滚动基线 + Z 分数，识别断崖下跌、突增、零成交等；每条异常带基线值与方向。
4. **峰谷识别**（PeakFinder）：显著度 + 宽度约束的局部极值。
5. **时段价值分层**（Segmenter）：按在线/成交把直播切成高价值/中价值时段（三档阈值），输出每段占比、平均在线、平均 GMV。
6. **漏斗**（Funnel）：曝光/进入 → 商品点击 → 下单 → 成交。
7. **聚类**（Clusterer）：对场次做形态分群（流量型/成交型/长尾型等）。
8. **相关性**（Correlation）：在线人数、互动、点击、成交之间的 Pearson 相关系数与 p 值。
9. **回归**（Regression）：以互动/点击解释成交，输出系数与拟合优度。
10. **预测**（Forecaster）：基于历史同房间场次的在线人数预测，给出上下界、MAPE 与「是否优于基线」，历史不足时明确降级。

指标口径说明：

- **跳出率**平台不提供，系统用「人均停留时长 + 短停留占比（<10 分钟）」替代，界面上标注替代口径。
- **互动率**默认 =（评论+点赞+分享）/ UV，可在设置口径说明中查看。
- 转化率 = 下单数 / UV；点击率 = 商品点击数 / UV；RPM = GMV / UV × 1000。

---

## 6. AI 接口与直播总结

两条获取方式，同一套输出结构：

- **在线模式**：系统设置里填 provider（默认 OpenAI 兼容，如 DeepSeek/Qwen/OpenAI）、base_url、model、api_key。密钥用 AES-256-CBC 加密存库，页面只显示掩码，日志只记字符数不记密钥与全文。
- **离线模式**：不配 Key 也能用。内置规则引擎按同一 JSON 结构生成总结（健康分、评级、阶段复盘、亮点、风险、建议、预测），**离线与在线可随时切换，前端无差别**。

`ai_summary` 表保存每次结果（provider/model/tokens/latency/status），30 分钟内同输入自动复用缓存，可强制重算。AI 调用失败会自动回退离线总结（`offline=true`、`status=failed`、原因写入 `content_json._error`），不会让页面报错。

总结结构（`content_json`）：

```json
{
  "headline": "峰值 5.2 万、成交 128 万，综合评级优，中段掉人明显",
  "health": {"score": 86, "level": "优", "parts": {"peak": 28, "engage": 22, "convert": 21, "retain": 15}},
  "kpi": [{"name": "GMV", "value": "128.4 万", "delta": "+18.2%"}],
  "stage_analysis": [{"stage": "开场", "range": "第 0-19 分钟", "summary": "...", "verdict": "良好"}],
  "highlights": ["..."], "risks": ["..."],
  "recommendations": [{"action": "...", "owner": "运营", "expected": "..."}],
  "prediction": {"online": 48000, "range": "42000-54000", "confidence": "中"}
}
```

AI 追问（`/sessions/{id}/ai/chat`）：围绕单场数据多轮问答，支持对话 ID 续接，历史 30 条。

对外接口见 `docs/API.md`：`GET /api/v1/sessions`、`GET /api/v1/sessions/{id}/context`（给 AI 的结构化上下文）、`POST /api/v1/sessions/{id}/summary`、`POST /api/v1/sessions/{id}/chat`、`POST /api/v1/ingest`、`POST /api/v1/alerts/{id}/ack` 等，用 `Authorization: Bearer lk_xxx` 鉴权，按 scope（read/write/ai）授权。

---

## 7. 页面地图

| 路径 | 页面 | 要点 |
|---|---|---|
| `/` | 总览 | 近 30 天 KPI 与环比、流量走势、GMV 走势、平台占比、质量分、Top5 直播间、最近场次、最新告警 |
| `/sessions` | 场次复盘列表 | 平台/直播间/来源/关键词/日期筛选、列头排序、多选进入对比、分页、质量分、异常数 |
| `/sessions/{id}` | 单场复盘 | 首屏「一句话结论 + 健康分 + 3 条建议 + 数据等级」、锚点目录、在线曲线（异常标记）、成交互动、派生指标、质量环、掉人点、异常点可展开前后 10 分钟、漏斗、相关性热力图、时段分层（含挂钟时间）、下一场预测、复盘结论备注、AI 原文 |
| `/sessions/{id}/ai` | AI 复盘 | 生成/重算总结、一句话结论、健康分环、KPI 卡、Markdown 全文、追问对话、历史记录 |
| `/compare` | 多场对比 | 2–20 场横向对比 21 项指标、最优/最差高亮、分钟级自洽性校验、CSV 导出 |
| `/metrics` | 指标口径字典 | 17 个指标的定义/公式/来源/粒度/是否派生/可比性，含「口径约定」5 条 |
| `/ingest` | 数据接入 | 通道折叠卡（CSV/Excel、抖音、快手、授权导出 JSON）、CSV 模板下载与表头映射建议、**粘贴表格**（页面复制即导入）、手工录入（失败回填）、导入任务与失败原因 |
| `/ingest/jobs` | 导入任务 | 全量任务列表、按状态筛选、分页、错误摘要 |
| `/sources` | 数据源 | 凭据配置（加密存储）、健康度、上次成功/失败、凭据到期倒计时、自检留档、合规说明 |
| `/alerts` | 监控告警 | 事件（状态/级别/直播间筛选、单条与批量确认、备注、深链到分钟）、规则（支持限定直播间、保存前回测近 30 场） |
| `/reports` | 报告导出 | 单场可打印 HTML、单场 CSV、周期报告（直播间 + 区间）、导出记录 |
| `/users` | 用户管理 | 仅管理员：建号、改角色、停用、重置口令、角色权限对照 |
| `/account/password` | 修改口令 | 自助改密（首登强制） |
| `/settings` | 系统设置 | AI 配置与连通性测试、API 令牌（含到期）、运维操作、审计日志、运行日志下载 |

---

## 7.1 界面与主题

- **浅色为默认**（报表/打印/投屏更清楚），右上角月亮/太阳按钮切到**深色**（盯盘、夜班）。选择写入 `theme` Cookie，服务端直出 `<html data-theme>`，首屏不闪白；切换后图表自动重绘。
- 所有颜色是 CSS 变量令牌（`--bg / --panel / --line / --text / --brand / --ch-s1..s6 / --ch-grid / --ch-tip-*`），改主题只改 `public/assets/app.css` 里两段 `:root` 与 `html[data-theme="dark"]`。
- 图表是自研 SVG（`public/assets/charts.js`），颜色运行时从 CSS 变量读取；**只有 1 场数据时折线画参考线 + 数值标注**，**平台只有 1 个时环形图正常渲染**。
- 截图见 `docs/shots/v13-*.png`（浅色总览/场次列表/单场复盘/图表/AI/接入/报告/告警/对比/指标字典/设置/用户/登录 + 深色总览）。
- 安装向导四步截图：`docs/shots/v131-01-install-check.png`（环境检查）、`v131-02-install-db.png`（数据库）、`v131-03-install-admin.png`（管理员）、`v131-04-install-done.png`（完成并自动删除）、`v131-05-first-login-forced.png`（首次登录强制改密）。

---

## 8. 验收对照

需求基线见 `V1需求基线.md`（78 条验收标准）。关键项的落地位置：

| 验收组 | 主要落点 |
|---|---|
| AC-ING 采集 | `IngestController` + `app/Services/Collector/*`；`tests/collector_test.php`（198 断言） |
| AC-CLEAN 清洗 | `Analytics/Cleaner.php`；`metric_processed.is_filled/is_clipped/quality_flag` |
| AC-ANOM 异常 | `Analytics/Anomaly.php`；`anomaly_event` |
| AC-PEAK 峰谷 | `Analytics/PeakFinder.php`；`peak_valley` |
| AC-FCST 预测 | `Analytics/Forecaster.php`；`forecast_result`（含降级标注） |
| AC-SEG 分层 | `Analytics/Segmenter.php`；`segment_result` |
| AC-FUN 漏斗 | `Analytics/Funnel.php` |
| AC-CLUS/CORR/REG | `Clusterer.php` / `Correlation.php` / `Regression.php` |
| AC-UI 界面 | `app/Views/*` + `public/assets/*` |
| AC-SEC 安全 | 登录/角色 `Auth`、CSRF 全站、凭据 `Crypto`、令牌 `api_token`、审计 `Audit` |
| AC-EXP 导出 | `ReportController`（HTML 报告 + CSV，UTF-8 BOM） |
| AC-NFR 非功能 | 单页 < 400ms（本地实测）、无外部前端依赖、MySQL 5.7 兼容 |

自检命令：

```bash
php tests/analytics_test.php     # 分析链（309 断言）
php tests/collector_test.php     # 采集与入库（198 断言）
php tests/xlsx_test.php          # Excel 读取与抖音整场报表解析（33 断言）
php tests/shop_test.php          # 抖店订单同步与场次归因（45 断言）
php tests/ai_test.php            # AI 总结/追问/失败回退（70 断言）
php tools/smoke_v11.php          # 集成冒烟：登录/强制改密/安全头/13 个页面/权限矩阵/CSRF/粘贴/Excel/抖店/API（112 断言）
php tools/install_web_test.php --base=http://127.0.0.1:8097 --root=<解压目录> --db-name=live_insight_w  # 网页安装向导端到端（26 断言，需先起一个未安装的副本）
php tools/smoke_web.php          # v1.0 冒烟（历史保留）
php bin/doctor.php               # 环境与配置体检（0 通过 / 1 告警 / 2 阻断）
php bin/collect.php --self-test  # 采集通道自检（无凭据时给申请指引）
php bin/sync.php --json          # 官方接口同步（未配置凭据时提示如何配置）
php bin/import_dir.php --help    # 导出目录自动导入
php bin/upgrade.php --status     # 数据库结构版本
php tools/package.php            # 生成可安装 zip（不含 config.php / 日志 / 测试）
```

---

## 9. 定时任务（已在本机配好）

本机已创建两个 Windows 计划任务（均为当前用户运行，日志在 `storage/logs/`）：

| 任务名 | 频率 | 实际执行 | 日志 |
|---|---|---|---|
| `LiveInsightSync` | 每天 06:17 | `bin\sync_task.cmd` → `php bin/sync.php --days=2` | `storage/logs/sync.log` |
| `LiveInsightImportDir` | 每 10 分钟 | `bin\import_dir_task.cmd` → `php bin/import_dir.php --dir=storage\inbox` | `storage/logs/import.log` |

管理命令：

```bat
schtasks /query /tn "LiveInsightSync" /v /fo LIST
schtasks /run   /tn "LiveInsightSync"
schtasks /change /tn "LiveInsightSync" /st 07:30
schtasks /delete /tn "LiveInsightSync" /f
```

Linux 服务器等价写法：

```cron
17 6 * * * cd /path/to/live && php bin/sync.php --days=2 >> storage/logs/sync.log 2>&1
*/10 * * * * cd /path/to/live && php bin/import_dir.php --dir=storage/inbox >> storage/logs/import.log 2>&1
0 2 * * * cd /path/to/live && php bin/alerts.php --backfill=20 >> storage/logs/alerts.log 2>&1
```

`bin/sync.php` 退出码：`0` 全部成功（含「没有待同步数据源」）、`1` 有数据源失败、`2` 参数/数据库问题；加 `--json` 输出结构化结果，可直接接监控。

> 拿到抖音/快手凭据的申请路径见 `docs/APPLY-CREDENTIALS.md`。

---

## 10. 已知限制

1. 抖音/快手官方接口返回场次级聚合，通常 T+1；分钟级明细需 CSV 或第三方工具。
2. 官方接口的字段映射需拿到企业凭据后按实际返回校准（映射集中在 `mapResponse()`），当前以构造响应做了单测。
3. 平台不提供跳出率，已用「人均停留时长 + 短停留占比」替代并在界面标注。
4. 预测模型为轻量回归/均值外推，历史场次 <3 时自动降级并在界面说明，不做深度学习。
5. 单实例部署；多品牌数据隔离（基线 Q6）未在 V1 实现。
