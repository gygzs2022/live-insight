# 安装部署手册（v1.1）

本系统是 PHP + MySQL 的独立站点，不依赖 Composer、Node 或任何外部服务。
全部功能（含 AI 总结）在离线状态即可使用；接入平台官方 API 与在线大模型属于可选增强。

- [1. 环境要求](#1-环境要求)
- [2. 五分钟安装（Windows / 宝塔 / 命令行）](#2-五分钟安装)
- [3. Web 服务器配置](#3-web-服务器配置)
- [4. 首次登录与账号](#4-首次登录与账号)
- [5. 接入真实数据（三条通道）](#5-接入真实数据)
- [6. 定时任务](#6-定时任务)
- [7. 升级与迁移](#7-升级与迁移)
- [8. 备份与恢复](#8-备份与恢复)
- [9. 卸载与数据保留](#9-卸载与数据保留)
- [10. 常见问题](#10-常见问题)

---

## 1. 环境要求

| 项目 | 最低 | 推荐 | 说明 |
|---|---|---|---|
| PHP | 8.1 | 8.2 / 8.3 | 需要扩展：`pdo_mysql`、`mbstring`、`openssl`、`curl`、`json`、`session`、`fileinfo`、`zip`（仅打包用） |
| MySQL | 5.7 | 8.0 | MariaDB 10.3+ 可用；字符集 `utf8mb4` |
| Web 服务器 | Apache 2.4 / Nginx 1.18 / IIS 10 | Nginx + PHP-FPM | 文档根**必须**指向 `public/` |
| 磁盘 | 200 MB | 5 GB+ | 分钟级数据约 1 KB/分钟/场；导出文件按月增长 |
| 内存 | 256 MB PHP 进程 | 512 MB | 单场 150 分钟分析约 100–300 ms |

自检命令（安装前先跑，任何阻断项都不要往下走）：

```bash
php bin/doctor.php
```

---

## 2. 五分钟安装

> **推荐：网页安装向导（不碰终端）**
>
> 1. 把安装包解压到站点目录，Web 根目录指向 `public/`（宝塔里「运行目录」选 `/public`）。
> 2. 浏览器打开 **`http://你的域名/install.php`**（Apache 下也可用 `/install`）。
> 3. 四步走完：**环境检查 → 数据库 → 管理员 → 完成**。
> 4. 完成后向导会**自动删除 `public/install.php`**；若服务器不让删除（Windows 下常见），页面会提示并给出「再试一次」按钮，同时 `storage/install.lock` 已让向导永久返回 403。
>
> 命令行安装方式仍然保留（适合自动化/CI），见下面 2.1、2.2。

### 2.0 网页安装向导做了什么

| 步骤 | 动作 | 失败时的提示 |
|---|---|---|
| ① 环境检查 | PHP ≥ 8.1、必需扩展、`storage/*` 与 `app/config/` 可写、`schema.sql` 存在 | 逐项标「阻断 / 提示」，阻断项处理后刷新 |
| ② 数据库 | 测试连接 → 不存在则建库 → 执行 `schema.sql` → 登记 `schema_version` → 生成 `config.php`（随机 `secret_key`/`token_pepper`，`debug=false`，权限 600） | 1045 口令错、2002 连不上、1044/1142 无权限，分别给中文处置 |
| ③ 管理员 | 建 `admin`（口令策略同后台改密：≥8 位、字母+数字、禁弱口令与账号名），可选首登强制改密；写 5 条告警规则 + 7 项默认设置 | 口令不合格会明说缺什么 |
| ④ 完成 | 显示登录入口与后续三件事；删除安装脚本；写 `storage/install.lock` | 删不掉则退化为改名移入 `storage/tmp/`，并提供重试 |

装完后可在 `系统设置 → 用户管理` 建运营/分析师账号，再到「数据源」填平台凭据。

### 2.1 Windows（无宝塔，纯命令行）

```bat
:: 1) 解压到 D:\www\live-insight
cd /d D:\www\live-insight

:: 2) 体检
D:\php\php.exe bin\doctor.php

:: 3) 安装（会问数据库口令与管理员口令）
D:\php\php.exe bin\install.php

:: 4) 起一个临时站点看效果
D:\php\php.exe -S 127.0.0.1:8080 -t public
:: 浏览器打开 http://127.0.0.1:8080
```

安装器**默认不写入任何模拟/演示数据**，装完就是一个干净的、可直接接真实数据的系统（库里 0 场次，页面显示引导空态）。只想先看界面效果时才加 `--demo`：

```bat
D:\php\php.exe bin\install.php --demo     :: 额外生成 12 场模拟场次（仅演示/培训）
D:\php\php.exe bin\install.php --reset --yes   :: 清空重建（连同演示数据一起清掉）
```

### 2.2 Linux（宝塔面板）

1. 站点 → 添加站点，PHP 8.1，创建 MySQL 数据库；**网站目录设为 `/<站点目录>/public`**（去掉「防跨站攻击」或在宝塔里把运行目录设为 `/public`）。
2. 上传解压代码到站点根目录。
3. 浏览器打开 `http://你的域名/install.php` 用向导安装；或终端执行：

```bash
cd /www/wwwroot/live.example.com
php bin/doctor.php
php bin/install.php
```

4. 宝塔「网站 → 设置 → 伪静态」选 `laravel5` 或粘贴：

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

### 2.3 安装器做了什么

没有 `app/config/config.php` 时安装器会自动生成，并写入随机密钥：

| 动作 | 说明 |
|---|---|
| 环境体检 | PHP 版本、扩展、目录可写、数据库连通 |
| 生成 `app/config/config.php` | `secret_key`（AES-256-GCM 凭据加密）、`token_pepper`（API 令牌哈希）、debug=false，权限 `0600` |
| 建库建表 | 执行 `database/schema.sql`（全部 `CREATE TABLE IF NOT EXISTS`，可重复执行） |
| 创建管理员 | 口令交互输入或随机生成，**只打印一次**，并强制首次登录改密 |
| 演示角色账号 | supervisor / operator / analyst / viewer 各一个，随机口令，同样强制改密 |
| 演示数据（默认不写） | 仅当加 `--demo`：3 个直播间 / 12 场 / 约 1430 分钟事实，日期为「相对今天」，跑完整分析链 |
| 收尾自检 | 6 项检查通过才返回 0 |

参数一览：

```bash
php bin/install.php --help
  --db-host=127.0.0.1   --db-port=3306      --db-name=live_insight
  --db-user=live_insight --db-pass=***      --admin-user=admin
  --admin-pass=***      （需满足口令策略：≥8 位、含字母与数字）
  --demo                额外插入 12 场模拟演示数据（默认不插；仅演示/培训环境）
  --no-demo-accounts    不创建演示角色账号
  --reset --yes         清空并重建（危险：会删库内数据）
  --write-config        只生成 config.php 后退出
  --selfcheck           只做环境体检
```

退出码：`0` 成功｜`1` 已有配置/跳过｜`2` 参数或口令不合规｜`3` 建库失败｜`4` 建表失败｜`5` 写配置失败｜`78` 环境不满足。

---

## 3. Web 服务器配置

### 3.1 Apache

`public/.htaccess` 已内置重写与隐藏文件保护。确认虚拟主机允许 `AllowOverride All`：

```apache
<VirtualHost *:443>
    ServerName live.example.com
    DocumentRoot /var/www/live-insight/public

    <Directory /var/www/live-insight/public>
        AllowOverride All
        Require all granted
    </Directory>

    SSLEngine on
    # ... 证书配置 ...
</VirtualHost>
```

### 3.2 Nginx

用仓库里的 `deploy/nginx.conf.sample`（含 HTTPS、静态资源缓存、安全响应头、`client_max_body_size 10m`）。

关键三条：

```nginx
root /var/www/live-insight/public;
location / { try_files $uri $uri/ /index.php?$query_string; }
location ~ \.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_pass unix:/run/php/php8.1-fpm.sock; }
```

### 3.3 IIS

`public/web.config` 已内置 URL Rewrite 规则与请求过滤；需安装 IIS URL Rewrite 模块。

### 3.4 反向代理 / 负载均衡

若站点前面有 Nginx / SLB / Cloudflare，请在配置里登记代理 IP，否则客户端 IP 与 HTTPS 判定会失真：

```php
'security' => [
    'trusted_proxies' => ['SERVER_IP', 'SERVER_IP'],
    'force_https'     => true,   // 生产环境强制 HTTPS 并下发 HSTS
],
```

### 3.5 目录权限

```bash
chown -R www-data:www-data storage
chmod -R 775 storage
chmod 600 app/config/config.php
```

---

## 4. 首次登录与账号

- 管理员账号在安装时创建（默认用户名 `admin`，口令由你设置或安装器随机生成）。
- **首次登录会被强制跳转到「修改口令」**，改完才能进入业务页面。
- 口令策略：≥8 位、必须同时含字母与数字、不得包含用户名、不得是常见弱口令。
- 管理员可在「用户管理」中创建 5 类角色账号：

| 角色 | 能做什么 |
|---|---|
| 系统管理员 admin | 全部功能，含用户管理、令牌签发、运维、审计日志 |
| 操盘手主管 supervisor | 看全部数据、配置数据源、确认告警、导出报告；**不能**改 AI Key / 签发令牌 / 运维 |
| 直播运营 operator | 看数据、导入数据、写复盘结论、生成 AI 复盘；**不能**改平台凭据 |
| 数据分析师 analyst | 看数据、导入数据、跑分析、调 AI、导出，用于验证模型 |
| 只读观察者 viewer | 只看总览与场次明细，无 AI 对话与导出 |

忘记管理员口令：

```bash
php bin/install.php --write-config   # 不重置数据，只确认配置存在
# 若需重置管理员口令，用安装器的 --admin-pass 重置流程：
php bin/install.php --admin-pass='新口令满足策略' --no-demo-accounts
```

---

## 5. 接入真实数据

系统**不做网页抓取**（合规红线），真实数据走三条合法通道，按「马上能用 → 长期自动」排序：

### 通道 A：平台后台导出 CSV → 上传或丢文件夹（今天就能用）

1. 抖音电商罗盘 / 快手小店后台 → 直播明细 → 导出 CSV/Excel。
2. 两种吃法：
   - 手动：登录 → 数据接入 → CSV 导入（≤8MB；必须有「分钟」或「时间」列 + 「在线人数」列；UTF-8/GBK 自动识别）。
   - 自动：把文件丢进 `storage/inbox/` → `php bin/import_dir.php --watch` 或等计划任务每 10 分钟扫一次，成功归档 `done/`，失败进 `failed/` 并写 `.error.txt`。

### 通道 B：官方开放平台 API（T+1 场次级聚合，全自动）

1. 用企业资质在抖音开放平台 / 快手开放平台申请「直播数据」权限应用（详见 `docs/APPLY-CREDENTIALS.md`）。
2. 登录 → 数据源 → 抖音开放平台 / 快手开放平台 → 填凭据（`access_token`，或 `client_key`+`client_secret`）→ 保存并自检。
3. 之后每天定时跑 `php bin/sync.php`，或在「数据接入」页点「同步全部已启用通道」。

> 官方接口通常只给场次级聚合，且需要「直播数据」权限（不是店铺授权）；分钟级曲线多数平台不开放，通道 A 更稳。

### 通道 C：手工录入（没有导出文件时的兜底）

「数据接入 → 手工录入」按官方后台报表填场次级字段，分钟明细可选（一行一分钟）。

**关于模拟数据**：系统默认不含任何模拟数据，界面上也没有「模拟生成」入口（`config('collect.mock_enabled')=false`）。只有演示/培训环境才用 `php bin/install.php --demo` 生成 12 场，或临时把该项设为 `true`；清理用 `php tools/purge_demo.php --yes`（会连带清掉悬空的导入任务）。

---

## 6. 定时任务

| 任务 | 命令 | 频率 | 作用 |
|---|---|---|---|
| 官方接口同步 | `php bin/sync.php` | 每天 06:17 | 拉取前一天场次 |
| 目录自动导入 | `php bin/import_dir.php` | 每 10 分钟 | 扫 `storage/inbox/` 入库 |
| 告警回填 | `php bin/alerts.php --backfill=20` | 每小时 | 按规则重扫最近场次 |
| 日志清理 | `php bin/doctor.php` 体检即可 | 每周 | 或自行清理 `storage/logs` |

Linux crontab：

```cron
17 6 * * * cd /var/www/live-insight && php bin/sync.php >> storage/logs/sync.log 2>&1
*/10 * * * * cd /var/www/live-insight && php bin/import_dir.php >> storage/logs/import.log 2>&1
5 * * * * cd /var/www/live-insight && php bin/alerts.php --backfill=20 >> storage/logs/alerts.log 2>&1
```

Windows 计划任务：仓库自带 `bin/sync_task.cmd`、`bin/import_dir_task.cmd`，用 `schtasks` 注册即可（见 `docs/README.md` §9）。

---

## 7. 升级与迁移

```bash
php bin/upgrade.php --status   # 看当前结构版本与待应用迁移
php bin/upgrade.php            # 应用 database/migrations/*.php（幂等，只补缺失列）
php bin/upgrade.php --dry-run  # 只打印将执行的 DDL
```

升级前务必先备份（见下节）。升级包只替换 `app/`、`public/`、`bin/`、`database/`、`docs/`、`deploy/`，
**不要覆盖** `app/config/config.php` 与 `storage/`。

---

## 8. 备份与恢复

```bash
# 备份（数据库 + 导出文件）
mysqldump -u root -p --single-transaction --default-character-set=utf8mb4 live_insight > backup-$(date +%F).sql
tar czf storage-$(date +%F).tar.gz storage/exports storage/imports

# 恢复
mysql -u root -p live_insight < backup-2026-11-15.sql
```

建议保留最近 30 天，并把备份放到与站点不同的机器上。`docs/README.md` 的「运维」一节有更多说明。

---

## 9. 卸载与数据保留

- 删除站点目录前先导出需要的报告与 CSV。
- 数据合规：`app.retention_days`（默认 365）用于说明数据保留期限；系统不会自动删除业务数据，删除操作是**软删除**（`live_session.deleted_at`），需要物理清除时人工执行 SQL 并留审计记录。

---

## 10. 常见问题

| 现象 | 原因 | 处理 |
|---|---|---|
| 打开站点显示「系统尚未初始化」 | 缺 `app/config/config.php` | 执行 `php bin/install.php` |
| 白屏 / 500 | 见 `storage/logs/app-YYYYMMDD.log` | 按 trace_id 搜索日志；`php bin/doctor.php` 定位环境问题 |
| 登录后立刻回到登录页 | Cookie 被浏览器拒（HTTP 上设了 force_https）或会话目录不可写 | 检查 `security.force_https` 与 `storage` 权限 |
| 上传 CSV 报「未识别到任何可用表头」 | 列名不是系统认识的名字 | 用「下载 CSV 模板」，或把列改成：分钟/时间/在线人数/进入人数/商品点击/订单数/成交金额/评论数/点赞数/分享数/新增关注 |
| 同步报「主机不在白名单」 | 自定义了 endpoint 域名 | 把域名加入 `config.php` 的 `collect.allowed_hosts` |
| 官方接口返回 0 行 | 只有直播权限、没有电商/GMV 权限，或日期无直播 | 换日期重试；确认应用已获「直播数据」权限 |
| AI 一直显示「离线规则模式」 | 未填 API Key 或未启用 | 系统设置 → AI 接口填 Key；不填也能用（离线确定性总结） |
| 页面上的分钟数据比平台少 | 平台某些分钟无数据 | 缺失分钟会补零并标记 `is_filled`，质量分会计入扣分 |
