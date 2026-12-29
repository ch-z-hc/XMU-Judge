#!/bin/sh
# XMUOJ submit one-line installer for Linux and macOS.
# Install:   curl -fsSL https://xmuxcpc.cn/tools/submit/install.sh | sh
# Uninstall: curl -fsSL https://xmuxcpc.cn/tools/submit/install.sh | sh -s -- --uninstall

set -eu

URL="${XMU_SUBMIT_URL:-https://xmuxcpc.cn/tools/submit/xmu-submit-unix.tar.gz}"
TAR_SHA256='{{unix_tar_sha256}}'
BIN_SHA256='{{unix_bin_sha256}}'
VERSION='XMUOJ submit {{version}}'

die() {
    printf '%s\n' "$*" >&2
    exit 1
}

sha256_file() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum < "$1" | awk '{print $1}'
    elif command -v shasum >/dev/null 2>&1; then
        shasum -a 256 < "$1" | awk '{print $1}'
    elif command -v python3 >/dev/null 2>&1; then
        python3 -c 'import hashlib,sys;print(hashlib.sha256(open(sys.argv[1],"rb").read()).hexdigest())' "$1"
    else
        die '缺少 sha256sum、shasum 或 python3，无法校验安装包。'
    fi
}

download() {
    if command -v curl >/dev/null 2>&1; then
        curl -fsSL --max-redirs 0 --connect-timeout 15 --max-time 90 -o "$2" "$1"
    elif command -v wget >/dev/null 2>&1; then
        wget -q --max-redirect=0 --timeout=90 -O "$2" "$1"
    else
        die '未找到 curl 或 wget，无法下载安装包。'
    fi
}

OS="$(uname -s 2>/dev/null || printf '')"
case "$OS" in
    Linux|Darwin) ;;
    *) die "当前系统（${OS:-unknown}）暂不支持此脚本；Windows 请使用 PowerShell 安装命令。" ;;
esac

[ -n "${HOME:-}" ] && [ -d "$HOME" ] || die '无法确定当前用户主目录 HOME。'

BIN_DIR="$HOME/.local/bin"
TARGET="$BIN_DIR/submit"
OWNER="$BIN_DIR/.xmu-submit"

remove_rc_lines() {
    tmp_rc=
    trap '[ -z "$tmp_rc" ] || rm -f "$tmp_rc"' EXIT
    cr="$(printf '\r')"
    for rc in "$HOME/.zshrc" "$HOME/.bashrc" "$HOME/.bash_profile" "$HOME/.profile" "$HOME/.config/fish/config.fish"; do
        [ -L "$rc" ] && continue
        [ -f "$rc" ] || continue
        for path in "$rc" "${rc%/*}"; do
            [ -w "$path" ] && [ -n "$(find "$path" -prune \( -perm -200 -o -perm -020 -o -perm -002 \) -print)" ] || continue 2
        done
        # 只移除 install.py 写入的完整行，保留用户自己的注释和文件权限。
        case "$rc" in
            */config.fish) line='fish_add_path "$HOME/.local/bin" # XMUOJ submit' ;;
            *) line='export PATH="$HOME/.local/bin:$PATH" # XMUOJ submit' ;;
        esac
        LC_ALL=C grep -Fxq -e "$line" -e "$line$cr" "$rc" || continue
        tmp_rc="$(mktemp "${rc}.xmu-tmp.XXXXXX")"
        cp -p "$rc" "$tmp_rc"
        # 延后一行输出，避免给用户后来追加的末行补换行。
        last="$(tail -c 1 "$rc")"
        lf=0
        [ -n "$last" ] || lf=1
        LC_ALL=C awk -v line="$line" -v lf="$lf" '
            keep { print prev }
            { prev = $0; keep = ($0 != line && $0 != line "\r") }
            END { if (keep) printf "%s%s", prev, lf ? "\n" : "" }
        ' "$rc" > "$tmp_rc"
        mv "$tmp_rc" "$rc"
        tmp_rc=
    done
}

if [ "${1:-}" = "--uninstall" ]; then
    [ "$#" -le 1 ] || die '用法：install.sh [--uninstall]'
    for p in "$BIN_DIR" "$TARGET" "$OWNER"; do
        [ -L "$p" ] && die '安装位置包含符号链接，未更改。'
    done
    if [ -e "$TARGET" ] || [ -e "$OWNER" ]; then
        [ -f "$TARGET" ] && [ -f "$OWNER" ] || die '安装位置已有其他文件，未更改。'
        actual="$(sha256_file "$TARGET")"
        LC_ALL=C awk -v expected="xmu-submit $actual" '
            { sub(/\r$/, "") }
            NR == 1 && $0 != expected { bad = 1 }
            NR == 2 && $0 !~ /^[01]$/ { bad = 1 }
            END { exit (bad || NR != 2) }
        ' "$OWNER" || die '安装内容已变更，未删除。'
        rm -f "$TARGET" "$OWNER"
        remove_rc_lines
        printf '%s\n' '已卸载 XMUOJ submit。'
    else
        printf '%s\n' '当前用户尚未安装 XMUOJ submit。'
    fi
    exit 0
fi

[ "$#" -eq 0 ] || die '用法：install.sh [--uninstall]'

if ! command -v python3 >/dev/null 2>&1; then
    if [ "$OS" = "Darwin" ]; then
        die '未找到 python3。请先运行 xcode-select --install 或 brew install python 后再试。'
    fi
    die '未找到 python3。请先安装 Python 3.9 或更高版本后再试。'
fi

if ! python3 -c 'import sys; raise SystemExit(0 if sys.version_info >= (3, 9) else 1)'; then
    die '需要 Python 3.9 或更高版本。'
fi

for p in "$BIN_DIR" "$TARGET" "$OWNER"; do
    [ -L "$p" ] && die '安装位置包含符号链接，未更改。'
done

TMP_BASE="${TMPDIR:-/tmp}"
TMP_BASE="${TMP_BASE%/}"
WORK="$(mktemp -d "${TMP_BASE:-/tmp}/xmu-submit.XXXXXX")"
cleanup() {
    rm -rf "$WORK"
}
trap cleanup EXIT INT TERM

ARCHIVE="$WORK/xmu-submit-unix.tar.gz"
download "$URL" "$ARCHIVE" || die '下载安装包失败，请检查网络连接。'

ACTUAL_TAR="$(sha256_file "$ARCHIVE")"
[ "$ACTUAL_TAR" = "$TAR_SHA256" ] || die '安装包 SHA-256 校验失败，已停止安装。'

tar -xzf "$ARCHIVE" -C "$WORK" || die '解压安装包失败。'

PKG_DIR="$WORK/xmu-submit-unix"
SETUP_BIN="$PKG_DIR/submit"
SETUP_PY="$PKG_DIR/install.py"
[ -f "$SETUP_BIN" ] && [ -f "$SETUP_PY" ] || die '安装包内容不完整，已停止安装。'

ACTUAL_BIN="$(sha256_file "$SETUP_BIN")"
[ "$ACTUAL_BIN" = "$BIN_SHA256" ] || die '程序 SHA-256 校验失败，已停止安装。'

CHECK_VER="$(python3 "$SETUP_BIN" --version 2>/dev/null || true)"
[ "$CHECK_VER" = "$VERSION" ] || die '程序版本校验失败，已停止安装。'

python3 "$SETUP_PY"

INSTALLED_SHA="$(sha256_file "$TARGET")"
[ "$INSTALLED_SHA" = "$BIN_SHA256" ] || die '安装后的程序校验失败。'

INSTALLED_VER="$("$TARGET" --version 2>/dev/null || true)"
[ "$INSTALLED_VER" = "$VERSION" ] || die '安装后的版本校验失败。'

printf '%s  |  %s\n' "$VERSION" 'submit --help'
