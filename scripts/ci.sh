#!/usr/bin/env bash
# 本地与 GitHub Actions 共用的分层回归测试入口。
# 默认只读运行第 1 层；传入 --webapp <dir>（或本机存在 DOMserver webapp 时）自动加跑第 2 层。
# 用法：
#   bash scripts/ci.sh [--offline] [--webapp <dir>] [--php <bin>]
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
cd "$ROOT"

MODE=auto
WEBAPP=""
PHP_BIN=""

while [[ $# -gt 0 ]]; do
    case "$1" in
        --offline) MODE=offline; shift ;;
        --tier2) MODE=tier2; shift ;;
        --webapp) WEBAPP="${2:?缺少 webapp 路径}"; shift 2 ;;
        --php) PHP_BIN="${2:?缺少 php 路径}"; shift 2 ;;
        *) echo "未知参数：$1" >&2; exit 2 ;;
    esac
done

if [[ -n "$PHP_BIN" ]]; then
    PHP_CMD=("$PHP_BIN")
elif [[ -x /etc/xmu-judge/cli ]]; then
    PHP_CMD=(/etc/xmu-judge/cli php)
else
    PHP_CMD=(php)
fi

if [[ -z "$WEBAPP" && "$MODE" != offline && -f /var/lib/xmu-judge/domserver/webapp/vendor/autoload.php ]]; then
    WEBAPP=/var/lib/xmu-judge/domserver/webapp
fi

section() {
    printf '\n=== %s ===\n' "$1"
}

section "第 1 层：语法与静态检查"
while IFS= read -r -d '' file; do
    "${PHP_CMD[@]}" -l "$file" >/dev/null
done < <(find extension/src scripts tests -name '*.php' -print0 | sort -z)
echo "PHP 语法检查通过。"

while IFS= read -r -d '' file; do
    bash -n "$file"
done < <(find scripts -name '*.sh' -print0 | sort -z)
sh -n cli/submit/packaging/install.sh
echo "Shell 语法检查通过。"

python3 -B -c '
import pathlib
files = sorted(
    list(pathlib.Path("cli/submit").rglob("*.py"))
    + list(pathlib.Path("scripts").rglob("*.py"))
    + list(pathlib.Path("extension/resources/qoj").rglob("*.py"))
    + list(pathlib.Path("tests").glob("*.py"))
)
checked = 0
for path in files:
    if "__pycache__" in path.parts:
        continue
    compile(path.read_text(encoding="utf-8"), str(path), "exec")
    checked += 1
print(f"Python 语法检查通过（{checked} 个文件）。")
'

if command -v node >/dev/null 2>&1; then
    while IFS= read -r -d '' file; do
        if [[ "$file" == "extension/public/js/xmu-submission.js" || "$file" == "extension/public/js/xmu-vp-engine.js" || "$file" == "extension/public/js/xmu-board-scrub.js" ]]; then
            node --input-type=module --check < "$file"
        else
            node --check "$file"
        fi
    done < <(find extension/public/js -maxdepth 2 -name '*.js' ! -path 'extension/public/js/loj/*' -print0 | sort -z)
    for file in scripts/*.cjs extension/resources/qoj/connector/*.js; do
        node --check "$file"
    done
    node --test tests/contest_labels.mjs tests/vp_engine.mjs
    echo "JavaScript 语法与单元测试通过。"
else
    echo "跳过 JS 检查（当前环境未安装 node）。"
fi

section "第 1 层：纯离线 PHP / Python / CLI 单元测试"
"${PHP_CMD[@]}" tests/schema_safety.php
for test_file in \
    tests/problem_review.php \
    tests/review_repair.php \
    tests/review_privacy.php \
    tests/review_counterexample.php \
    tests/assist_approval.php \
    tests/problem_trial.php \
    tests/statement_lint.php \
    tests/rating.php \
    tests/awards.php \
    tests/season_summary.php; do
    "${PHP_CMD[@]}" "$test_file"
done

python3 -B tests/email_conflicts.py
python3 -B tests/backup_db.py
python3 -B tests/transfer.py
python3 -B tests/problems.py
python3 -B tests/qoj.py
python3 -IB tests/assist_api.py
python3 -IB tests/trial_diagnostics.py
python3 -B -m unittest discover -s cli/submit/tests -q
echo "第 1 层全部通过。"

if [[ "$MODE" == offline ]]; then
    exit 0
fi

if [[ -z "$WEBAPP" ]]; then
    if [[ "$MODE" == tier2 ]]; then
        echo "第 2 层需要指定 --webapp <domjudge-webapp 目录>。" >&2
        exit 1
    fi
    echo "未指定 --webapp，跳过第 2 层（DOMjudge 类库与模板契约检查）。"
    exit 0
fi

section "第 2 层：DOMjudge 9.0.2 类库离线测试与模板锚点契约"
"${PHP_CMD[@]}" tests/schema_safety.php "$WEBAPP"
"${PHP_CMD[@]}" tests/assist_config.php "$WEBAPP"
"${PHP_CMD[@]}" tests/contest_access_guards.php "$WEBAPP"
"${PHP_CMD[@]}" tests/account_writes.php "$WEBAPP"
"${PHP_CMD[@]}" tests/worker_events.php "$WEBAPP"
"${PHP_CMD[@]}" tests/review_statement.php "$WEBAPP"
"${PHP_CMD[@]}" tests/statement_isolation.php "$WEBAPP"
"${PHP_CMD[@]}" tests/virtual_participation.php "$WEBAPP" --offline
"${PHP_CMD[@]}" tests/problem_download.php "$WEBAPP"
"${PHP_CMD[@]}" tests/images.php "$WEBAPP"
"${PHP_CMD[@]}" tests/ccpc_format.php "$WEBAPP"

# 只在临时副本上验证 API 和模板适配，保持运行目录不变。
if [[ -d "$WEBAPP/templates" ]]; then
    tmp=$(mktemp -d)
    trap 'rm -rf -- "$tmp"' EXIT
    api=src/Controller/API/SubmissionController.php
    mkdir -p "$tmp/src/Controller/API"
    cp "$WEBAPP/$api" "$tmp/$api"
    (
        cd "$tmp"
        "${PHP_CMD[@]}" "$ROOT/scripts/submission-files.php"
        "${PHP_CMD[@]}" -l "$api"
        cp "$api" first-install.php
        "${PHP_CMD[@]}" "$ROOT/scripts/submission-files.php"
        cmp "$api" first-install.php
    )
    echo "DOMjudge 9.0.2 提交 API 适配及重复安装检查通过。"
    cp -a "$WEBAPP/templates" "$tmp/templates"
    rm -rf "$tmp/templates/xmu"
    (cd "$tmp" && "${PHP_CMD[@]}" "$ROOT/scripts/branding.php")
    echo "DOMjudge 9.0.2 模板替换契约（branding.php / jury.php / jury_views.php）检查通过。"
fi

echo "第 1 + 第 2 层全部通过。"
