#!/usr/bin/env bash
# ============================================================
# 直播访客行为分析系统 v1.3.0 · Linux 服务器安装脚本
# 适用：宝塔面板（BT）站点 / 通用 Linux（nginx + php-fpm + mysql）
#
# 用法（站点已建好、代码已解压到站点根目录后，在站点根目录执行）：
#   bash deploy/install-server.sh --db-pass='数据库口令' --admin-pass='管理员口令'
#
# 可选参数：
#   --db-host=127.0.0.1   --db-port=3306    --db-name=live_insight
#   --db-user=live_insight                  --db-pass=***        （必填）
#   --admin-user=admin    --admin-pass=***  （必填，≥8 位含字母与数字）
#   --db-root-pass=***    传入后脚本自动建库建用户（否则库须已在面板中建好）
#   --site-user=www       运行用户（宝塔默认 www，Debian/Ubuntu 默认 www-data）
#   --php=/www/server/php/81/bin/php       指定 PHP 可执行文件
#   --with-demo-accounts  额外创建 supervisor/operator/analyst/viewer 演示账号
#   --skip-cron           不写定时任务
#   --check-only          只做体检，不安装
# ============================================================
set -euo pipefail

DB_HOST="127.0.0.1"; DB_PORT="3306"; DB_NAME="live_insight"; DB_USER="live_insight"
DB_PASS=""; DB_ROOT_PASS=""; ADMIN_USER="admin"; ADMIN_PASS=""
SITE_USER=""; PHP_BIN=""; WITH_DEMO_ACCOUNTS=0; SKIP_CRON=0; CHECK_ONLY=0

for arg in "$@"; do
  case "$arg" in
    --db-host=*) DB_HOST="${arg#*=}" ;;
    --db-port=*) DB_PORT="${arg#*=}" ;;
    --db-name=*) DB_NAME="${arg#*=}" ;;
    --db-user=*) DB_USER="${arg#*=}" ;;
    --db-pass=*) DB_PASS="${arg#*=}" ;;
    --db-root-pass=*) DB_ROOT_PASS="${arg#*=}" ;;
    --admin-user=*) ADMIN_USER="${arg#*=}" ;;
    --admin-pass=*) ADMIN_PASS="${arg#*=}" ;;
    --site-user=*) SITE_USER="${arg#*=}" ;;
    --php=*) PHP_BIN="${arg#*=}" ;;
    --with-demo-accounts) WITH_DEMO_ACCOUNTS=1 ;;
    --skip-cron) SKIP_CRON=1 ;;
    --check-only) CHECK_ONLY=1 ;;
    -h|--help) sed -n '2,30p' "$0"; exit 0 ;;
    *) echo "未知参数：$arg（--help 查看用法）" >&2; exit 2 ;;
  esac
done

say()  { printf '\033[36m[install]\033[0m %s\n' "$*"; }
warn() { printf '\033[33m[警告]\033[0m %s\n' "$*"; }
die()  { printf '\033[31m[失败]\033[0m %s\n' "$*" >&2; exit 1; }

SITE_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$SITE_ROOT"
[[ -f bin/install.php ]] || die "当前目录不像站点根目录（找不到 bin/install.php）：$SITE_ROOT"

# ---------- 1. 环境识别 ----------
IS_BT=0
[[ -d /www/server/panel && -d /www/server/nginx ]] && IS_BT=1

if [[ -z "$SITE_USER" ]]; then
  if [[ $IS_BT -eq 1 ]]; then SITE_USER="www"; else SITE_USER="www-data"; fi
fi

if [[ -z "$PHP_BIN" ]]; then
  for c in /www/server/php/83/bin/php /www/server/php/82/bin/php /www/server/php/81/bin/php "$(command -v php || true)"; do
    [[ -n "$c" && -x "$c" ]] && { PHP_BIN="$c"; break; }
  done
fi
[[ -n "$PHP_BIN" && -x "$PHP_BIN" ]] || die "找不到 php 可执行文件，用 --php=/path/to/php 指定"

say "站点根目录：$SITE_ROOT"
say "面板环境：$([[ $IS_BT -eq 1 ]] && echo 宝塔 || echo 通用 Linux)   运行用户：$SITE_USER"
say "PHP：$PHP_BIN（$("$PHP_BIN" -r 'echo PHP_VERSION;')）"

# ---------- 2. 扩展与目录权限 ----------
missing=()
for ext in pdo_mysql mbstring openssl curl json session fileinfo; do
  "$PHP_BIN" -m | grep -qix "$ext" || missing+=("$ext")
done
if [[ ${#missing[@]} -gt 0 ]]; then
  warn "缺少 PHP 扩展：${missing[*]}"
  if [[ $IS_BT -eq 1 ]]; then
    warn "宝塔：软件商店 → 对应 PHP 版本 → 设置 → 安装扩展后重跑本脚本"
  else
    warn "Debian/Ubuntu: apt install -y php8.1-mysql php8.1-mbstring php8.1-curl php8.1-xml"
    warn "CentOS/RHEL:   yum install -y php-mysqlnd php-mbstring php-curl php-xml"
  fi
  exit 78
fi
say "PHP 扩展齐全"

# ---------- 3. 建库建用户（可选） ----------
if [[ -n "$DB_ROOT_PASS" ]]; then
  MYSQL_BIN="$(command -v mysql || true)"
  [[ -n "$MYSQL_BIN" && -x "$MYSQL_BIN" ]] || MYSQL_BIN="/www/server/mysql/bin/mysql"
  [[ -x "$MYSQL_BIN" ]] || die "找不到 mysql 客户端，无法自动建库；请去掉 --db-root-pass，改在面板里建库"
  say "创建数据库 $DB_NAME 与用户 $DB_USER"
  "$MYSQL_BIN" -h"$DB_HOST" -P"$DB_PORT" -uroot -p"$DB_ROOT_PASS" <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'$DB_HOST' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'$DB_HOST';
FLUSH PRIVILEGES;
SQL
  say "库与用户就绪"
else
  warn "未提供 --db-root-pass：假定数据库 $DB_NAME 与用户 $DB_USER 已在面板中建好"
fi

# ---------- 4. 目录权限 ----------
mkdir -p storage/{logs,exports,imports,inbox,tmp,locks,uploads,reports,dist}
if id "$SITE_USER" >/dev/null 2>&1; then
  chown -R "$SITE_USER":"$SITE_USER" storage || warn "chown storage 失败（可能非 root）"
fi
chmod -R 775 storage
say "storage 权限已设置（$SITE_USER:775）"

# ---------- 5. 体检 ----------
# 注意：bin/doctor.php 在 config.php 不存在时会报阻断项（这是"尚未安装"的正常表现），
# 所以安装前只做 PHP 层检查，doctor 放到安装完成之后跑。
if [[ -f app/config/config.php ]]; then
  say "检测到已有 app/config/config.php，先跑一次体检"
  set +e; "$PHP_BIN" bin/doctor.php; set -e
fi
[[ $CHECK_ONLY -eq 1 ]] && { say "--check-only 完成，未执行安装"; exit 0; }

[[ -n "$DB_PASS" ]] || die "缺少 --db-pass"
[[ -n "$ADMIN_PASS" ]] || die "缺少 --admin-pass（管理员口令，≥8 位且含字母与数字）"

# ---------- 6. 安装 ----------
INSTALL_ARGS=(--db-host="$DB_HOST" --db-port="$DB_PORT" --db-name="$DB_NAME" --db-user="$DB_USER" --db-pass="$DB_PASS" --admin-user="$ADMIN_USER" --admin-pass="$ADMIN_PASS")
[[ $WITH_DEMO_ACCOUNTS -eq 1 ]] || INSTALL_ARGS+=(--no-demo-accounts)
say "执行安装（首次会建表并写入 app/config/config.php）"
set +e
"$PHP_BIN" bin/install.php "${INSTALL_ARGS[@]}"
INSTALL_RC=$?
set -e
case $INSTALL_RC in
  0) say "安装成功" ;;
  1) say "已有配置，跳过建表（如需重建：$PHP_BIN bin/upgrade.php）" ;;
  *) die "安装失败，退出码 $INSTALL_RC（见 storage/logs/）" ;;
esac

chmod 600 app/config/config.php 2>/dev/null || true
chown "$SITE_USER":"$SITE_USER" app/config/config.php 2>/dev/null || true

# ---------- 6.1 装完体检（应为 0 退出码） ----------
say "安装后体检：$PHP_BIN bin/doctor.php"
set +e
"$PHP_BIN" bin/doctor.php | tail -n 30
DOCTOR_RC=${PIPESTATUS[0]}
set -e
if [[ $DOCTOR_RC -ne 0 ]]; then
  warn "体检仍有阻断项（退出码 $DOCTOR_RC），按上面提示处理后重跑：$PHP_BIN bin/doctor.php"
else
  say "体检通过"
fi

# ---------- 7. 定时任务 ----------
if [[ $SKIP_CRON -eq 0 ]]; then
  CRON_FILE=/etc/cron.d/live-insight
  if [[ -w /etc/cron.d || $EUID -eq 0 ]]; then
    cat > "$CRON_FILE" <<CRON
# live-insight 定时任务（由 deploy/install-server.sh 生成）
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/sbin:/bin:/usr/sbin:/usr/bin
17 6 * * * $SITE_USER cd $SITE_ROOT && $PHP_BIN bin/sync.php >> storage/logs/sync.log 2>&1
*/10 * * * * $SITE_USER cd $SITE_ROOT && $PHP_BIN bin/import_dir.php >> storage/logs/import.log 2>&1
5 * * * * $SITE_USER cd $SITE_ROOT && $PHP_BIN bin/alerts.php --backfill=20 >> storage/logs/alerts.log 2>&1
CRON
    chmod 644 "$CRON_FILE"
    say "定时任务已写入 $CRON_FILE（每日 06:17 同步 / 每 10 分钟导入 / 每小时告警回填）"
  else
    warn "无权限写 /etc/cron.d，请手动把 deploy/install-server.sh 里的三行 cron 加到 crontab"
  fi
else
  say "按要求跳过定时任务"
fi

# ---------- 8. 收尾提示 ----------
cat <<EOF

==================================================
安装完成。接下来在面板/浏览器确认：
  1) 站点根目录必须指向：$SITE_ROOT/public   （宝塔：网站→设置→网站目录→运行目录 /public）
  2) 伪静态规则（宝塔选 laravel5 或粘贴）：
       location / { try_files \$uri \$uri/ /index.php?\$query_string; }
  3) 浏览器打开站点 → 用 $ADMIN_USER 登录 → 首次登录强制改密
  4) 不需要域名时可先用 IP 访问，建议上线前配 HTTPS
  5) 备份：mysqldump -u $DB_USER -p $DB_NAME > backup-\$(date +%F).sql
==================================================
EOF
