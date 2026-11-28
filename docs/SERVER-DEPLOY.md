# 服务器部署手册（宝塔面板 · 本次目标：SERVER_IP）

本手册给的是"从一台只装了宝塔的干净服务器，到系统可登录"的完整路径。
系统是纯 PHP + MySQL，**不需要 Composer / Node / npm**，上传解压即可跑。

- [0. 前置条件](#0-前置条件)
- [1. 宝塔面板建站（5 步）](#1-宝塔面板建站)
- [2. 上传并安装](#2-上传并安装)
- [3. 验收清单](#3-验收清单)
- [4. HTTPS 与安全收口](#4-https-与安全收口)
- [5. 定时任务与备份](#5-定时任务与备份)
- [6. 升级](#6-升级)
- [7. 不用宝塔的两条路：脚本 / Docker](#7-不用宝塔的两条路)

---

## 0. 前置条件

| 项目 | 要求 | 检查方法（宝塔终端） |
|---|---|---|
| PHP | 8.1 / 8.2 / 8.3，扩展 `pdo_mysql mbstring openssl curl json session fileinfo` | `php -v`；软件商店→PHP→设置→安装扩展 |
| MySQL | 5.7 / 8.0（MariaDB 10.3+ 亦可） | 软件商店→数据库，服务状态为"运行中" |
| Nginx | 1.18+ | 软件商店→Nginx |
| 磁盘 | ≥ 5 GB 可用 | `df -h` |
| 防火墙 | 放行 80 / 443；**不要**对外放行 3306 | 宝塔→安全 |

> PHP 版本务必 ≥ 8.1。宝塔默认装的可能是 7.4，装站点时选错会导致白屏。

---

## 1. 宝塔面板建站

1. **网站 → 添加站点**
   - 域名：填你的域名；还没有域名就填服务器 IP `SERVER_IP`（后面用 `http://SERVER_IP` 访问）
   - PHP 版本：**8.1**（或 8.2/8.3）
   - 数据库：选 MySQL，库名 `live_insight`，字符集 `utf8mb4`，记下自动生成的**数据库用户名与口令**
   - 不勾选 FTP / 不勾选"防跨站攻击"（open_basedir 会把 storage 写权限挡住）
2. **网站 → 设置 → 网站目录**
   - 运行目录改为 `/public`（**关键**：根目录绝不能被 Web 直接访问，否则 `app/config/config.php` 会泄露）
3. **网站 → 设置 → 伪静态**：选 `laravel5`，或直接粘贴：
   ```nginx
   location / {
       try_files $uri $uri/ /index.php?$query_string;
   }
   ```
4. **网站 → 设置 → 配置文件**：确认 `client_max_body_size` ≥ `10m`（CSV 上传用）
5. 顺手把宝塔面板端口改掉（默认 888 已关闭/不要暴露），并开启面板的"BasicAuth"或 IP 白名单

---

## 2. 上传并安装

站点根目录一般是 `/www/wwwroot/<域名或IP>`。

### 2.1 上传

宝塔 **文件 → 进入站点目录 → 上传** `live-insight-1.3.0.tar.gz`，然后右键**解压**。
解压后目录里应当直接看到 `app/ bin/ database/ deploy/ docs/ public/ storage/ tools/`。

若上传的包多套了一层目录，进到站点目录执行一次：

```bash
cd /www/wwwroot/<站点目录>
mv live-insight-1.3.0/* live-insight-1.3.0/.[!.]* . 2>/dev/null; rmdir live-insight-1.3.0
```

### 2.2 安装（宝塔终端里执行）

```bash
cd /www/wwwroot/<站点目录>
bash deploy/install-server.sh \
  --db-host=127.0.0.1 --db-port=3306 \
  --db-name=live_insight --db-user=<面板里的库用户名> --db-pass='<面板里的库口令>' \
  --admin-user=admin --admin-pass='<自定的管理员口令，≥8位含字母与数字>'
```

脚本会依次：检查 PHP 版本与必需扩展 → 建齐 `storage/` 并设权限 → 执行 `bin/install.php`（建表 + 写 `app/config/config.php` + 建管理员）→ 再跑 `bin/doctor.php` 体检 → 写 `/etc/cron.d/live-insight` 定时任务。

> 注意：`bin/doctor.php` 在还没安装时会报"缺少 config.php"，这是正常现象，所以脚本把它放在安装之后跑；`--check-only` 只检查 PHP 层。

- 想先看环境能不能过：加 `--check-only`
- 库和用户还没建：加 `--db-root-pass='<MySQL root 口令>'`，脚本替你建库建用户
- 退出码：`0` 成功｜`1` 已有配置跳过｜`2/3/4/5` 参数/建库/建表/写配置失败｜`78` 环境不满足

> 管理员口令策略（安装器强制）：≥8 位、同时含字母与数字、不得含 `123456 / password / admin / qwerty / 111111 / abc123 / iloveyou` 片段、不得包含用户名。

### 2.3 打开站点

浏览器访问 `http://<域名或 SERVER_IP>` → 用 `admin` + 你设的口令登录 → **首次登录会强制改密**。

---

## 3. 验收清单

在服务器上逐条跑，全绿再交付：

```bash
cd /www/wwwroot/<站点目录>

# 1) 环境体检（6 项自检应全 ok）
php bin/doctor.php

# 2) 结构版本
php bin/upgrade.php --status

# 3) 配置不可被 Web 读到（必须 403/404）
curl -s -o /dev/null -w "%{http_code}\n" http://127.0.0.1/app/config/config.php

# 4) 首页与登录页可达
curl -s -o /dev/null -w "root=%{http_code}\n" http://127.0.0.1/
curl -s -o /dev/null -w "login=%{http_code}\n" http://127.0.0.1/login
```

页面级验收：登录 → 总览空态正常 → 数据接入上传一份 CSV（模板可下载）→ 场次明细能看到数据 → 生成一份复盘报告。

---

## 4. HTTPS 与安全收口

1. 宝塔 **网站 → SSL → Let's Encrypt** 申请证书，勾选"强制 HTTPS"。
2. `app/config/config.php` 里确认：
   ```php
   'security' => [
       'force_https'     => true,           // 上线后开
       'trusted_proxies' => [],             // 前面有 CDN/反代时填代理 IP
   ],
   ```
3. 权限核对：
   ```bash
   chown -R www:www storage
   chmod -R 775 storage
   chmod 600 app/config/config.php
   ```
4. 确认没有演示数据/演示账号：`php tools/purge_demo.php --yes`（仅演示环境装过才需要）。
5. 数据库 3306 只监听 127.0.0.1，安全组/防火墙不放行。

---

## 5. 定时任务与备份

`install-server.sh` 已写入 `/etc/cron.d/live-insight`：

```cron
17 6 * * *        php bin/sync.php                    # 官方接口同步（每天 06:17）
*/10 * * * *      php bin/import_dir.php              # storage/inbox 目录自动导入
5 * * * *         php bin/alerts.php --backfill=20    # 告警回填
```

宝塔"计划任务"里也能看到/管理；`crontab -l` 或 `cat /etc/cron.d/live-insight` 可核对。

备份（建议加一条每日 02:30 的宝塔计划任务）：

```bash
mysqldump -u live_insight -p'口令' --single-transaction --default-character-set=utf8mb4 live_insight \
  | gzip > /www/backup/live_insight-$(date +%F).sql.gz
tar czf /www/backup/live-storage-$(date +%F).tar.gz storage/exports storage/imports
```

保留 30 天，并把备份同步到与服务器不同的机器（宝塔"计划任务→备份到对象存储"可直接用）。

---

## 6. 升级

```bash
cd /www/wwwroot/<站点目录>
# 1) 备份（见上）
# 2) 覆盖 app/ bin/ database/ public/ docs/ deploy/ 五个目录，保留 app/config/config.php 与 storage/
# 3) 补结构迁移
php bin/upgrade.php --status
php bin/upgrade.php
```

---

## 7. 不用宝塔的两条路

### 7.1 纯命令行（Debian/Ubuntu）

```bash
apt update && apt install -y nginx php8.1-fpm php8.1-mysql php8.1-mbstring php8.1-curl php8.1-xml php8.1-zip mysql-server
# 代码放到 /var/www/live-insight，然后
cd /var/www/live-insight && bash deploy/install-server.sh --site-user=www-data --db-pass='...' --admin-pass='...'
# nginx 站点用 deploy/nginx.conf.sample（把 root 指到 .../public）
```

### 7.2 Docker（服务器/群晖 NAS 通用，不装 PHP/MySQL）

```bash
cd /path/to/live-insight
cp deploy/.env.example deploy/.env && vi deploy/.env          # 改三个口令
docker compose -f deploy/docker-compose.yml up -d --build
# 打开 http://<服务器IP>:8080
```

首次启动容器会自动等库、建表、建管理员；数据落在命名卷 `live_db`、`live_storage`。
