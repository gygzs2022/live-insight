#!/bin/sh
# 容器启动：等数据库就绪 → 首次自动安装 → 启动 Apache
set -eu

DB_HOST="${DB_HOST:-db}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-live_insight}"
DB_USER="${DB_USER:-live_insight}"
DB_PASS="${DB_PASS:-live_pass}"
ADMIN_USER="${ADMIN_USER:-admin}"
ADMIN_PASS="${ADMIN_PASS:-}"
WITH_DEMO_ACCOUNTS="${WITH_DEMO_ACCOUNTS:-0}"

echo "[entrypoint] 等待数据库 $DB_HOST:$DB_PORT …"
i=0
while [ $i -lt 60 ]; do
  if DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" php -r '
      $c=@fsockopen(getenv("DB_HOST"),(int)getenv("DB_PORT"),$e,$s,2);
      if($c){fclose($c);exit(0);} exit(1);'; then
    echo "[entrypoint] 数据库可连通"
    break
  fi
  i=$((i+1)); sleep 2
done

if [ ! -f app/config/config.php ]; then
  echo "[entrypoint] 首次启动，执行安装"
  set -- --db-host="$DB_HOST" --db-port="$DB_PORT" --db-name="$DB_NAME" \
         --db-user="$DB_USER" --db-pass="$DB_PASS" --admin-user="$ADMIN_USER"
  if [ -n "$ADMIN_PASS" ]; then set -- "$@" --admin-pass="$ADMIN_PASS"; fi
  if [ "$WITH_DEMO_ACCOUNTS" != "1" ]; then set -- "$@" --no-demo-accounts; fi
  if ! php bin/install.php "$@"; then
    echo "[entrypoint] 安装失败。库内已有数据时不会覆盖，请手工处理后再重启" >&2
  fi
  chown www-data:www-data app/config/config.php 2>/dev/null || true
  chmod 600 app/config/config.php 2>/dev/null || true
else
  echo "[entrypoint] 已存在 app/config/config.php，跳过安装"
  php bin/upgrade.php --status 2>/dev/null || true
fi

mkdir -p storage/{logs,exports,imports,inbox,tmp,locks,uploads,reports,dist}
chown -R www-data:www-data storage 2>/dev/null || true
chmod -R 775 storage 2>/dev/null || true

exec "$@"
