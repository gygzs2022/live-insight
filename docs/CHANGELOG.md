# 更新日志

## v1.3.1（网页安装向导：不碰终端，装完自动删除）

### 新增

- **网页安装向导 `public/install.php`**（也可直接访问 `/install`）：四步完成安装，全程浏览器操作，不再需要命令行。
  1. **环境检查**：PHP 版本、`pdo_mysql / mbstring / openssl / json / session`（阻断项）与 `curl / fileinfo / zip`（提示项）、`storage/*` 与 `app/config/` 可写性、安装包完整性、HTTPS 提示，逐项给「通过 / 提示 / 阻断」。
  2. **数据库**：填主机/端口/库名/账号/口令 → 自动建库（不存在时）、执行 `database/schema.sql`、登记 `schema_version`、生成 `app/config/config.php`（随机 `secret_key` / `token_pepper`，`debug=false`，权限 600）。
  3. **管理员**：登录名、显示名、口令（≥8 位且字母+数字，禁弱口令/含账号名，与 `Security::checkPassword` 同规则）、可选「首次登录强制改密」；同时写入 5 条默认告警规则与 7 项默认设置。
  4. **完成**：展示登录入口与「接下来三件事」，并**自动删除 `public/install.php`**（Windows 下运行中的文件无法删除时，退化为改名移出到 `storage/tmp/install.php.removed-*`，并给出重试按钮）。
- **安装锁 `storage/install.lock`**：向导最后一步写入；此后即使 `install.php` 没被删掉，向导也会返回 **403「系统已安装」**，不会成为入侵入口。`bin/install.php`（CLI）装完同样写锁。
- 主入口在「未安装」时的提示页新增「打开网页安装向导」按钮（找不到 `install.php` 时才回退到命令行说明）。
- `bin/doctor.php` 新增 Web 暴露面检查：`install.php` 仍在 → 告警；`install.php` 存在但缺安装锁 → **阻断**。

### 变更

- `public/.htaccess` 增加 `RewriteRule ^install/?$ install.php`，Apache 下可用 `/install` 访问向导（Nginx 直接访问 `/install.php`）。
- 安装向导不复用 `app/bootstrap.php`（此时通常还没有 `config.php`，内核会拦截为「未初始化」页），只依赖 `app/Install/Installer.php` 的原生 PDO 实现；所有写操作带 CSRF 令牌，输出统一转义，错误文案只给可读原因、不回显口令。

### 修复

- 安装向导完成后跳转「完成」页会先写锁再渲染，导致完成页被自己的 403 分支拦截：改为「本次会话刚装完」时放行完成页，其余会话仍 403。
- 上述放行原本只看会话状态，若有人把 `install.php` 拷回来蹭同一浏览器会话仍能看到完成页：改为同时要求安装锁在 **15 分钟内**（`Installer::justInstalled()`），超窗口期一律 403。
- 「系统已安装」页的 403 状态码原本在输出 HTML 后才设置（无效）：改为渲染前设置。

### 测试

- 新增 `tools/install_web_test.php`（开发用，不进安装包）：用 cookie jar 驱动整条网页安装链路，**26 条断言全通过**——体检页、CSRF、建库建表、配置文件生成、管理员创建、安装锁、完成页、`install.php` 已删除、二次访问 404、登录页 200、`/api/v1/health` `db=up`、22 张表、默认规则/设置/结构版本。

## v1.3.0（界面重做：浅色专业风 + 深色盯盘 + 主题令牌）

### 新增

- **双主题视觉体系**：默认浅色（专业报表观感），右上角一键切换深色（盯盘/夜班）。所有颜色改为 CSS 变量令牌（`--bg / --panel / --line / --text / --brand / --ch-s1..s6` 等），组件不再写死色值；主题写入 Cookie 并由服务端直出 `<html data-theme>`，**首屏不闪白**（CSP 禁内联脚本，故不用 localStorage）。
- **图表全部令牌化**：`charts.js` 新增 `css()/pal()/gridColor()/axisColor()/textColor()/dimColor()/hoverColor()`，折线/柱/漏斗/热力图/tooltip 的颜色随主题实时切换；切换主题后自动重绘（`renderCharts()` 已抽成可重复调用的函数）。
- **单点/单分类兜底**：只有 1 场数据时折线画虚线参考线 + 数值标注（不再空白）；平台只有 1 个时环形图正常闭合（原来 `A` 弧端点重合导致圆环消失）。
- `app/Views/sessions/show.php` 成交/互动节奏拆成两张带小标题与单位的图（每分钟成交额「元」、评论/商品点击「条 / 次」），图例色号与图表系列对齐。
- 「数据源」「数据接入」的合规红线/警告提示改用 `.notice.danger` / `.notice.warn` 语义类，浅色下对比度合格。

### 修复

- **`bin/install.php` 在已有 `config.php` 时静默忽略 `--db-*` 参数**（会连到配置里的库并把演示数据写进去）：现在参数与配置不一致时直接报「参数冲突」并 `exit 2`，提示加 `--write-config` 或去掉参数。
- 场次列表数字列换行错位（`时长 / 峰值 / GMV / 停留` 被拆成两行）：`.table .num` 加 `nowrap`，来源列同步。
- `.field` 里的提交按钮被拉成整行宽（报告页「生成 HTML 报告」占满一行）：`.field > .btn { align-self:flex-start }`。
- 原生 `<input type="file">` 样式与设计系统不一致：补齐 `::file-selector-button` 样式。
- 登录页左侧品牌区与右侧表单之间出现生硬分界：改为品牌色径向渐变 + 底色渐变。

### 变更

- 侧栏 248px，选中项用左侧 2px 竖条 + 浅底；顶栏 60px + 半透明模糊；KPI 卡、表格、按钮、输入框、分页、Tabs 全部按同一套间距与圆角重绘。
- `docs/shots/` 新增 `v13-*` 系列截图（浅色总览/场次列表/单场复盘/图表/AI/接入/报告/告警/对比/指标字典/设置/用户/登录 + 深色总览）。

## v1.2.0（抖店订单归因通道）

### 新增

- **抖店订单归因通道（`douyin_shop`）**：官方明确「电商罗盘接口未开放」，但订单接口是开放的。新通道拉取店铺订单明细，按「支付时间落在场次开播到结束之间」归因到场次，得到比后台报表更细的成交数据。
  - 「数据源」页新增通道卡片（`app_key` / `app_secret` / `shop_id` 必填，另有 `room_id` / `days` / `orders_method` / `page_size` / `max_pages`），支持连通性自检、立即同步、加入「同步全部已启用通道」与 `bin/sync.php` 定时任务。
  - 新增 `shop_order` 表（`shop_id + order_id` 唯一，幂等）；`live_session` 增 `order_attr_count` / `order_attr_gmv` / `order_attr_at`，**不覆盖**平台上报的 `gmv` / `order_count`，两套口径并列。
  - 场次复盘页在存在归因数据时显示「订单明细（抖店订单归因）」卡：归因订单数、归因成交额、场次上报 GMV、最近归因时间 + 最近 10 笔明细。
  - 新增 `app/Services/Shop/ShopApiClient.php`（签名 `md5(secret + 按 key 升序拼接 + secret)`、自用型 `authorization_self` 换 token、token 加密缓存并临期刷新、订单多键字段归一化）、`app/Services/Shop/ShopOrderSync.php`（同步 + 归因 + 明细查询）、`app/Services/Shop/DouyinShopChannel.php`（配置字段与自检元数据）。
  - SSRF 白名单新增 `openapi-fxg.jinritemai.com` / `openapi.jinritemai.com`；错误信息只回显平台错误码与简短消息。
  - 新增 `tests/shop_test.php`（45 项断言：签名、字段归一化、缺凭据不伪造数据、同步新增/更新/幂等、归因金额、接口错误与网络失败路径）。

### 变更

- `bin/upgrade.php` 支持 `tables` 键（按 `information_schema.tables` 幂等建表），升级不再是「只能 --reset」。
- 新增迁移 `database/migrations/002_shop_order.php`；`database/schema.sql` 同步（新库一次到位）。
- 回归门禁：`tools/smoke_v11.php` 断言数 97 → **112**（新增抖店通道配置与卡片段）。

## v1.1.3

### 新增

- **Excel（.xlsx）报表导入**：「数据接入」页的文件上传通道现在同时接受 `.csv / .txt / .xlsx`（`.xls` 会提示另存为 .xlsx）。
  - 抖音后台「直播间详情页 → 整场数据下载」导出的多工作表报表可直接上传：系统自动识别 `基本信息`（直播时间/时长/达人昵称）、`整体看板`（观看人数/平均在线/最高在线/商品点击/人均观看时长/新增粉丝）、`流量分析-流量转化`（进入人数→UV）、`流量分析-渠道分析` 的「整体」行（用户支付金额→GMV、成交订单数），组装成场次级载荷入库。
  - 其它表格型 `.xlsx`：取行数最多的工作表转成 TSV，复用 CSV 通道的中文列名映射。
  - 表格里没有直播间 ID，上传时填一次（罗盘链接的 `live_room_id`）即可；直播间名称/主播/场次标题可留空自动生成。
  - 新增 `tests/xlsx_test.php`（33 项断言：读取器、报表映射、缺 ID 报错、非 xlsx 不误判、空表不抛异常）。
- **报表不含分钟明细时的可读性**：纯场次级导入会明确提示「没有分钟级明细，曲线/异常/峰谷/分层为空」，AI 总结也据此改写文案。

### 修复

- **纯场次级导入时长与质量分为 0**（`app/Services/SessionIngestor.php`）：没有分钟行时原来只重算比率，`duration_sec` 落 0、`quality_score` 落 0，详情页显示「0 分钟 / 质量 0」。现在时长按 `payload.session.duration_sec`（报表的「直播时长」）→ 起止时间差兜底；质量分改为「字段完整度」（60–100）。
- **`duration_sec` 被载荷归一化丢弃**（`app/Services/Collector/Support.php`）：`SESSION_FIELDS` 补 `duration_sec`，否则采集器给的时长到不了入库层。
- **0 成交被写成「数据不足」**（`app/Services/Ai/RuleSummary.php`）：`uv>0` 说明平台确实报了这场的数据，此时 0 元 / 0 单 / 0.00% 是真实数值，不再显示「数据不足」；没有分钟明细时峰值亮点也不再说「第 0 分钟（）」。
- `/ingest/csv` 的 MIME 校验只对文本文件生效；`.xlsx` 改以 zip 结构（`xl/workbook.xml`）判定，避免被当成非法上传拒绝。

### 变更

- 回归门禁：`tools/smoke_v11.php` 断言数 82 → **97**（新增 xlsx 上传链路 9 条 + 3 条页面/清理断言）。`bin/doctor.php` 增检 `zip` 扩展。

## v1.1.2

### 新增

- **粘贴表格导入**（`POST /ingest/paste`）：「数据接入」页新增第 3 张卡片。在自己账号的抖店罗盘 / 快手小店后台框选「表头 + 数据行」复制，粘贴进来即可入库；复用 CSV 通道的解析器（TSV / CSV / 中文表头别名一致）。系统不访问任何页面、不保存 Cookie，输入仅为使用者粘贴的文本。文档见 `docs/DATA-SOURCES.md` §0.2。

### 修复

- **分钟模式的场次级数字列被丢弃**（`app/Services/Collector/CsvCollector.php`）：官方后台导出的「观看人次 / 访客数 / 人均停留 / 累计点击人数 / 礼物价值」是每行重复的场次级数字，原来只在「纯场次汇总模式」下读取；分钟模式下这些列被忽略，导致 `uv=0` → 转化率、点击率恒为 0。现两类模式都会收取（逐分钟字段仍以序列为准）。
- `tools/smoke_v11.php` 修正 `fetch()` 解构错误（把响应体当响应头读，导致拿不到 `Location`），并新增 10 条粘贴导入断言（首行 UV / 人均停留 / 转化率 / 明细条数 / 详情页可见 / 单行无表头被拒且不产生场次）。

### 变更

- 回归门禁：`tools/smoke_v11.php` 断言数 72 → **82**。

## v1.1.1（去模拟数据）

> 目标：生产起点干净——系统里不再有「模拟数据」这个概念。

### 破坏性变更
- **安装器默认不写入任何演示/模拟数据**：`bin/install.php` 装完是 0 场次的干净库；需要演示数据必须显式加 `--demo`（旧的 `--no-demo` 参数已无效，加了也不影响）。
- **界面不再出现「模拟生成」入口**：`collect.mock_enabled` 默认 `false`，`IngestController::collectors()` 过滤掉 mock 通道，POST `/ingest/mock` 直接拒绝并提示「生产系统只接受官方接口、授权导出与 CSV/手工录入」。
- 数据接入页重排为「CSV 上传 / 手工录入」两段（编号自动顺延），通道数从 5 变 4（CSV / 抖音 / 快手 / 授权导出）；总览空态文案改为引导配置平台接口或上传 CSV，不再提演示数据。

### 新增
- `bin/install.php --demo`：仅演示/培训环境生成 12 场模拟场次。
- `tools/purge_demo.php [--dry-run|--yes]`：清理 `source='mock'` 的场次及其全部关联记录，并顺带清理「场次已不存在」的悬空导入任务。
- 冒烟脚本改为自建 csv 夹具（不再依赖模拟通道），跑完自动清理。

### 其它
- `docs/README.md`、`docs/INSTALL.md`、`docs/DATA-SOURCES.md`、`docs/QUALITY-GATE.md` 同步更新通道说明与命令。
- 当前库已清空模拟场次：0 场 / 0 直播间 / 0 任务。

### 修复
- **CSV 上传后直播间被写成 `room-001`**：上传时把采集器 `sampleConfig()` 的示例身份字段当成了配置，且 `CsvCollector::parse()` 里配置优先于文件列 → 真实 `room_id`/`直播间名称`/主播被占位值覆盖。现在身份字段以文件列优先、配置仅作兜底，上传入口只继承 `encoding/delimiter/on_error` 三个结构默认值。
- 已删除模拟场次后残留的「场次不存在」导入任务由 `tools/purge_demo.php` 一并清理（幂等，可反复执行）。
- 场次列表「来源」筛选项去掉「模拟数据」，`browser` 统一显示为「授权导出」。

## v1.1.0（安全与交付版本）

> 目标：从「能演示」升级为「可安装、可交付、无已知高危漏洞」。

### 安全（破坏性变更）
- **默认口令全部移除**：安装器不再创建 `admin/admin123`、`operator/operator123` 等账号。管理员口令由安装者设置或随机生成并只显示一次；演示角色账号随机口令；全部账号首次登录**强制改密**。
- **登录页不再展示任何明文口令**；新增「账号由管理员分配」提示。
- 新增 `app/Core/Security.php`：安全响应头（CSP / X-Frame-Options / nosniff / Referrer-Policy / Permissions-Policy / HSTS）、口令策略校验、登录限流、trace_id。
- `Crypto` 升级为 **AES-256-GCM**（v2 格式，带完整性校验），密钥缺失直接拒绝加解密；旧 v1（CBC）密文仍可读取。
- 会话加固：`SameSite=Strict`、HttpOnly、HTTPS 下 Secure、2 小时空闲超时、登录后换发 Session ID、CSRF 令牌随登录轮换。
- 错误处理脱敏：对外只返回错误编号 `trace_id`，SQL/路径/堆栈只进日志；本机 debug 模式才显示细节。
- 采集层防 SSRF：主机白名单 + 禁止私网/回环/保留地址 + 禁用非 HTTP 协议 + 禁用跨协议重定向；平台响应错误只提取 `message` 字段，不回显原始报文。
- CSV 导入路径限制在 `storage/` 内（realpath 校验），错误信息不泄露绝对路径。
- API 令牌：只接受 `Authorization: Bearer`（移除 `?api_key=`）、哈希改为 HMAC-SHA256 + pepper、支持过期与启停、过期自动失效并审计。
- 权限收紧：`operator` 不再能修改平台凭据；`analyst` 增加 `ingest`；设置页细分为 view/write/token/maintenance/audit；AI 对话页要求 `ai` 权限；API 过滤软删除数据。
- 所有 `bin/*.php`、`tools/*.php` 增加 CLI 守卫（Web 访问 404）；新增根目录与 `public/` 的 Apache/IIS 防护配置。
- 新增 `login_attempt` 表与 `schema_version` 表；新增 `app_user.must_change_password/password_changed_at`、`api_token.expires_at/created_by`、`live_session.data_grade/review_note/reviewed_*/deleted_*`、`alert_rule.room_id`、`alert_event.ack_*`、`data_source.last_ok_at/expires_at`。

### 功能
- 新增「多场对比」（2–20 场）：指标横向对比、差异高亮、CSV 导出。
- 新增「周期报告」：直播间 + 起止日期生成可打印 HTML（含数据缺口声明、异常清单、最强/最弱场）。
- 新增「指标口径字典」页（`/metrics`），修复页脚死链；覆盖 13 个核心指标的定义/公式/来源/粒度/是否派生/可比性。
- 新增「用户管理」与「修改口令」页（管理员建号、改角色、重置口令）。
- 单场复盘页：AI 结论与健康分上移首屏、异常点可展开前后 10 分钟对比、时段分层显示挂钟时间、新增「复盘结论」备注、删除改软删除。
- 数据接入页：所有表单补齐 CSRF 字段（修复 419 阻断）、通道卡片可折叠、任务状态中文化、失败原因可展开、CSV 表头不匹配给映射建议并可下载模板、手工录入失败保留已填内容。
- 数据源页：健康度徽标、上次成功/失败时间、凭据到期倒计时、自检结果持久化。
- 告警中心：级别与状态中文化、规则支持指定直播间、规则保存前可回测近 30 场命中次数、批量确认、确认备注、深链到分钟。
- 报告：打印样式（分页、表头重复、坐标轴刻度）、导出记录可追溯。
- 新增 `bin/doctor.php` 环境体检、`bin/upgrade.php` 迁移、`tools/package.php` 打包。

### 交付
- 新增 `docs/INSTALL.md`（Windows/Linux/宝塔/IIS 安装、定时任务、备份、升级、FAQ）。
- 新增 `docs/SECURITY.md`（威胁模型、控制清单、上线检查表、密钥轮换）。
- 新增 `deploy/nginx.conf.sample`、`public/web.config`、`public/.htaccess`、根目录 `.htaccess`。
- 打包脚本白名单收录，**绝不包含** `app/config/config.php`、日志、上传缓存、`tools/`、`tests/`。

### 修复
- 修复 `Segmenter` 插入占位符数量不匹配导致分层结果未落库。
- 修复相关性查询只认 `correlation` 而实际写入 `corr`，导致页面「暂无相关性结果」。
- 修复互动率分母误用峰值在线（曾显示 409%），改为 UV。
- 修复 CSV 只有「时间」列无「分钟」列时全部行被判定重复。
- 修复 AI/摘要接口在 JSON 为空时报 `null` 下标错误。
- 修复报告下载对绝对 URL 的拼接错误；`/settings` 历史日志误触发冒烟断言。
- 修复在**全新解压目录**（无 `config.php`）下运行 `bin/doctor.php` 时报 `Call to undefined function config()`：安装模式提前加载 `helpers.php`，缺配置时给出「尚未安装」提示而不是数据库报错噪音。
- 修复 `Db::pdo()` 在缺配置时读取 `null` 数组下标产生 PHP Warning，改为明确提示「数据库尚未配置」。
- 修复安装收尾自检读取 `Db::stats()['tables']` 不存在的键（安装器在最后一步中断）。
- 修复 CSV 采集的「仅限 storage 目录」限制误伤命令行测试：CLI 下额外允许系统临时目录，Web 请求不受影响。
- 修复演示数据安装后 AI 复盘为空：安装器现在为每场演示数据预生成离线 AI 复盘。

## v1.0.0（首个可运行版本）
- PHP 8.1 + MySQL 5.7 自建 MVC；9 个业务页面 + REST API。
- 10 步分析链：清洗 → 特征 → 异常检测 → 峰谷识别 → 聚类 → 回归 → 漏斗 → 相关性 → 时段分层 → 下一场预测（含告警评估）。
- 四条数据通道：模拟、CSV、抖音开放平台、快手开放平台（+ 授权导出 JSON，默认关闭）。
- AI 复盘：离线规则模式 + OpenAI 兼容在线模式，含追问、异常归因、30 分钟缓存。
- 报告：单场 CSV / 可打印 HTML；数据接入与数据源管理；告警规则与事件；审计日志。
