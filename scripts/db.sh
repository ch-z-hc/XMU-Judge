#!/usr/bin/env bash
source "$(dirname "$0")/env.sh"
cd "$BASE"
if [ ! -d "$BASE/db/mysql" ]; then
  mariadb-install-db --no-defaults --basedir="$SYS/usr" --datadir="$BASE/db" \
    --auth-root-authentication-method=socket --skip-test-db > init.log 2>&1
fi
exec mariadbd --no-defaults --basedir="$SYS/usr" --datadir="$BASE/db" --socket="$MYSQL_UNIX_PORT" \
  --skip-networking --pid-file="$BASE/db.pid" --innodb-buffer-pool-size=96M --max-allowed-packet=128M \
  --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci --log-error="$BASE/db.log"
