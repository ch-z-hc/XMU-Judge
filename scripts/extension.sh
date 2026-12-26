#!/usr/bin/env bash
# DOMjudge 9.0.2 stores a production-only authoritative Composer class map.
set -euo pipefail
project=$(cd "$(dirname "$0")/.." && pwd)
cd "${1:?请指定 DOMserver 的 webapp 目录}"
[[ -e bin/console && -d src/Controller && -f vendor/autoload_runtime.php && -d public/js/custom ]] || {
    echo '找不到 DOMjudge 9.0.2 的应用文件，请检查 webapp 目录。' >&2
    exit 1
}
history_schema="SELECT 'xmu_history_ready' AS status FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('xmu_history_player', 'xmu_history_submission', 'xmu_history_detail')
    HAVING COUNT(*) = 3"
if ! php bin/console doctrine:query:sql "$history_schema" | grep -q 'xmu_history_ready'; then
    echo '请先按 MIGRATION.md 执行 scripts/virtual_participation.sql。' >&2
    exit 1
fi
feedback_schema="SELECT 'xmu_feedback_ready' AS status FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('xmu_feedback', 'xmu_feedback_message', 'xmu_feedback_image')
    HAVING COUNT(*) = 3"
if ! php bin/console doctrine:query:sql "$feedback_schema" | grep -q 'xmu_feedback_ready'; then
    echo '请先按 MIGRATION.md 执行 scripts/feedback.sql。' >&2
    exit 1
fi
session_schema="SELECT 'xmu_sessions_ready' FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'sessions' AND column_name IN ('xmu_account','xmu_device','xmu_browser','xmu_client','xmu_ip','xmu_login_at')
    HAVING COUNT(*) = 6"
if ! php bin/console doctrine:query:sql "$session_schema" | grep -q 'xmu_sessions_ready'; then
    echo '请先按 MIGRATION.md 执行 scripts/sessions.sql。' >&2
    exit 1
fi
mail_schema="SELECT 'xmu_mail_ready' FROM information_schema.columns WHERE table_schema = DATABASE()
    AND ((table_name = 'xmu_email_code' AND column_name IN ('lookup_key','digest','userid','expires_at','attempts'))
    OR (table_name = 'xmu_email_limit' AND column_name IN ('bucket','started_at','last_sent','sent')))
    HAVING COUNT(*) = 9"
if ! php bin/console doctrine:query:sql "$mail_schema" | grep -q 'xmu_mail_ready'; then
    echo '邮箱验证表尚未就绪。请按 MIGRATION.md 执行 scripts/email.sql。' >&2
    exit 1
fi
if [[ ! -f composer.json ]]; then
    config=$(mktemp .xmu-composer-XXXXXXXX.json)
    trap 'unlink "$config"' EXIT
    case "${2:-}" in
        *.tar.gz) tar -xOzf "$2" domjudge-9.0.2/webapp/composer.json >"$config" ;;
        *.json) cat "$2" >"$config" ;;
        *) echo '第二个参数需指定 9.0.2 官方源码包或其 webapp/composer.json 的绝对路径。' >&2; exit 1 ;;
    esac
    export COMPOSER="$config"
fi
# DOMjudge 9.0.2 导出静态榜单时，在内部请求和离线链接替换中写死了 JSON 路径。
if grep -qF '/public/submissions-data' src/Service/DOMJudgeService.php; then
    sed -i 's|/public/submissions-data|/submissions-data|g' src/Service/DOMJudgeService.php
fi
php "$project/scripts/branding.php"
while IFS= read -r -d '' file; do
    target=${file#"$project/extension/"}
    install -D -m 644 "$file" "$target"
done < <(find "$project/extension" -type f -print0)
# 旧文件不会被覆盖安装删除。只清理与已发布版本完全一致的文件。
while read -r digest legacy; do
    if [[ -f $legacy && ! -L $legacy ]] && echo "$digest  $legacy" | sha256sum --check --status; then
        unlink "$legacy"
    fi
done <<'LEGACY'
60a42828e2512d719cd995b8b89b673b9db255b50b93bfd1d731a0f833057e44 templates/xmu/virtual/setup.html.twig
bde9f9ed90058b319d64e60c5b382e4d1f182e0f2af47e32f277f5c6f7daa45c templates/xmu/partials/virtual_scoreboard.html.twig
5b2bbfb7e0786cc45e5eeb842dc2865f7e4fa33ac9094303d5a068fb00751990 src/Service/XmuQojAccount.php
77e4b0e49586d4521bd6f3a2f2b5b775bb4deba95bde35d5f05581436d286e57 templates/xmu/partials/loj_footer.html.twig
92b33cc34245fda746cdb52171289158e41ef82605bf3cfadaa3292aa6c152c0 public/images/xmu-x.svg
2fc29b303c93131da5b515dfba4871a6e9e7f627fce5303d0fb0883dae5a918b public/images/xmu-mark.svg
41bae043bc07528fd94ebd3822c63adaf1b098b60b75bfdb9789d5dcbb865276 src/Service/XmuCounterexample.php
205228dc5c574c2db689d93d3f5120148830b724af886943001467c85fdc8cdf src/Service/XmuHack.php
b1957bfd3d77a096a9d345fe84b67d90a0b2da2ad9b9ae5e814efa574637f538 src/Service/XmuHackQueue.php
9f28ef39088649f5b38e38efa620300d70a0b97613eeba08df2666543d9852da src/Service/XmuPracticeJudgeService.php
2f398a698cb9e95d94787dab190da141d7d65ee239d11d6b686e9de49eca6df0 templates/xmu/hack_review.html.twig
2663473b87d987033d18a2a4772333c80e5518a533c238e6669a87f9e4505a90 public/js/custom/xmu-rating.js
0b38cfd22a9eb0b61761f4814963537effc1701ddbbf5f978934e5b3958c1e77 src/Controller/XmuSubmitController.php
dbf94a1cbabd989afcc0b5297944eab09114a920f166ee9c837d3fd68b2083ed templates/xmu/partials/submit_client.html.twig
9dddeea4a7647d17ac1eedb7b7c0459869da0c36f14fd6a1327f8273212c3b6a resources/submit/submit
e5fc7c9bd6d497732375d09fd2301bb1baca604188eedbe5c9d4c5d31781826f resources/submit/COPYING
LEGACY
composer dump-autoload --no-plugins --no-scripts --no-dev -o -a
php bin/console cache:clear --no-warmup
php bin/console debug:router xmu_rating >/dev/null
