# 安全说明与加固清单（v1.1）

本文档记录系统的威胁模型、已实施的安全控制、以及上线前必须人工确认的事项。
配套命令：`php bin/doctor.php`（环境与配置体检）。

---

## 1. 威胁模型（我们防什么）

| 威胁 | 现实场景 | 本系统的控制 |
|---|---|---|
| 弱口令与撞库 | 演示站被扫到 `admin/admin123` | 安装器随机或强制策略口令、首登强制改密、登录失败限流（10 次/账号、20 次/IP、15 分钟窗口）、失败与成功均审计 |
| 凭据泄露 | `config.php` 被下载、Git 里带着平台 Key | 配置文件不入库不入包、权限 0600、平台凭据用 AES-256-GCM 加密落库、日志只记长度不记内容、界面掩码显示 |
| SSRF | 攻击者把 endpoint 改成 `http://127.0.0.1:6379` 或 `file:///etc/passwd` | 采集只允许 http/https、主机白名单（`collect.allowed_hosts`）、禁止私网/回环/保留地址、禁用重定向到其他协议、CSV 路径必须 realpath 在 `storage/` 内 |
| 跨站请求伪造 | 诱导管理员点击链接触发删除/改配置 | 所有 Cookie 会话 + CSRF 令牌（SameSite=Strict），POST 全量校验；登出与删除只接受 POST |
| XSS | 场次标题、复盘备注、AI 输出里塞脚本 | 视图全部 `e()` 转义；Markdown 先转义再渲染；CSP `script-src 'self'`（无内联脚本执行权） |
| SQL 注入 | 筛选参数拼接 | 全部参数绑定（PDO prepared statements）；动态表名/列名来自白名单常量 |
| 越权 | 只读账号改配置、运营改平台凭据 | 5 角色权限矩阵（见 `docs/README.md` §5），控制器入口统一 `requirePerm()`，设置页按权限分层（view/write/token/maintenance/audit） |
| 会话劫持 | 公共电脑未退出 | Cookie HttpOnly + SameSite=Strict + HTTPS 下 Secure；空闲 2 小时自动登出；登录成功后换发 Session ID |
| 错误信息泄露 | 500 页面回显 SQL 与路径 | 对外只返回错误编号 `trace_id`；详情写 `storage/logs`，仅本机 debug 模式可见 |
| 目录遍历/敏感文件下载 | 直接访问 `/app/config/config.php` | 文档根必须为 `public/`；根目录与 `public/` 均带 `.htaccess`/`web.config` 防护；打包脚本不收录 `config.php` |
| 暴力破解 API | 令牌被猜 | 令牌 40 位随机、只存 HMAC-SHA256（带 pepper）、仅接受 `Authorization: Bearer`、支持过期与启停、每次使用更新 `last_used_at` |
| CSV 公式注入 | 导出报表被 Excel 执行 | 导出 CSV 对以 `= + - @` 开头的单元格前置单引号 |

**明确不在防护范围**：拿到服务器 root/SSH 的攻击者、被篡改的 PHP 运行时、平台官方接口自身的漏洞、用户把自己的口令写在便利贴上。

---

## 2. 已实施的控制（按层）

### 2.1 传输与响应头
`app/Core/Security::headers()` 统一输出：
- `X-Content-Type-Options: nosniff`
- `X-Frame-Options: DENY` + CSP `frame-ancestors 'none'`（防点击劫持）
- `Referrer-Policy: same-origin`
- `Permissions-Policy` 关闭摄像头/麦克风/地理位置
- `Content-Security-Policy`：`default-src 'self'`，禁止外部脚本与内联脚本
- HTTPS 下追加 `Strict-Transport-Security`（1 年，含子域）
- 会话 Cookie：`HttpOnly`、`SameSite=Strict`、`Secure`（HTTPS）

### 2.2 认证与会话
- 口令哈希 `password_hash()`（bcrypt），登录成功自动 rehash。
- 口令策略：≥8 位、字母+数字、非弱口令、不含用户名（`Security::checkPassword`）。
- 首登强制改密（`app_user.must_change_password`）。
- 登录限流：`login_attempt` 表，账号 10 次 / IP 20 次 / 15 分钟窗口。
- 会话固定防护：登录成功 `session_regenerate_id(true)` + CSRF 轮换。
- 空闲超时 7200 秒（`security.idle_timeout`），超时销毁并清 Cookie。

### 2.3 授权
```
admin       *（全部）
supervisor  view session.write ingest source.manage analytics ai export alert.manage alert.ack settings.view
operator    view session.write ingest analytics ai export alert.ack
analyst     view ingest analytics ai export
viewer      view
```
设置页进一步细分：`settings.write`（AI 配置）、`settings.token`（令牌）、`settings.maintenance`（运维）、`settings.audit`（审计与日志），默认仅管理员。

### 2.4 数据保护
- 平台凭据：`Crypto`（AES-256-GCM + 认证标签）加密存 `data_source.config_enc`；密钥缺失时**拒绝**加解密而不是回退默认值。
- AI Key：同 Crypto，存 `app_setting.is_secret=1`，界面只显示掩码。
- API 令牌：仅存 `HMAC-SHA256(token, pepper)`，明文只在创建时显示一次。
- 日志：AI 调用只记 prompt 长度与耗时；平台响应错误摘要只取 `message/msg` 字段，不回显原始报文。
- 上传：落在 `storage/uploads`（文档根之外），随机文件名，仅接受 CSV/TXT，≤8MB。

### 2.5 输入与输出
- 全部 SQL 参数绑定；表名/列名来自常量白名单。
- 全部视图 `e()`；`md_text()` 先转义 HTML 再渲染 Markdown。
- JSON 输出使用 `JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE`。
- 上传类型双重校验（扩展名 + `finfo`），文件名重写。

### 2.6 审计
`audit_log` 记录：登录成功/失败、改密、用户增改、数据导入、数据源配置、告警确认、报告导出、设置变更、令牌创建/启停/过期、场次删除（软删除）。
每条含 `user_id / action / target / detail / ip / created_at`，审计记录不可在界面删除。

---

## 3. 上线前人工确认清单

- [ ] `php bin/doctor.php` 返回 0（无阻断项）。
- [ ] 站点通过 HTTPS 访问，`security.force_https=true`，HSTS 已生效。
- [ ] 文档根 = `public/`，直接访问 `/app/config/config.php` 返回 403/404。
- [ ] 管理员已登录并修改初始口令；演示角色账号已删除或改密（`sql: DELETE FROM app_user WHERE username IN ('supervisor','operator','analyst','viewer')` 或保留但改密）。
- [ ] `app/config/config.php` 权限 0600，且不在 Git 仓库里（`.gitignore` 已包含）。
- [ ] 数据库账号非 root，仅授 `live_insight` 库的 `SELECT,INSERT,UPDATE,DELETE,CREATE,ALTER,INDEX`。
- [ ] 生产环境 `app.debug=false`、`display_errors=Off`、`expose_php=Off`。
- [ ] 已配置 `security.trusted_proxies`（若前面有反向代理）。
- [ ] 已配置定时任务（同步/导入/告警回填），并有日志轮转。
- [ ] 已演练一次数据库备份与恢复。
- [ ] 平台凭据只授予「直播数据」最小权限；离职人员账号已停用。
- [ ] 已阅读 `docs/DATA-SOURCES.md` 的合规条款，确认不使用任何浏览器抓取。

---

## 4. 密钥轮换

| 密钥 | 位置 | 轮换方式 |
|---|---|---|
| `security.secret_key` | `app/config/config.php` | 换新值后，已加密的平台凭据与 AI Key 将无法解密，需在「数据源」「系统设置」中重新录入 |
| `security.token_pepper` | 同上 | 轮换会使**所有已签发 API 令牌失效**，需重新签发 |
| 数据库口令 | 同上 | MySQL 端 `ALTER USER` 后改配置 |
| 平台凭据 | 数据库（加密） | 在「数据源」页重新保存 |
| AI Key | 数据库（加密） | 在「系统设置 → AI 接口」重新保存 |

轮换后运行 `php bin/doctor.php` 确认「凭据加密可用」「管理员账号正常」。

---

## 5. 已知限制（诚实声明）

1. **不做网页抓取**：抖音/快手的网页端直播数据不提供合法接口，抓取违反《反不正当竞争法》与平台协议（判例见 `V1需求基线.md` §5），因此只支持官方 API、平台导出文件、人工录入。
2. **官方 API 是 T+1 场次级聚合**：开播中的实时盯盘不在能力范围；系统提供的是「播后 5 分钟异常巡检 + 复盘」。
3. **不做多租户隔离**：同一套系统内的账号看到同一份数据（按角色限制操作），如需按直播间隔离要用多实例部署。
4. **CSP 未使用 nonce**：当前通过「零内联脚本」满足严格 CSP；后续若引入内联脚本需改为 nonce 方案。
5. **PDF 导出依赖浏览器打印**：报告用独立 HTML + 打印样式，避免引入重量级 PDF 引擎。
6. **审计日志保留策略**：默认不自动清理，请按合规要求自行归档。
