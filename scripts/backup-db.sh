#!/usr/bin/env bash
# XMU Judge 线上 MariaDB 逻辑备份。以 xmudb 身份通过本机套接字只读导出，不锁业务表。
set -euo pipefail
umask 077

BACKUP_DIR="${XMU_BACKUP_DIR:-/var/lib/xmu-judge/backups}"
SOCKET="${MYSQL_UNIX_PORT:-/run/xmu-judge-db/mysql.sock}"
DB_NAME="${XMU_DB_NAME:-domjudge}"
KEEP="${XMU_BACKUP_KEEP:-14}"

# 轮转前拒绝零、表达式和超出 Bash 整数范围的值。
if [[ ! "$KEEP" =~ ^[1-9][0-9]*$ ]] || [[ "$((10#$KEEP))" != "$KEEP" ]]; then
    echo "XMU_BACKUP_KEEP 必须是无前导零的十进制正整数。" >&2
    exit 1
fi
if [[ ! -S "$SOCKET" ]]; then
    echo "找不到 MariaDB 套接字：$SOCKET" >&2
    exit 1
fi
if [[ ! -d "$BACKUP_DIR" || -L "$BACKUP_DIR" ]]; then
    echo "备份目录无效或为符号链接：$BACKUP_DIR" >&2
    exit 1
fi

avail_kb=$(df -Pk "$BACKUP_DIR" | awk 'NR==2 {print $4}')
if (( avail_kb < 2097152 )); then
    echo "备份分区剩余空间不足 2 GiB（当前 ${avail_kb} KiB），已停止备份。" >&2
    exit 1
fi

stamp=$(date '+%Y%m%d-%H%M%S')
target="${BACKUP_DIR}/${DB_NAME}-${stamp}.sql.gz"
tmp=$(mktemp "${BACKUP_DIR}/.${DB_NAME}-${stamp}.XXXXXXXX.tmp")
trap 'rm -f -- "$tmp"' EXIT

# 单事务一致性快照（InnoDB），保留存储过程、触发器与事件，不阻塞前台读写。
/etc/xmu-judge/cli mariadb-dump \
    --no-defaults \
    --socket="$SOCKET" \
    --max-allowed-packet=128M \
    --single-transaction \
    --quick \
    --routines \
    --triggers \
    --events \
    --default-character-set=utf8mb4 \
    "$DB_NAME" | gzip -1 > "$tmp"

# 校验压缩包完整性、导出完成标记以及核心表结构存在。
gzip -t "$tmp"
if ! gzip -dc "$tmp" | tail -n 5 | grep -q 'Dump completed on'; then
    echo "备份文件缺少 Dump completed 结束标记，已中止。" >&2
    exit 1
fi
tables=$(gzip -dc "$tmp" | grep -oE '^CREATE TABLE `(problem|submission|user|xmu_person)`' | sort -u | wc -l)
if (( tables < 4 )); then
    echo "备份文件缺少核心表定义（仅匹配到 ${tables}/4），已中止。" >&2
    exit 1
fi

chmod 0640 "$tmp"
mv -fT "$tmp" "$target"
trap - EXIT

(cd "$BACKUP_DIR" && sha256sum "$(basename "$target")" > "$(basename "$target").sha256")
chmod 0640 "${target}.sha256"

# 始终保留本次备份。只轮转按时间戳命名且带校验文件的旧备份，跳过手工副本。
kept=1
mapfile -d '' -t archives < <(find "$BACKUP_DIR" -maxdepth 1 -type f -name "${DB_NAME}-*.sql.gz" -printf '%f\0' | sort -rz)
for name in "${archives[@]}"; do
    old="$BACKUP_DIR/$name"
    [[ "$old" != "$target" && -f "$old.sha256" && ! -L "$old.sha256" ]] || continue
    suffix=${name#"$DB_NAME-"}
    [[ "$suffix" =~ ^[0-9]{8}-[0-9]{6}\.sql\.gz$ ]] || continue
    if (( kept < KEEP )); then
        ((++kept))
    else
        rm -f -- "$old" "$old.sha256"
    fi
done

size=$(stat -c '%s' "$target")
echo "备份完成：${target}（${size} 字节，当前保留 ${kept} 份）。"
