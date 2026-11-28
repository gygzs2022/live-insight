# 质量门禁与工单流转（轻量可执行版）

> 适用：`D:\AIreport\live`（直播数据洞察，PHP 8.1 + MySQL 5.7，**无 git 仓库**，单人交付为主）
> 定位：**只定义流程与模板**，不新增代码。全套动作以"一个人 + 一条命令 + 一张表"为上限。
> 本文件所有命令均在当前机器可执行；括号内为 2026-11-15 实测的基线事实。

---

## 0. 三条铁律与本机事实基线

### 0.1 铁律

| # | 铁律 | 违反的后果 |
|---|---|---|
| 1 | **没有工单号，不改一行**（工单号即本次变更的唯一标识：`DEF-YYYYMMDD-nn`） | 三个月后没人说得清"这个改动是为谁做的" |
| 2 | **没有证据，不算修好**（命令输出 / 截图 / SQL 计数，三者至少一项留档） | "我本地是好的"成为唯一结论，回归必然返工 |
| 3 | **门禁不绿，不发布**（且只认**本次运行**的输出，不认历史日志） | 旧日志全绿 ≠ 本次可发 |

### 0.2 本机事实基线（2026-11-15 核对）

| 项 | 值 | 对流程的意义 |
|---|---|---|
| 版本控制 | **无 `.git`** | 变更留痕只能靠「包版本 + 文件清单 + 证据目录」，见 §5.4 |
| PHP | `D:\AIreport\runtime\php\php.exe`，PHP 8.1.34 | 所有命令用此解释器，或把该目录加入 PATH |
| 数据库 | `127.0.0.1:3307` / `live_insight` / MySQL 5.7.44（注意端口 **3307**，不是 3306） | 测试与业务**同库**，必须靠"业务行数不变"证明未污染 |
| Web | `127.0.0.1:8080` 已监听（`php -S ... -t public`） | `tools/smoke_web.php` 依赖它，未启动则该项直接判红 |
| 业务数据快照 | `live_room=5`、`live_session=14`、`metric_fact=1493`、测试残留 `0` | 回归前后必须一致（§2.4 不变式） |
| 最近一次测试记录 | `storage/logs/analytics_test.txt`：296 通过 / **5 失败**（19:39）；`ai_test.txt`：61/61 通过（19:40） | **当前门禁是红的**；这两份是历史日志，**不能当成本次门禁证据** |
| 文档缺失 | `docs/ops/`（备份恢复手册）不存在 | 备份演练项只能挂 S 级，或先补手册 |

> 说明：`tests/collector_test.php`（声明 198 断言）、`tools/smoke_web.php`（声明 43 断言）本次未复跑，不宣称其状态。

---

## 1. 缺陷工单模板

### 1.1 存放与编号

- 一单一个文件：`docs/tickets/DEF-20261115-01.md`；索引一张表：`docs/tickets/index.csv`（表头见附录 A）。
- 编号规则：`DEF-` + 发现日期 + 当日序号。**编号不复用、不回收**，撤销的单保留并标"不修"。
- 缺陷池与"已知限制"分离：`docs/KNOWN-LIMITATIONS.md` 里的条目**不是缺陷**，不占用工单号；但发布说明必须公开。

### 1.2 模板（复制即用，六个必填字段不可省）

```markdown
# DEF-20261115-01 单场页筛选后 KPI 不更新（需刷新才正确）

- 状态：新建 | 严重度：S2 | 发现时间：2026-11-15 20:10 | 发现人：<自测/运营>
- 影响版本：PKG-1.0.0 | 关联需求：V1-D06（无对应需求则写"无，纯缺陷"）
- 归属域：页面与权限（分析链 / 采集入库 / AI / 页面与权限 / 导出 / 部署运维）

## 1) 现象（What）
- 一句话：/sessions 列表切换平台筛选后，顶部 KPI 仍是上一组数字。
- 预期：筛选后 1 秒内更新（V1-D06）。
- 实际：必须 F5 才更新。
- 范围：3/3 复现；仅列表页，单场详情页正常。

## 2) 复现（How）
前置：PKG-1.0.0；admin 登录；库内 ≥2 场（当前 14 场）。
1. 打开 /sessions
2. 平台选"抖音" → 再选"快手"
3. 看顶部 KPI
结果：KPI 不变；F5 后正确；控制台无报错；Network 无新请求（关键线索）。

## 3) 影响面（Blast radius）
- 用户与场景：运营（R1）每日首屏，1/9 页面
- 数据：不写库、不丢数据、不污染历史
- 触发条件：仅前端筛选（后端 API 正常）
- 是否阻断发布：否（有绕行：刷新），但属 S2，本版本内必修
- 同类风险页：/alerts、/reports 的前端筛选需一并看

## 4) 严重度（判定见表 1-1）
S2 —— 主流程可用但结论错或必须绕行；不阻断发布，但未关闭不发版。

## 5) 证据（Evidence，缺此段即退回"新建"）
- 截图：docs/evidence/PKG-1.0.0/DEF-20261115-01-before.png
- 命令与输出（原样粘贴，不裁剪）：
  - `php tools/smoke_web.php http://127.0.0.1:8080` → PASS 43 / FAIL 0（证明后端正常，问题在前端）
- 数据快照：`live_session=14`（2026-11-15 20:12）
- 环境：PHP 8.1.34 / MySQL 5.7.44 / 127.0.0.1:8080

## 6) 修复与验收（Fix & Accept）
- 根因（修复后回填，一句 + 文件:行）：app/Views/sessions/index.php:88 缺 change 事件绑定
- 改动清单（无 git，用文件 + md5）：app/Views/sessions/index.php（md5 前 → 后）
- 修复包版本：PKG-1.0.1
- 回归命令（本节即回归判据，必须可复跑）：
  - R1：`php tools/smoke_web.php http://127.0.0.1:8080` → exit 0
  - R1：`php tests/analytics_test.php` → exit 0（筛选涉及统计口径）
  - 人工：3 组筛选组合各 1 次，KPI 与 F5 后数值一致
- 通过判据（可核验）：上述全绿 + after 截图 + 业务行数 14/1493 不变
- 回归人 / 时间：
- 关闭条件：证据齐全 + 状态流转到"关闭" + 索引 CSV 已更新
```

### 1.3 表 1-1 严重度判定（先判"是否阻断"，再判"多急"）

| 级别 | 判据（任一命中） | 典型例子 | 响应 | 阻断发布 |
|---|---|---|---|---|
| **S1 致命** | 数据丢失/写错或重复；越权；密钥/口令泄露；安装即失败；核心页 500 且无绕行 | 导入把 `metric_fact` 写出重复行；viewer 能删场次 | 立即 | **是** |
| **S2 严重** | 主流程可用但**结论错**或**必须绕行**；跨 3+ 页面；影响运营每日动作 | KPI 不更新需刷新；导出缺列 | 当版本内 | **是** |
| **S3 一般** | 单页/单场景、有明确绕行、不影响结论 | 空数据场次占位文字截断 | 下个版本 | 否（登记即可） |
| **S4 轻微** | 文案、样式、日志措辞 | 提示语错别字 | 批量处理 | 否 |

> 单人项目的常见错误：把"我不知道原因"写成 S1。**严重度只看影响，不看修复难度**；难度写进"影响面-是否阻断"的备注。

---

## 2. 状态流转（新建 → 确认 → 修复 → 回归 → 关闭）

### 2.1 状态机

```
             ┌──────────── 打回（回归失败，回归次数 +1）────────────┐
             ▼                                                     │
  新建 ──► 确认 ──► 修复 ──► 回归 ──► 关闭                         │
             │                  └──────────────────────────────────┘
             └──► 关闭(不修)：必须写理由 + 转 KNOWN-LIMITATIONS
  关闭 ──► 复现 ──► **新建一条**（引用原单号，不原地重开，保留历史）
```

### 2.2 各状态的准入 / 准出 / 产物 / 时限

| 状态 | 准入（谁、满足什么才能进） | 必须产出 | 准出去向 | 时间盒（单人） |
|---|---|---|---|---|
| 新建 | 任何人观察到异常 | 六字段填全（现象/复现/影响面/严重度/证据/修复验收） | 确认 | 当天 |
| 确认 | 六字段齐全 | ①亲自复现 1 次 ②定严重度 ③定归属域 + 目标包版本 ④决定"修/不修" | 修复 或 关闭(不修) | 24h 内 |
| 修复 | 归属域明确、版本已定 | ①最小改动 ②自测 ③改动清单（文件+md5）④根因一句话 ⑤新的包版本号 | 回归 | 按严重度（S1 当天 / S2 本版本） |
| 回归 | 修复完成 | ①跑 §2.3 的 R1+R2 组合 ②判据逐条打勾 ③原始输出存档 ④业务行数不变核对 | 关闭 或 打回修复 | 当天 |
| 关闭 | 回归全绿 | ①证据归档到 `docs/evidence/<包版本>/` ②索引 CSV 更新 ③严重度 S1/S2 需附"为什么不会再犯"一句话 | — | 当天 |

**卡点只有两个**：进"修复"必须有根因方向（不许"先试试"），出"回归"必须全绿（不许"看着像好了"）。

### 2.3 回归必须跑的命令组合（R1 / R2 / R3）

#### 前置条件（每次回归都成立）

1. `D:\AIreport\runtime\php\php.exe` 可用；工作目录 `D:\AIreport\live`。
2. MySQL `127.0.0.1:3307 / live_insight` 可连。
3. Web 已启动：`php -S 127.0.0.1:8080 -t public`（`smoke_web.php` 必需）。
4. **跑前快照**（任一客户端执行，记下三个数，今天基线是 `5 / 14 / 1493`）：

```sql
SELECT (SELECT COUNT(*) FROM live_room)    AS rooms,
       (SELECT COUNT(*) FROM live_session) AS sessions,
       (SELECT COUNT(*) FROM metric_fact)  AS facts;
-- 排除测试房间后的业务口径（更严格，用它判断"污染"）
SELECT COUNT(*) FROM live_session s JOIN live_room r ON r.id = s.room_id
WHERE NOT (r.room_id LIKE 'test-%' OR r.room_id LIKE 'mock-%'
        OR r.room_id LIKE 'smoke-%' OR r.room_id LIKE 'demo-cli-%');
```

#### R1 单域回归（缺陷修复后立即跑：本域 1 条 + 通用 1 条）

| 归属域 | 命令 | 期望 |
|---|---|---|
| 分析链 | `php tests/analytics_test.php` | exit 0（**exit 3 见 §2.5**） |
| 采集入库 | `php tests/collector_test.php` | exit 0 |
| AI | `php tests/ai_test.php` | exit 0 |
| 页面/权限/API/导出/安全 | `php tools/smoke_web.php http://127.0.0.1:8080` | exit 0，PASS/FAIL 计数留档 |

#### R2 标准回归（**「回归」状态必跑**，一条命令跑完，复制即用）

```powershell
cd D:\AIreport\live
$PHP='D:\AIreport\runtime\php\php.exe'; $BASE='http://127.0.0.1:8080'
& $PHP tests\analytics_test.php;      $a=$LASTEXITCODE
& $PHP tests\collector_test.php;      $c=$LASTEXITCODE
& $PHP tests\ai_test.php;             $i=$LASTEXITCODE
& $PHP tools\smoke_web.php $BASE;     $s=$LASTEXITCODE
& $PHP tools\cleanup_residue.php --dry-run; $r=$LASTEXITCODE
"R2 => analytics=$a collector=$c ai=$i smoke=$s residue=$r"
```

判定：`analytics/collector/ai/smoke` 全为 `0`，且残留输出为 **"没有需要清理的直播间。"**
（残留 ≠ 0 说明测试自清失败，属**工具缺陷**，同样要开单，不允许"手动删掉就过"。）

#### R3 发布回归（R2 全绿后再加这 8 项，见 §3 门禁表逐条勾选）

```powershell
& $PHP bin\collect.php --self-test                     # 通道自检：无凭据必须报错并给申请入口
& $PHP bin\sync.php --json                             # 退出码 0 全部成功 / 1 有源失败 / 2 参数或库问题
& $PHP bin\import_dir.php --help                       # 帮助可读、参数正确
# 大版本才做：全新库安装演练（见 §3 G0-2，需临时指向 live_insight_gate）
& $PHP bin\install.php            # 默认不导入任何模拟数据；演示环境才加 --demo
```

### 2.4 数据不变式（单人 + 同库开发下最重要的一条）

回归**在业务库上跑**，因此必须证明"测试没碰业务数据"：

- 跑前跑后各做一次 §2.3 快照，两次数值一致才算通过。
- 允许变化的只有 `test-% / mock-% / smoke-% / demo-cli-%` 房间及其级联数据，且**跑完必须归零**。
- 若基线本身在变（例如正在补录真实场次）：先在工单"证据"里写明"本次运行期间新增 1 场真实数据"，再比对差值，不许直接放过。

### 2.5 退出码语义（判红/判绿的唯一依据）

| 退出码 | 含义 | 处理 |
|---|---|---|
| `0` | 全部通过 | 绿 |
| `1` | 存在失败/断言不通过 | **门禁红**，不许关闭工单 |
| `3` | 仅 `analytics_test.php`：环境冲突（有其他进程/重置脚本清掉了测试数据），结果**作废** | 重跑一次；连续 2 次 `3` 视为阻塞，先查并行任务再谈缺陷 |

补充：`smoke_web.php` 在"库内无场次"时会提前 `exit 1`（不是功能失败）——先确认 `live_session > 0` 再判红。

### 2.6 回归记录格式（一行一条，进索引或工单备注）

```
2026-11-15 20:40 | DEF-20261115-01 | PKG-1.0.1 | R1+R2 | analytics=0(301/0) collector=0(198/0) ai=0(61/0) smoke=0(43/0) residue=0 | biz 5/14/1493 不变 | 回归人:<me>
```

---

## 3. 发布门禁清单（G0–G5，逐条勾选；任一红 = 不发布）

> 使用方式：每次发布复制本节到 `docs/evidence/PKG-<版本>/RELEASE-GATE.md`，逐条填 ✅/❌/豁免，末尾签名+日期。

### G0 环境与安装（阻断）

| # | 检查项 | 判定方式 | 证据 |
|---|---|---|---|
| G0-1 | 环境自检六项全绿：PHP≥8.0 / pdo_mysql / mbstring / json / storage 可写 / 时区 Asia/Shanghai | `php bin/install.php` 输出六项全绿；故意删一个扩展重跑必须变红并给修复提示 | 终端输出 |
| G0-2 | 全新库可安装并 5 分钟内登录 | **大版本必做**：临时把 `app/config/config.php` 的 `db.database` 指向一次性库 `live_insight_gate`，跑 `php bin/install.php`（默认不装模拟数据），完成登录后**立即还原**并核对还原 diff | 两次 install 输出 + 配置还原截图 |
| G0-3 | 两条计划任务存在且下次运行时间正确 | `schtasks /query /tn "LiveInsightSync" /v /fo LIST`、同 `LiveInsightImportDir` | 输出 |
| G0-4 | `storage/{logs,imports,exports,inbox,reports,uploads}` 可写 | 各写入 1 个文件并删除 | 截图 |

> G0-2 是**唯一需要碰配置文件**的步骤，必须单独做、单独留 diff；日常小版本可降级为 S 级并写豁免单（§3.7）。

### G1 自动化（阻断）

| # | 检查项 | 判定方式 | 证据 |
|---|---|---|---|
| G1-1 | `tests/analytics_test.php` 绿 | exit 0（`3` 按 §2.5 重跑） | 输出 |
| G1-2 | `tests/collector_test.php` 绿 | exit 0 | 输出 |
| G1-3 | `tests/ai_test.php` 绿 | exit 0 | 输出 |
| G1-4 | `tools/smoke_web.php` 绿 | exit 0，PASS=总断言数 | 输出 |
| G1-5 | 测试残留为 0 | `php tools/cleanup_residue.php --dry-run` → "没有需要清理的直播间。" | 输出 |
| G1-6 | 业务数据零损伤 | §2.3 快照前后一致（今天基线 5/14/1493） | 两次 SQL 输出 |
| G1-7 | 断言计数与文档一致 | README 声明 vs 本次实际：**已知不符**（ai 声明 70、实测 61；analytics 声明"300+"）→ 发布前必须把 README 改成实测值 | 修改前后截图 |

### G2 安全（阻断，**不接受豁免**）

| # | 检查项 | 判定方式 |
|---|---|---|
| G2-1 | 默认口令已改（admin/operator/analyst/viewer 四个 `*123`） | 逐个用旧口令登录必须失败；对外实例必须做 |
| G2-2 | `app/config/config.php` 不进交付包（含库口令与 `secret_key`） | 交付清单里只允许 `config.sample.php`；包内 `Select-String -Path <包>\**\config.php -Pattern 'password'` 应无命中 |
| G2-3 | 站点根仅 `public/`，`storage/`、`app/` 不可直接访问 | 直接请求 `http://127.0.0.1:8080/../app/config/config.php` 等 3 个 URL 均非 200 |
| G2-4 | CSRF 全站生效 | 人工：复制一个 POST 表单去掉 `_csrf` 提交 → 必须被拒（smoke 已覆盖大部分） |
| G2-5 | 令牌 scope 生效 | 用 `read` 令牌 POST 写接口 → 403；错误令牌 → 401（smoke 覆盖） |
| G2-6 | 凭据只显掩码，日志不含密钥/全文 | 「数据源」页截图；`Select-String -Path storage\logs\app-*.log -Pattern 'sk-|api_key='` 无命中 |
| G2-7 | 登录失败锁定/限流 | **当前疑似缺失**（见 `docs/REVIEW-V1-需求基线复核.md` §0 第 4 条：登录仅 CSRF + 空值校验 + `Auth::attempt`，无失败计数）→ 先实测 10 次错密码是否被限流；二选一：本次实现，或写入 `KNOWN-LIMITATIONS.md` 并在发布说明明示；**对外网实例必须实现** |
| G2-8 | 上传白名单与大小限制 | 传 `.php`/`.exe` 改名 CSV 必须被拒；超大文件有明确提示 |
| G2-9 | 关键动作有审计（登录、改凭据、删场次、导出） | 各做 1 次，`audit_log` 表新增 4 行 |

### G3 性能（阻断阈值 + 抽样方法）

| # | 检查项 | 判定方式 | 通过线 |
|---|---|---|---|
| G3-1 | 首页 / 列表 / 单场详情响应 | 各 3 次取中位数（浏览器 Network 或 `Measure-Command { curl.exe -s -o NUL <url> }`，登录态下） | <400ms（慢机可放宽到 800ms 并登记） |
| G3-2 | 10 万行 CSV 导入 | 计时 + 导入前后 `metric_fact` 行数差 = 文件行数 | ≤60s |
| G3-3 | AI 不可达时的回退 | 填一个不可达 `base_url`，超时上限内返回离线总结 | ≤30s，`offline=true`，无异常页 |
| G3-4 | 零外部前端依赖 | `public/assets/` 无 CDN 引用 | 目视 + 断网打开页面正常 |

### G4 数据与合规（阻断）

| # | 检查项 | 判定方式 |
|---|---|---|
| G4-1 | 浏览器通道默认关闭，开启需授权人/时间/范围 | 「数据源」页截图；未填授权时导入被拒 |
| G4-2 | 缺凭据必须报错并给申请入口，**绝不返回伪造数据** | `php bin/collect.php --self-test` 输出 |
| G4-3 | 导出 CSV 带 UTF-8 BOM，导出有记录 | 下载文件 + 「报告导出」页记录 |
| G4-4 | 不采集观众个人级数据 | 抽查 1 个 CSV 模板与 1 条入库记录字段 |

### G5 交付物与可追溯（阻断）

| # | 检查项 | 判定方式 |
|---|---|---|
| G5-1 | 包版本号 + 交付清单 manifest（文件路径 + md5） | `docs/evidence/PKG-<版本>/MANIFEST.txt`，抽查 5 个文件 md5 一致 |
| G5-2 | `docs/README.md` 的自检命令逐条可跑（8 条） | 逐条执行，全绿 |
| G5-3 | 备份 + 恢复演练各 1 次，恢复后 `live_session`/`metric_fact` 计数一致 | 记录写入 `docs/ops/restore-drill.md`（**该手册当前不存在，G5-3 现为 S 级**，见 §3.7） |
| G5-4 | 缺陷池清零：无"新建/确认/修复/回归"态的 S1/S2 | `docs/tickets/index.csv` 过滤结果 0 行 |
| G5-5 | 已知限制公开且与 README §10 一致 | 人工对照 `KNOWN-LIMITATIONS.md` ↔ README §10 |
| G5-6 | 发布说明含：版本、变更包、已知问题、回滚方式 | `docs/evidence/PKG-<版本>/RELEASE-NOTES.md` |

### 3.7 门禁判定与例外

- 全部阻断项 ✅ → 可发布；任一 ❌ → **不发**。
- 唯一出口是"例外单"，一行一条，且**只能用于 S 级或 G0-2/G5-3 类流程项**：

```
EXC-20261115-01 | G5-3 备份恢复演练 | 未做 | 原因：ops 手册未建 | 风险：故障时恢复靠临场发挥 | 补偿：发布后 7 天内补演练并回填 | 批准：<me> | 2026-11-15
```

- **S1/S2 缺陷与全部 G2 安全项不接受例外**。这条不写死，门禁就会在赶工时全部失效。

---

## 4. 把「用户说不要 bug」变成可核验的退出标准

### 4.1 先承认边界，再给可核验的东西

"不要 bug"不可证伪，任何承诺都会被一次线上问题推翻。**能承诺的是"可控、可查、可回滚"**，共四个维度：

1. **范围**：哪些域纳入（分析链/采集/AI/页面权限/导出/运维）。
2. **判据**：什么算绿（命令 + 阈值 + 计数）。
3. **证据**：谁在什么地方能看到（`docs/evidence/<版本>/`）。
4. **时间**：以哪一次运行为准（本次发布前的那次，不认历史）。

### 4.2 表 4-1 退出标准（EXIT，发布前逐条打勾）

| # | 退出标准 | 判定方式（一条命令 / 一个动作） | 证据 | 例外 |
|---|---|---|---|---|
| EXIT-01 | 四套自动化本次全绿 | §2.3 R2 全跑，`analytics=0 collector=0 ai=0 smoke=0` | 终端输出 | 无 |
| EXIT-02 | 零 S1/S2 未关闭 | `index.csv` 过滤 `severity∈{S1,S2}` 且 `status≠关闭` → 0 行 | CSV 截图 | 无 |
| EXIT-03 | 回归残留为 0 | `cleanup_residue.php --dry-run` 输出"没有需要清理的直播间。" | 输出 | 无 |
| EXIT-04 | 业务数据零损伤 | 快照 5/14/1493 前后一致 | 两次输出 | 无 |
| EXIT-05 | 安全九项全绿 | §3 G2 逐条打勾 | 清单 | **无** |
| EXIT-06 | 性能达标 | §3 G3 四项测量记录 | 记录表 | 慢机可放宽并登记 |
| EXIT-07 | 已知限制公开且一致 | `KNOWN-LIMITATIONS.md` ↔ README §10 对照 | 截图 | 无 |
| EXIT-08 | 可回滚 | 上一版本包 + 备份同目录；回滚步骤 ≤5 步；演练 1 次 | 演练记录 | 无 |
| EXIT-09 | 交付清单可对账 | manifest 抽查 5 个文件 md5 一致 | 抽查结果 | 无 |

### 4.3 表 4-2 措辞转换对照（模糊话术 → 可核验判据）

| 用户/自述原话 | 转为可核验判据 | 判据类型 |
|---|---|---|
| "不要 bug" | 零 S1/S2 未关闭 + R2 全绿 + 残留 0 + 已知限制公开 | 组合 |
| "稳定一点" | 连续 3 次 R2 全绿，且 7 天内无新 S1/S2 工单 | 时间窗 |
| "性能要好" | 首页/列表/详情中位数 <400ms；10 万行导入 ≤60s | 阈值 |
| "别丢数据" | 业务行数前后一致 + 备份恢复演练通过 | 不变式 |
| "安全没问题" | G2 九项全绿；缺口（登录锁定）书面公开 | 清单 |
| "看起来没问题" | ❌ 不可作为判据（不可证伪） | — |

### 4.4 回复话术模板（可直接发给提出方）

> 我不能承诺"零缺陷"，但可以承诺三件事，且都能当场验证：
> ① 发布前四个自动化套件全绿（`php tests/analytics_test.php` 等命令可复跑，退出码 0）；
> ② 零 S1/S2 未关闭（每一条都有单号、复现步骤与回归证据）；
> ③ 剩下的 S3/S4 与已知限制逐条公开，你确认可接受后再发版。
> 任一条不满足，这个版本就不发——这比"应该没 bug"更能保护你。

---

## 5. 接入 Jira / 其他工单系统的字段映射

### 5.1 原则（单人项目，别把 Jira 做成表单工程）

1. **只迁 6 个字段**到系统：标题、状态、严重度、归属域、修复包版本、附件（证据）。其余留在本地 md。
2. **不硬搬状态机**：Jira 的 `Resolved → Closed` 二段式 + 一条"回归通过"评论，等价于本地"回归 → 关闭"。
3. **证据走附件**，不塞进描述（可检索、可审计、可下载）。

### 5.2 表 5-1 字段映射

| 本地字段（`index.csv`） | Jira | GitHub Issues | 禅道 / 飞书多维表格 | 备注 |
|---|---|---|---|---|
| `id` = `DEF-20261115-01` | Issue key（如 `LIVE-123`） | `#42` | Bug ID | 本地号保留为人类可读索引，永不改号 |
| `title` | Summary | title | 标题 | ≤80 字：页面 + 动作 + 错误结果 |
| `status`：新建/确认/修复/回归/关闭 | Open → In Progress → Resolved（附"待回归"）→ Closed | open → in progress → in review → closed | 激活/已确认/已解决/已关闭 | Jira 无"回归"态：用 `Resolved` + 自定义字段 `regression_status`，或 sub-status |
| `severity` S1–S4 | Priority：Highest/High/Medium/Low | label `severity:P1..P4`（无原生优先级） | 严重程度 1–4 | S1→Highest(Blocker)、S2→High、S3→Medium、S4→Low |
| `domain` | Component | label `area:analytics` 等 | 模块 | 取值固定六个：analytics / collector / ai / web / security / ops |
| `repro`（复现步骤） | Description 模板段"Steps to reproduce" | body 模板 | 重现步骤 | 结构化，不写成散文 |
| `expected` / `actual` | Description 两段 | body | 期望结果/实际结果 | Jira 无独立字段，靠描述模板 |
| `impact`（影响面） | 自定义字段"影响面"（或 Description） | label `impact:*` | 影响范围 | 单人项目优先用 label，省管理员配置 |
| `evidence`（证据） | Attachment + Comment | attachment + comment | 附件 | 截图/输出/SQL 计数 |
| `fix_note`（根因+改动清单） | Comment；Development panel 仅在有 git 时可用 | comment + linked PR | 解决方案 | **无 git**：用"包版本 + 文件清单 + md5"替代 commit 关联 |
| `acceptance`（修复验收） | 自定义字段或 Checklist 插件 | body `- [ ]` 清单 | 验收标准 | 回归时逐条打勾，打勾即证据 |
| `version`（修复包） | Fix Version/s：`PKG-1.0.1` | milestone | 版本 | 无 git 时 PKG 号就是 fix version |
| `linked_requirement` | Link / Epic | label `req:V1-D07` | 需求 | 关联 `V1-*` 验收编号 |
| `regression_run` | Comment（一行日志） | comment | 回归记录 | 格式见 §2.6 |

### 5.3 迁移分期（按成本递增，别一步到位）

| 阶段 | 触发条件 | 载体 | 成本 |
|---|---|---|---|
| 0（现在） | 单人、单实例 | `docs/tickets/*.md` + `index.csv` | 0 |
| 1 | 工单 >20 条，或需要按状态/严重度筛选视图 | 飞书多维表格 / Notion 数据库，列 = 本地 12 列 | 0.5 天 |
| 2 | 有外部验收方/甲方要看进度 | Jira 或 GitHub Issues，只迁 6 字段 + 附件 | 1–2 天 |

### 5.4 无 git 时，"变更集"怎么定义（映射的真正难点）

把 **包（PKG）当作 commit**：

```
PKG-1.0.1
├── MANIFEST.txt        文件路径 + md5（全量）         ← 替代 commit diff
├── CHANGES.md          本包改了什么、为什么（对应工单号） ← 替代 commit message
└── evidence/           每条工单的 before/after 截图与命令输出
```

任何缺陷必须能回答三问：**哪几个文件改了？哪个包？哪次回归证明的？** 答不上来就是流程没走完，与有无 git 无关。

---

## 6. 落地节奏（3 天最小化，只为跑通一次，不追求完备）

| 天 | 动作 | 产出 |
|---|---|---|
| D1 | 建 `docs/tickets/` + `index.csv`；把当前已知问题开成单（至少：`analytics_test` 的 5 条失败、README 断言数字与实际不符、`docs/ops` 手册缺失、smoke 硬编码口令与"改默认口令"冲突） | 4–5 张真实工单 |
| D2 | 完整跑一次 R2，把快照与输出存 `docs/evidence/PKG-<当前版本>/`；这一步大概率红——红了就是门禁开始起作用 | 第一份回归记录 |
| D3 | 按 §3 走一遍发布门禁，填一张 `RELEASE-GATE.md`；例外的写例外单 | 一次真实发布决策 |

> 若只做一件事：**把 §2.3 的 R2 变成每次改完必跑的一条命令**。门禁的 80% 价值在这一条命令里。

---

## 附录 A：`docs/tickets/index.csv` 表头

```csv
id,title,status,severity,domain,found_at,version,linked_requirement,evidence_path,fix_package,regression_log,closed_at
```

## 附录 B：证据目录结构

```
docs/
├── tickets/
│   ├── index.csv
│   └── DEF-20261115-01.md
├── evidence/
│   └── PKG-1.0.1/
│       ├── MANIFEST.txt
│       ├── CHANGES.md
│       ├── RELEASE-GATE.md
│       ├── RELEASE-NOTES.md
│       └── DEF-20261115-01-before.png / -after.png / -regression.txt
├── KNOWN-LIMITATIONS.md      # 已知限制（不是缺陷，但必须公开）
└── ops/
    └── restore-drill.md      # 备份恢复演练记录（待建）
```

## 附录 C：本文件中"实测 / 声明"的区分

| 事实 | 来源 |
|---|---|
| 无 `.git`、PHP 8.1.34、MySQL 5.7.44@3307、8080 在监听、5/14/1493 行、残留 0、`docs/ops` 不存在 | 2026-11-15 本机实测 |
| `analytics_test` 296/5（19:39）、`ai_test` 61/61（19:40） | `storage/logs/*.txt` 历史记录，**非本次运行** |
| `collector_test` 198 断言、`smoke_web` 43 断言、`ai_test` 70 断言 | README 声明；其中 ai 的 70 与实测 61 不符 |
| `analytics_test` exit 3 = 环境冲突 | 脚本头注释 |
| `docs/ops` 缺失 | 实测一致；另见 `docs/REVIEW-V1-需求基线复核.md` |
| 登录无失败锁定/限流 | `docs/REVIEW-V1-需求基线复核.md` §0 第 4 条指出，**本文件未复核**，故 G2-7 写作"疑似缺失 + 先实测" |
