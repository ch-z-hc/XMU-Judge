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
    WHERE table_schema = DATABASE() AND table_name IN ('xmu_contest_registration', 'xmu_history_player',
        'xmu_history_submission', 'xmu_history_detail', 'xmu_virtual_participation', 'xmu_virtual_submission')
    HAVING COUNT(*) = 6"
if ! php bin/console doctrine:query:sql "$history_schema" | grep -q 'xmu_history_ready'; then
    echo '请先按 MIGRATION.md 执行 scripts/contest_registration.sql 和 scripts/virtual_participation.sql。' >&2
    exit 1
fi
srk_vp_schema="SELECT 'xmu_srk_vp_ready' AS status FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('xmu_contest_format', 'xmu_srk_vp')
    HAVING COUNT(*) = 2"
if ! php bin/console doctrine:query:sql "$srk_vp_schema" | grep -q 'xmu_srk_vp_ready'; then
    echo '请先按 MIGRATION.md 执行 scripts/srk_vp.sql。' >&2
    exit 1
fi
deleted_schema="SELECT 'xmu_problem_deleted_ready' AS status FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'xmu_problem_deleted'
      AND ((column_name = 'probid' AND column_key = 'PRI')
        OR (column_name = 'deleted_at' AND column_default LIKE 'current_timestamp%')
        OR (column_name = 'deleted_by' AND is_nullable = 'YES'))
    HAVING COUNT(*) = 3 AND (SELECT COUNT(DISTINCT referenced_table_name)
      FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()
        AND table_name = 'xmu_problem_deleted' AND ((referenced_table_name = 'problem' AND delete_rule = 'CASCADE')
          OR (referenced_table_name = 'user' AND delete_rule = 'SET NULL'))) = 2"
if ! php bin/console doctrine:query:sql "$deleted_schema" | grep -q 'xmu_problem_deleted_ready'; then
    echo '请先按 MIGRATION.md 执行 scripts/problem_deleted.sql。' >&2
    exit 1
fi
build_schema="SELECT 'xmu_build_ready' AS status FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'xmu_problem_build'
      AND column_name IN ('probid','userid','version','state','fingerprint','draft','message','report','package','updated_at')
      AND (column_name <> 'package' OR data_type = 'longblob')
    HAVING COUNT(*) = 10"
if ! php bin/console doctrine:query:sql "$build_schema" | grep -q 'xmu_build_ready'; then
    echo '请先按 MIGRATION.md 执行 scripts/build.sql。' >&2
    exit 1
fi
private_schema="SELECT 'xmu_private_ready' AS status FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'xmu_private_submission'
      AND column_name IN ('submitid','probid','userid','langid','sourcecode','fingerprint',
                          'state','result','message','report','submittime')
      AND (column_name <> 'submitid' OR (column_key = 'PRI' AND extra LIKE '%auto_increment%'))
    HAVING COUNT(*) = 11 AND (SELECT COUNT(DISTINCT referenced_table_name)
      FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()
        AND table_name = 'xmu_private_submission' AND referenced_table_name IN ('problem','user')
        AND delete_rule = 'CASCADE') = 2"
if ! php bin/console doctrine:query:sql "$private_schema" | grep -q 'xmu_private_ready'; then
    echo '请先按 MIGRATION.md 执行 scripts/private_submission.sql。' >&2
    exit 1
fi
feedback_schema="SELECT 'xmu_feedback_ready' AS status FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('xmu_feedback', 'xmu_feedback_message', 'xmu_feedback_image')
    HAVING COUNT(*) = 3"
if ! php bin/console doctrine:query:sql "$feedback_schema" | grep -q 'xmu_feedback_ready'; then
    echo '请先按 MIGRATION.md 执行 scripts/feedback.sql。' >&2
    exit 1
fi
# 旧版奖项表不能保存「不关联」。在替换页面前检查所需列与升级状态。
award_schema="SELECT 'xmu_awards_ready' AS status FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'xmu_season_award'
      AND column_name IN ('event_key', 'team_name', 'member_name', 'userid')
    HAVING COUNT(*) = 4 AND SUM(column_name = 'userid' AND is_nullable = 'YES') = 1"
if ! php bin/console doctrine:query:sql "$award_schema" | grep -q 'xmu_awards_ready'; then
    echo '赛季奖项表尚未就绪。请核对数据库连接并按 MIGRATION.md 执行 scripts/awards.sql。' >&2
    exit 1
fi
members_schema="SELECT 'xmu_registration_ready' AS status FROM information_schema.columns
    WHERE table_schema = DATABASE() AND ((table_name = 'xmu_person' AND column_name = 'grade')
    OR (table_name = 'xmu_team_invite' AND column_name IN ('inviteid','teamid','userid','captainid')))
    HAVING COUNT(*) = 5"
if ! php bin/console doctrine:query:sql "$members_schema" | grep -q 'xmu_registration_ready'; then
    echo '注册所需的年级和邀请表尚未就绪。请按 MIGRATION.md 执行 scripts/members.sql。' >&2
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
php "$project/scripts/submission-files.php"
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
d2fc20d766d411b2a97d1e63201e701a42f2ed2e6f62461bc2fb9f2aecf942cc public/css/xmu-contest-form.css
6e618344335cc436ffd25deba4f4cb5a60ca6c3a4832e67f236ca43922f74eea public/fonts/ibmplexmono.woff2
7607354f1c7c3affaa83d5efbc70b35528d5f4a9d2976f5537c21a5ffc9caa90 public/fonts/inter.woff2
7ca3ba25ba03c4535da0078ecb75e840603d447b440b4a28b10c748603beab02 public/images/xmu-crest.jpg
42d4e2ef80c3e7ee70eef971b6986c9418fcf2682431f595647e634d88b5b7f5 public/images/xmu-wordmark.png
31091f731c440d6e8eaf37d4a188f65ae3b561128efbb6c14d2c3d6a344d2cb3 templates/xmu/manage/form.html.twig
6ef3c52b502d5b1121517eea4c9790ed246ddc6830d9fed894433872ab5f5a68 templates/xmu/manage/import.html.twig
1f186be5bfd3336d1ad0dca4b0fbfd51770949449352534f802cb3d8ed7f52de templates/xmu/manage/index.html.twig
54edf6f0d28b2473954f5f0462fdf276db4905ab4507b70a6031ce03262d3979 templates/xmu/manage/show.html.twig
4245c6607f2974209479d19382fb74db812410ce208d3cbbcdeefa19448efe87 templates/xmu/problemset/manage.html.twig
74f56d5c8bf17860afc414a175f14e8ea7f11f23cd1b22cb3e029c505cecd9b1 templates/xmu/partials/board_summary.html.twig
d73bdd09589652b8e507d90ddcb8dac052c210691fdcfe25577579230edb3abe templates/xmu/partials/cli_submit.html.twig
60a42828e2512d719cd995b8b89b673b9db255b50b93bfd1d731a0f833057e44 templates/xmu/virtual/setup.html.twig
bde9f9ed90058b319d64e60c5b382e4d1f182e0f2af47e32f277f5c6f7daa45c templates/xmu/partials/virtual_scoreboard.html.twig
5b2bbfb7e0786cc45e5eeb842dc2865f7e4fa33ac9094303d5a068fb00751990 src/Service/XmuQojAccount.php
77e4b0e49586d4521bd6f3a2f2b5b775bb4deba95bde35d5f05581436d286e57 templates/xmu/partials/loj_footer.html.twig
ee95637c3a505416c756195bf0b1837caa0429dbb287049f5b44a01954204fd7 templates/xmu/partials/jury_footer.html.twig
2e87af61d577a956a42301905509bc93de0f3f474b8f80a001cbb3af9b67e310 templates/xmu/partials/jury_footer.html.twig
5dbc2a4377247b908abee2daa86bc6fe9d4c0cdd6bb5a9e4f6adc97b673ec0b7 public/images/xmu-egret-small.svg
fef7874d64e2fb55e8275546ee8c0be4e0a40899ad7db8cca7c2eecfcfe3d765 public/images/xmu-egret.svg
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
php bin/console cache:clear
php bin/console debug:router xmu_rating >/dev/null
