#!/usr/bin/env bash
# Bootstrap DOMjudge in a private prefix without installing system packages.
source "$(dirname "$0")/env.sh"
if [[ ${1:-} != --locked ]]; then launch_lock; fi

download() {
  local url=$1 dest=$2 hash=$3
  if ! echo "$hash  $dest" | sha256sum --check --status 2>/dev/null; then
    curl --proto '=https' -fsSL --retry 3 --connect-timeout 20 "$url" -o "$dest.part"
    echo "$hash  $dest.part" | sha256sum --check --status || {
      echo "$url 的 SHA-256 校验失败，已中止安装。" >&2
      exit 1
    }
    mv -f "$dest.part" "$dest"
  fi
}

if [[ ! -f $SYS/installed || ! -f $PHPRC ]]; then
  echo "下载并解包 PHP、MariaDB 等本机依赖…"
  bash "$PROJECT/scripts/runtime.sh" >"$BASE/apt.log" 2>&1 || {
    echo "运行库安装失败。请查看 $BASE/apt.log" >&2
    exit 1
  }
fi
if [[ ! -s $SERVER/etc/restapi.secret || ! -f $SERVER/webapp/vendor/autoload_runtime.php ]]; then
  echo "下载并校验 DOMjudge 9.0.2 与 Composer…"
  download https://getcomposer.org/download/2.11.4/composer.phar "$BASE/composer.phar" \
    564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de
  chmod 700 "$BASE/composer.phar"
  ln -sfn "$BASE/composer.phar" "$SYS/usr/bin/composer"
  download https://www.domjudge.org/releases/domjudge-9.0.2.tar.gz "$BASE/domjudge-9.0.2.tar.gz" \
    f4c376e22fba85d064b247fe952ca3dfeb3d6b18f595ae367324f4ec9fa9effc
  echo "构建 DOMserver，日志保存在 $BASE/build.log"
  (
    cd "$BASE"
    tar -xzf domjudge-9.0.2.tar.gz
    cd domjudge-9.0.2
    ./configure --prefix="$BASE" --with-baseurl="$DJ_URL/" \
      --with-webserver-group="$(id -gn)" --disable-judgehost-build
    make domserver
    make install-domserver
  ) >"$BASE/build.log" 2>&1
fi

ensure_db
if [[ ! -d $BASE/db/domjudge ]]; then
  touch "$BASE/schema.pending" "$BASE/init.pending"
fi
if [[ -f $BASE/schema.pending ]]; then
  echo "创建独立的 DOMjudge 数据库，日志保存在 $BASE/install.log"
  if ! mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" -Nse \
    "SELECT username FROM domjudge.user WHERE username='judgehost'" 2>/dev/null | grep -qx judgehost; then
    "$SERVER/bin/dj_setup_database" -s -u "$(id -un)" bare-install >"$BASE/install.log" 2>&1
  fi
  unlink "$BASE/schema.pending"
fi

ensure_secret() {
  local key=$1
  if [[ ! -s $BASE/$key.secret ]]; then
    python3 -c 'import secrets; print(secrets.token_urlsafe(15))' > "$BASE/$key.secret"
  fi
}
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/rating.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/flags.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/feedback.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/members.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/email.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/sessions.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/awards.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/practice.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/contest_registration.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/virtual_participation.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/authors.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/problem_deleted.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/build.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/private_submission.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/assist.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/qoj.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/srk_vp.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge < "$PROJECT/scripts/divisions.sql"
mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge \
  -e "INSERT IGNORE INTO configuration (name, value) VALUES ('allow_team_submission_download', 'true')"
extension_hash=$(
  cd "$PROJECT"
  { sha256sum scripts/extension.sh scripts/submission-files.php scripts/branding.php scripts/jury.php scripts/jury_views.php; find extension -type f -print0 | sort -z | xargs -0 sha256sum; } | sha256sum
)
if [[ ! -e $SERVER/webapp/src/Controller/XmuRatingController.php || ! -f $BASE/extension.sha256 || $(<"$BASE/extension.sha256") != "$extension_hash" ]]; then
  bash "$PROJECT/scripts/extension.sh" "$SERVER/webapp" "$BASE/domjudge-9.0.2.tar.gz"
  echo "$extension_hash" > "$BASE/extension.sha256"
fi
# 只为首次安装的空库创建两个登录账号和题库。旧版安装中断时也先确认是否已经提交初始化事务。
if [[ -f $BASE/init.pending || -f $BASE/demo.pending ]]; then
  initialized=$(mariadb --no-defaults --socket="$MYSQL_UNIX_PORT" domjudge -Nse \
    "SELECT EXISTS(SELECT 1 FROM team_category WHERE externalid = 'xmu-solo')")
  if [[ $initialized == 0 ]]; then
    ensure_secret training
    ensure_secret team
    XMU_PASSWORD=$(<"$BASE/training.secret") XMU_TEAM_PASSWORD=$(<"$BASE/team.secret") \
      php "$PROJECT/fixtures/seed.php" --preview
  fi
  if [[ -f $BASE/init.pending ]]; then unlink "$BASE/init.pending"; fi
  if [[ -f $BASE/demo.pending ]]; then unlink "$BASE/demo.pending"; fi
fi
