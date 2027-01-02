<?php declare(strict_types=1);

// 从已安装的 DOMjudge 9.0.2 模板生成 XMU 覆盖文件，保留原版登录流程和榜单刷新逻辑。
// 只替换模板源码里的固定片段，不处理渲染后的用户输入。
$wordmark = [
    '<img class="mb-4" src="{{ asset(\'images/DOMjudgelogo.svg\') }}" alt="DOMjudge" width="72">' =>
        "{% include 'xmu/partials/xmu_wordmark.html.twig' %}",
];
$contestPages = ["default('DOMjudge')" => "default('')"];
// 桌面榜和手机榜的原始旗帜单元格仅缩进不同。
$flagCell = <<<'TWIG'
<td class="scoreaf cl{{ colorClass }}">
    {% if showFlags %}
        {% if score.team.affiliation %}
            {% set link = null %}
            {% if jury %}
                {% set link = path('jury_team_affiliation', {'affilId': score.team.affiliation.affilid}) %}
            {% endif %}
            <a {% if link %}href="{{ link }}"{% endif %}>
                {{ score.team.affiliation.country|countryFlag }}
            </a>
        {% endif %}
    {% endif %}
</td>
TWIG;
$flagCells = [];
foreach ([12, 8] as $spaces) {
    $flagCells[str_replace("\n", "\n" . str_repeat(' ', $spaces), $flagCell)] = <<<'TWIG'
{% if showFlags %}
    <td class="scoreaf cl{{ colorClass }}">
        {% include 'xmu/partials/board_image.html.twig' with {
            id: score.team.teamid, name: score.team.effectiveName, linked: xmuBoard and not static and score.team.teamid > 0
        } %}
    </td>
{% endif %}
TWIG;
}
$nameHeading = '<th title="team name" scope="col" colspan="{{ teamColspan }}">team</th>';
$boardTitle = [
    "Scoreboard {{ contest.shortname | default('') }} - {{ parent() }}" => '榜单',
];
$submitFields = [
    'Submit {% if problem is not null %}problem {{ problem.name }}{% endif %}' => 'Submit',
    '<i class="fas fa-cloud-upload-alt"></i> Submit' => 'Submit',
    '{{ form_row(form.code) }}' => "{% include 'xmu/partials/practice_fields.html.twig' %}",
    '{{ form_row(form.problem) }}' => '',
    '{{ form_row(form.language) }}' => '',
    '{{ form_row(form.entry_point) }}' => '',
];
$teamModal = [
    '{% block title %}' => <<<'TWIG'
{% set profileModal = team.category.externalid|default('') in ['xmu-solo', 'xmu-team'] %}
{% set size = profileModal ? 'md' : 'lg' %}
{% if profileModal %}{% set modalId = 'xmu-profile-dialog' %}{% endif %}
{% block title %}
TWIG,
    '{{ team.effectiveName }}' => <<<'TWIG'
{% if profileModal %}{% include 'xmu/partials/profile_account.html.twig' %}{% else %}{{ team.effectiveName }}{% endif %}
TWIG,
    "with {size: 6}" => "with {size: profileModal ? 12 : 6}",
    '{% block content %}' => "{% block closeButtonText %}关闭{% endblock %}\n{% block content %}",
];
$teamPage = [
    '{% if team is not empty %}{{ team.effectiveName }} - {% endif %}{{ parent() }}' =>
        "{{ team.effectiveName|default('参赛资料') }}",
    '{% block content %}' => <<<'TWIG'
{% block extrahead %}
    {{ parent() }}
    {% include 'xmu/partials/loj_head.html.twig' %}
{% endblock %}

{% block messages %}{% endblock %}
{% block content %}
    {% if team.category.externalid|default('') == 'xmu-solo' %}
        {% include 'xmu/partials/person_history.html.twig' %}
    {% else %}
    {% set profileModal = team.category.externalid|default('') == 'xmu-team' %}
    <main class="ui main container xmu-profile">
      <div class="padding">
        {% include 'xmu/partials/flashes.html.twig' %}
        <div class="ui segment">
TWIG,
    '<h1 class="mt-3">{{ team.effectiveName }}</h1>' => <<<'TWIG'
{% if profileModal %}
            <h1 class="xmu-profile-header">{% include 'xmu/partials/profile_account.html.twig' %}</h1>
        {% else %}
            <h1 class="ui large dividing header text-break">{{ team.effectiveName }}</h1>
        {% endif %}
TWIG,
    "{% include 'partials/team.html.twig' %}" => <<<'TWIG'
{% include 'partials/team.html.twig' with {size: 12} %}
        </div>
      </div>
    </main>
    {% endif %}
TWIG,
];
// 站内资源与上游版本号独立，扩展更新后旧标签页也会请求新文件。
$assets = glob(__DIR__ . '/../extension/public/{js,css}/custom/*.{js,css}', GLOB_BRACE);
$revision = substr(hash('sha256', implode('', array_map(static fn($path) => hash_file('sha256', $path), $assets))), 0, 12);
$juryRevision = substr(hash_file('sha256', __DIR__ . '/../extension/public/css/xmu-jury.css'), 0, 12);
$changes = [
    'base' => [
        '{% if refresh is defined and refresh %}' => <<<'TWIG'
{% if refresh is defined and refresh %}
        {% if refresh.ajax|default(false) and (routeName starts with 'jury_' or routeName in ['team_index', 'team_scoreboard', 'public_index', 'xmu_virtual_view', 'xmu_after_view']) %}
        window.xmuWatchContestRefresh?.('{{ refresh.url|e('js') }}', {{ refresh.after }});
        {% endif %}
TWIG,
        '<div class="container-fluid">' => '<div class="container-fluid{% block container_classes %}{% endblock %}">',
        '<html lang="en">' => <<<'TWIG'
{% set routeName = app.request.attributes.get('_route')|default('') %}
{# 赛内使用 DOMjudge 的 Bootstrap 样式。共享基础模板的个人资料、办赛和评委页面仍用赛外样式。 #}
{% set contestLayout = status_code is not defined and (
    routeName starts with 'xmu_virtual_' or routeName starts with 'xmu_after_' or routeName == 'xmu_team_source' or routeName == 'xmu_vp_show'
    or ((routeName starts with 'team_' or routeName == 'xmu_team_problem') and routeName != 'team_team' and current_team_contest|default(false))
    or (routeName in ['public_index', 'public_problems', 'public_submissions', 'xmu_public_problem'] and current_public_contest|default(false))
) %}
<html{% if contestLayout %} data-xmu-contest{% endif %} lang="{{ (status_code is defined or routeName starts with 'jury_' or routeName starts with 'analysis_' or routeName starts with 'xmu_problemset' or routeName starts with 'xmu_manage_' or routeName starts with 'xmu_virtual_' or routeName in ['login','register','xmu_register','xmu_register_team','xmu_password_reset','xmu_change_email','xmu_sessions','xmu_teams','xmu_home','xmu_contests','xmu_tracker','xmu_submissions','xmu_submission','xmu_after_code','xmu_after_history','xmu_rating','xmu_seasons','xmu_guide','xmu_profile','xmu_members','public_team','team_team']) ? 'zh-CN' : 'en' }}">
TWIG,
        "{% for file in customAssetFiles('css') %}" => <<<'TWIG'
{% set styles = customAssetFiles('css') %}
    {% for file in styles|filter(file => contestLayout ? file != 'xmu-components.css' : file not in ['xmu-competition.css', 'xmu-practice.css']) %}
TWIG,
        "{{ asset('js/custom/' ~ file) }}" => "{{ asset('js/custom/' ~ file) }}{{ '?' in asset('js/custom/' ~ file) ? '&amp;' : '?' }}xmu=$revision",
        "{{ asset('css/custom/' ~ file) }}" => "{{ asset('css/custom/' ~ file) }}{{ '?' in asset('css/custom/' ~ file) ? '&amp;' : '?' }}xmu=$revision",
        '<title>{% block title %}DOMjudge{% endblock %}</title>' =>
            "{% set pageTitle %}{% block title %}{% if status_code is defined %}{{ status_code }} {{ status_text }}{% endif %}{% endblock %}{% endset %}",
        '<link rel="icon" href="{{ asset(\'favicon.ico\') }}">' =>
            "{% include 'xmu/partials/browser_tab.html.twig' with {pageTitle:pageTitle} only %}",
        '</head>' => "{% block jury_styles %}{% endblock %}\n</head>",
    ],
    // C++ 两个版本共用文件扩展名。原生 switch 取首个匹配项，文件自动识别优先沿用 cpp。
    'partials/javascript_language_detect' => [
        'switch (ext) {' => <<<'TWIG'
{% set submission_languages = submission_languages|filter(lang => lang.langid != 'cpp23')
            |merge(submission_languages|filter(lang => lang.langid == 'cpp23')) %}
        switch (ext) {
TWIG,
    ],
    'partials/problem_list' => [
        "{{ contest.name | default('Contest') }}" => "{{ contest.name|default('Contest')|xmu_contest_label }}",
        <<<'TWIG'
                                        <h4 class="card-subtitle mb-2 text-muted">
                                            Type: {{ problem.problem.typesAsString }}
                                        </h4>
TWIG => <<<'TWIG'
                                        {% if is_granted('ROLE_JURY') or problem.problem.typesAsString != 'pass-fail' %}
                                            <h4 class="card-subtitle mb-2 text-muted">Type: {{ problem.problem.typesAsString }}</h4>
                                        {% endif %}
TWIG,
    ],
    'team/problems' => [
        "'partials/problem_list.html.twig'" => "'xmu/partials/contest_problems.html.twig'",
        "Contest problems {{ current_team_contest.shortname | default('') }} - {{ parent() }}" => '题单',
        'show_submit_button: true,' => "show_submit_button: (current_team_contest and not current_team_contest.freezeData.stopped and app.request.attributes.get('xmu').canSubmit|default(false)) or is_granted('ROLE_JURY'),",
    ],
    'public/problems' => [
        "'partials/problem_list.html.twig'" => "'xmu/partials/contest_problems.html.twig'",
        "Contest problems {{ current_public_contest.shortname | default('') }} - {{ parent() }}" => '题单',
    ],
    'team/partials/index_content' => [
        '<div id="teamscoresummary">' => '{% if vp is not defined or not state.official %}<div id="teamscoresummary">',
        '<div class="mt-4" data-flash-messages>' => '{% endif %}<div class="mt-4" data-flash-messages>',
        '<div class="m-1">' => '{% if vp is not defined %}<div class="xmu-clarify">',
        "Request clarification\n                </a>\n            </div>" =>
            "Request clarification\n                </a>\n            </div>{% endif %}",
    ],
    'team/partials/clarification_list' => [
        '<div class="table-wrapper">' => '<div class="table-wrapper table-responsive xmu-clarifications">',
        'data-ajax-modal-after="markSeen"' =>
            '{% if app.request.attributes.get(\'_route\') == \'team_index\' %}data-ajax-modal-after="markSeen"{% endif %}',
        "path('team_clarification', {clarId: clarification.clarid})" =>
            <<<'TWIG'
vp is defined or xmuArchive|default(false)
                ? path(vp is defined ? 'xmu_virtual_clarification' : 'xmu_after_clarification', {cid: contest.cid, clarId: clarification.clarid})
                : path('team_clarification', {clarId: clarification.clarid})
TWIG,
        'team.unreadClarifications.contains(clarification)' =>
            'vp is not defined and not xmuArchive|default(false) and team.unreadClarifications.contains(clarification)',
        'clarification.submittime | printtime(null, clarification.contest)' =>
            '(clarification.submittime + (replayOffset ?? 0)) | printtime(null, vp is defined ? contest : clarification.contest)',
    ],
    'team/partials/clarification' => [
        'clarification.submittime | printtimeHover(clarification.contest)' =>
            '(clarification.submittime + (replayOffset ?? 0)) | printtimeHover(vp is defined ? contest : clarification.contest)',
    ],
    'team/index' => [
        '{{ team.effectiveName }} - {{ parent() }}' => '提交记录',
    ],
    'team/scoreboard' => $boardTitle,
    'public/scoreboard' => $boardTitle,
    'team/submission' => [
        'Submission details - {{ parent() }}' =>
            "{{ xmuSourceOnly is defined ? '源码' : '提交' }} #{{ app.request.attributes.get('submitId') }}",
        "{% include 'team/partials/submission.html.twig' %}" =>
            "<div class=\"col-xl-8 mx-auto\">{% include 'team/partials/submission.html.twig' %}</div>",
    ],
    'team/docs' => ['{% block title %}Documentation - {{ parent() }}{% endblock %}' => '{% block title %}使用文档{% endblock %}'],
    'team/languages' => ['{% block title %}Allowed Languages{% endblock %}' => '{% block title %}编程语言{% endblock %}'],
    'team/print' => ['{% block title %}Print - {{ parent() }}{% endblock %}' => '{% block title %}打印{% endblock %}'],
    'team/print_result' => ['{% block title %}{{ parent() }} - Print{% endblock %}' => '{% block title %}打印结果{% endblock %}'],
    'team/clarification_add' => [
        'Send clarification request - {{ parent() }}' => '提问',
        'card card-body clarificationform' => 'card card-body clarificationform mx-auto',
    ],
    'team/clarifications_by_problem' => [
        'View clarifications for problem {{ problem.name }}' => '题目答疑',
        'problem | problemBadgeForContest' => 'problem | problemBadgeForContest(vp is defined ? contest : null)',
    ],
    'public/team_submissions' => [
        'problem.externalId' => 'problem.shortname',
        '{% if team is not empty %}Submissions for team {{ team.effectiveName }} on problem {{ problem.problem.name }} - {% endif %}{{ parent() }}' => '提交记录',
    ],
    'team/clarification' => ['View clarification - {{ parent() }}' => '答疑'],
    'team/clarification_modal' => [],
    'team/submit' => $submitFields + [
        'Submit - {{ parent() }}' => '提交代码',
    ],
    'team/submit_modal' => $submitFields + [
        '<div class="alert d-none" id="files_selected"></div>' => '',
        'const files = event.target.files;' => "const files = event.target.files;\n            if (!files.length) return;",
        // 文件名只按文本显示，保留无效字符以便核对。
        '<span class="filename">${file.name}</span>' => '<span class="filename"></span>',
        'filesSelected.html(result);' =>
            "filesSelected.html(result).find('.filename').each((i, item) => item.textContent = files[i].name);",
        // 快速重开时，上个弹窗可能还在淡出。只给刚追加的弹窗绑定文件提示。
        "const fileInput = document.getElementById('submit_problem_code');\n        fileInput.addEventListener" =>
            "[...document.querySelectorAll('.modal #submit_problem_code')].at(-1)?.addEventListener",
        "filesSelected = \$('#files_selected');" =>
            "const filesSelected = \$(event.target.form.querySelector('#files_selected'));",
    ],
    'team/partials/submit_scripts' => [
        // 正式赛默认上下文可能含有两种 C++。文件识别必须和实际选项使用相同的语言集合。
        "{% include 'partials/javascript_language_detect.html.twig' %}" =>
            "{% include 'partials/javascript_language_detect.html.twig' with {submission_languages: xmu_contest_languages(submission_languages)} %}",
        'filebase.replace(/[^a-zA-Z0-9]/,' => 'filebase.replace(/[^a-zA-Z0-9]/g,',
        // Kotlin 只给数字开头的合法文件名补下划线，保留已有的下划线。
        'filebase.charAt(0).match(/^[a-zA-Z]$/)' => 'filebase.charAt(0).match(/^[a-zA-Z_]$/)',
        // 换文件、切换语言或恢复页面时同步入口，保留同一语言下手填的主类，并限定在当前表单内避免与淡出弹窗冲突。
        <<<'JS'
function maybeShowEntryPoint(filename) {
        var langid = $('#submit_problem_language').val();
        if (langid === "") {
            return;
        }
        var $entryPoint = $('[data-entry-point]');
JS => <<<'JS'
window.addEventListener('pageshow', () => maybeShowEntryPoint());
    function maybeShowEntryPoint(form) {
        form = form || [...document.querySelectorAll('form[name=submit_problem]')].at(-1);
        const entry = form?.querySelector('#submit_problem_entry_point');
        if (!entry) return;
        const language = form.querySelector('#submit_problem_language');
        const langid = language.value;
        const filename = form.querySelector('#xmu-paste-mode')?.checked
            ? 'Main.' + language.selectedOptions[0]?.dataset.ext
            : form.querySelector('#submit_problem_code').files[0]?.name;
        var $entryPoint = $(form.querySelector('[data-entry-point]'));
JS,
        'if (entryPointDescription && filename) {' => <<<'JS'
const keepEntry = entryPointDescription && entry.value && entry.value !== entry.dataset.detected &&
            (!entry.dataset.language || entry.dataset.language === langid);
        entry.dataset.language = langid;
        if (keepEntry) return;
        if (entryPointDescription && filename) {
JS,
        "            \$entryPointInput.val('');\n        }" => <<<'JS'
            $entryPointInput.val('');
        }
        entry.dataset.detected = entry.value;
JS,
        <<<'JS'
        var processFile = function () {
            var filename = $('#submit_problem_code').val();
JS => <<<'JS'
        var processFile = function (form) {
            form = form || [...document.querySelectorAll('form[name=submit_problem]')].at(-1);
            var filename = form?.querySelector('#submit_problem_code')?.value;
JS,
        "var language = document.getElementById('submit_problem_language');" =>
            "var language = form.querySelector('#submit_problem_language');",
        "                if (language.value !== '') return;\n\n" => '',
        'var langid = getMainExtension(lcParts[0]);' => 'var langid = language.value || getMainExtension(lcParts[0]);',
        "                maybeShowEntryPoint(filename);\n\n" => '',
        "var problem = document.getElementById('submit_problem_problem');" =>
            "var problem = form.querySelector('#submit_problem_problem');",
        // 换文件时只重新识别上次自动填入的选项，不改题卡预选和手动选择。
        "\$body.on('change', '#submit_problem_code', processFile);" => <<<'JS'
$body.on('input', '#submit_problem_problem, #submit_problem_language, #submit_problem_entry_point', function () {
            if (this.id === 'submit_problem_language' && this.form.querySelector('#xmu-paste-mode:checked')) return;
            delete this.dataset.detected;
        });
        $body.on('change', '#submit_problem_code', function () {
            const fields = [...this.form.querySelectorAll('#submit_problem_problem, #submit_problem_language')];
            const automatic = fields.filter(field => !field.value || field.value === field.dataset.detected);
            for (const field of automatic) field.value = '';
            processFile(this.form);
            for (const field of automatic) field.dataset.detected = field.value;
            maybeShowEntryPoint(this.form);
        });
JS,
        <<<'JS'
        $body.on('change', '#submit_problem_language', function () {
            maybeShowEntryPoint();
        });
JS => <<<'JS'
        $body.on('change', '#submit_problem_language', function () {
            maybeShowEntryPoint(this.form);
        });
JS,
        'var langelt = document.getElementById("submit_problem_language");' =>
            'var langelt = this.querySelector("#submit_problem_language");',
        'var fileelt = document.getElementById("submit_problem_code");' =>
            'var fileelt = this.querySelector("#submit_problem_code");',
        'var probelt = document.getElementById("submit_problem_problem");' =>
            'var probelt = this.querySelector("#submit_problem_problem");',
        <<<'JS'
        window.initSubmitModal = function ($elem) {
            $('[data-entry-point]').hide();
        };
JS => <<<'JS'
        window.initSubmitModal = function ($elem) {
            ($elem?.find('[data-entry-point]') ?? $('[data-entry-point]')).hide();
        };
JS,
    ],
    'public/partials/submission_list_template' => [
        'class="data-table table table-hover table-striped table-sm submissions-table"' =>
            'class="data-table table table-hover table-striped table-sm submissions-table xmu-public-submissions"',
        '<th scope="col">time</th>' => '<th scope="col">Time</th>',
        '<th scope="col">language</th>' => '<th scope="col">Language</th>',
        '<th scope="col">result</th>' => '<th scope="col">Result</th>',
        <<<'TWIG'
<script type="text/template" id="empty-submission-list">
    <div class="alert alert-warning">No submissions</div>
</script>
<script type="text/template" id="submission-list">
TWIG => <<<'TWIG'
{% for templateId in ['empty-submission-list', 'submission-list'] %}
<script type="text/template" id="{{ templateId }}">
TWIG,
        '<script type="text/template" id="submission-list-item">' =>
            "{% endfor %}\n" . '<script type="text/template" id="submission-list-item">',
    ],
    'team/partials/submission_list' => [
        '{{ submission.language.langid }}' => '{{ xmu_receipt_language(submission.language.langid, app.request) }}',
        "path('team_submission_download', {'submitId': submission.submitid})" =>
            "path('team_submission_download', {submitId:submission.submitid}|merge(vp is defined ? {cid:contest.cid} : {}))",
        ' title="{{ submission.problem.name }}"' => ' title="{{ submission.problem.name }}" data-problem-name="{{ submission.problem.name }}"',
        '<table class="data-table table table-hover table-striped table-sm submissions-table">' =>
            '<div class="table-responsive"><table id="xmu-submissions" aria-label="Submissions" class="data-table table table-hover table-striped table-sm submissions-table xmu-submissions">',
        '{% if submissions is empty %}' => '{% if submissions is empty and historySubmissions|default([]) is empty %}',
        '</tbody>' => "{% if historySubmissions|default([]) %}{% include 'xmu/partials/history_submission_list.html.twig' %}{% endif %}</tbody>",
        '<tr class="{{ classes }}">' =>
            '<tr id="s{{ submission.submitid }}" data-problem="{{ xmu_submit_label(submission.contestProblem.shortname, app.request) }}" class="{{ classes }}">',
        "{% set link = path('team_submission', {submitId: submission.submitid}) %}" => <<<'TWIG'
{% set link = path(submission.valid and not is_granted('ROLE_JURY') and not is_granted('ROLE_ADMIN') ? 'xmu_submission' : 'team_submission', {submitId:submission.submitid}) %}
TWIG,
        '{{ submission.submittime | printtime(null, submission.contest) }}' =>
            "{% include 'xmu/partials/submission_time.html.twig' with {contest:submission.contest, submittedAt:submission.submittime, relativeTime:relativeTimes[submission.submitid] ?? null, inList:true} only %}",
        // 归档列表只接纳有补题标记的赛后提交，原生赛时列表仍保留 too-late。
        '{%- if submission.submittime >= submission.contest.endtime %}' =>
            '{%- if not xmuArchive|default(false) and submission.submittime >= submission.contest.endtime %}',
        "</table>\n{% endif %}" => <<<'TWIG'
</table></div>
    <template id="xmu-attempt-list">{% include 'partials/modal.html.twig' %}</template>
{% endif %}
TWIG,
    ],
    'team/partials/submission' => [
        "path('team_submission_download', {'submitId': judging.submission.submitid})" =>
            "xmuHistoryDownload ?? path('team_submission_download', {submitId:judging.submission.submitid}|merge(vp is defined ? {cid:contest.cid} : {}))",
        '{% if judging is empty or' => <<<'TWIG'
{% if xmuSourceOnly is defined %}
    {% include 'xmu/partials/submission_source.html.twig' with {submission: xmuSourceOnly} %}
{% elseif judging is empty or
TWIG,
        '<div class="d-flex flex-row">' => '<div class="d-flex flex-wrap">',
    ],
    'public/base' => $contestPages,
    'team/base' => $contestPages,
    'jury/base' => [
        "default('DOMjudge')" => "default('评委后台')",
        '{% block messages %}' => <<<TWIG
{% block jury_styles %}
    <link rel="stylesheet" href="{{ asset('css/xmu-jury.css') }}{{ '?' in asset('css/xmu-jury.css') ? '&amp;' : '?' }}xmu=$juryRevision">
{% endblock %}

{% block messages %}
TWIG,
        '<link rel="stylesheet" href="{{ asset(\'style_jury.css\') }}">' => <<<'TWIG'
<link rel="stylesheet" href="{{ asset('style_jury.css') }}">
    {% include 'xmu/partials/loj_head.html.twig' %}
TWIG,
        'updateMenuAlerts();' => "{% if is_granted('ROLE_JURY') or is_granted('ROLE_BALLOON') %}\n            updateMenuAlerts();",
        'setInterval(updateMenuAlerts, 20000);' => "setInterval(updateMenuAlerts, 20000);\n            {% endif %}",
    ],
    'jury/contest' => [
        '<h1>Contest {{ contest.name }}</h1>' => <<<'TWIG'
<div class="xjury-crumb">
    <a href="{{ path('jury_index') }}">← 比赛</a>
</div>
<header class="xjury-person-header">
    <h1>{{ contest.name|xmu_contest_label }}</h1>
    <div class="button-row">
        {% if is_granted('ROLE_ADMIN') and not contest.isLocked %}
            {{ button(path('jury_contest_edit', {contestId: contest.cid}), '编辑比赛', 'primary') }}
        {% endif %}
        <details class="ui dropdown xmu-action-menu xjury-inline-menu">
            <summary class="btn btn-outline-secondary">
                <span>更多</span>
                <i class="dropdown icon" aria-hidden="true"></i>
            </summary>
            <div class="menu">
                <button type="button" class="item" data-bs-toggle="modal" data-bs-target="#rejudge-modal">重判本场提交</button>
                {% if is_granted('ROLE_ADMIN') %}
                    <a class="item" href="{{ path('jury_contest_request_remaining', {contestId: contest.cid}) }}">评测剩余测试点</a>
                {% endif %}
                <a class="item" href="{{ path('jury_contest_prefetch', {contestId: contest.cid}) }}">预加载比赛数据</a>
                {% if is_granted('ROLE_ADMIN') %}
                    <div class="divider"></div>
                    {% if contest.isLocked %}
                        <a class="item" href="{{ path('jury_contest_unlock', {contestId: contest.cid}) }}">解锁比赛</a>
                    {% else %}
                        <a class="item" href="{{ path('jury_contest_lock', {contestId: contest.cid}) }}">锁定比赛</a>
                        <a class="item xjury-danger-item" href="{{ path('jury_contest_delete', {contestId: contest.cid}) }}" data-ajax-modal>删除比赛</a>
                    {% endif %}
                {% endif %}
            </div>
        </details>
    </div>
</header>
<div class="xjury-contest-meta">
    {% if contest.starttimeEnabled and contest.starttime and contest.endtime %}
        {% set start = contest.starttime|round(0, 'floor') %}
        {% set end = contest.endtime|round(0, 'floor') %}
        {% set sameDay = start|date('Y-m-d', 'Asia/Shanghai') == end|date('Y-m-d', 'Asia/Shanghai') %}
        <span>北京时间 {{ start|date('Y-m-d H:i', 'Asia/Shanghai') }} – {{ end|date(sameDay ? 'H:i' : 'Y-m-d H:i', 'Asia/Shanghai') }}</span>
    {% endif %}
    {% if contest.finalizetime %}<span class="xjury-pill is-live">成绩已确认</span>
    {% elseif contest.isActive %}<span class="xjury-pill is-soon">已开放</span>{% endif %}
    {% if contest.isLocked %}<span class="xjury-pill is-muted">已锁定</span>{% endif %}
</div>
    {% if not contest.freezeData.started %}
        {% set check = xmu_contest_check(contest) %}
        <details class="xjury-more xjury-check-fold mb-3" {{ check.errors ? 'open' }}>
            <summary>赛前检查 <span class="xjury-pill {{ check.errors ? 'is-danger' : (check.review or not check.rows ? 'is-warn' : 'is-live') }}">{{ check.errors ? '有错误' : (check.review or not check.rows ? '待核对' : '已通过') }}</span></summary>
            {% include 'xmu/partials/contest_check.html.twig' with {check: check, jury: true} only %}
        </details>
    {% endif %}
TWIG,
    ],
    'partials/menu_login_logout_button' => [
        "{{ path('login') }}" => "{{ path('login', loginParams|default({})) }}",
    ],
    'security/register' => $wordmark + [
        '{% block title %}Register Account{% endblock %}' => '{% block title %}注册{% endblock %}',
        '>Register Account</h1>' => '>注册账号</h1>',
        'Enter the following information to register your account with DOMjudge.' => '',
        'Already have an account?<br/>' => '已有账号？',
        '>Login</a>.' => '>登录</a>',
    ],
    // 后台的气球发放员查看公开榜时 jury 为假，仍需保留后台样式。
    'partials/scoreboard' => [
        ' style="font-size: 80%;"' => '{% if not juryBoard and not jury %} style="font-size: 80%;"{% endif %}',
        '{% if current_contest is null %}' => <<<'TWIG'
{% set juryBoard = app.request and app.request.attributes.get('_route') in ['jury_scoreboard', 'jury_team'] %}
{% if juryBoard and app.request.attributes.get('_route') == 'jury_scoreboard' and not jury %}
    {% set show_balloon_public_message = true %}
{% endif %}
{% if current_contest is null %}
TWIG,
        ' style="font-family: Roboto, sans-serif;"' => '{% if not juryBoard %} style="font-family: Roboto, sans-serif;"{% endif %}',
        '{% if current_contest.finalizetime is empty %}' =>
            '{% if current_contest.finalizetime is empty and not xmuHistory|default(false) %}',
        'scoreboard.freezeData.showFinal(jury)' => '(vp is defined ? current_contest : scoreboard).freezeData.showFinal(jury)',
        'scoreboard.freezeData.stopped' => '(vp is defined ? current_contest : scoreboard).freezeData.stopped',
        '>No active contest</p>' => ">{{ juryBoard ? '暂无进行中的比赛' : 'No active contest' }}</p>",
        'preliminary results - not final' => "{{ juryBoard ? '成绩待确认' : 'preliminary results - not final' }}",
        'final standings' => "{{ juryBoard ? '最终成绩' : 'final standings' }}",
        'contest over, waiting for results' => "{{ juryBoard ? '比赛已结束，等待成绩' : 'contest over, waiting for results' }}",
        'You are seeing the public scoreboard, since you are a balloon runner.' => '气球发放员查看的是公开榜单。',
        'The scoreboard was frozen with' => <<<'TWIG'
{% if juryBoard %}
                        榜单在比赛结束前 {{ current_contest.minutesRemaining }} 分钟冻结。封榜后的提交{{ showPending ? '显示为评测中' : '暂不显示' }}。
                    {% else %}
                    The scoreboard was frozen with
TWIG,
        'are not shown{% endif %}.' => 'are not shown{% endif %}.{% endif %}',
        '<i class="fas fa-filter"></i>' => '<i class="fas fa-filter" aria-hidden="true"></i>',
        '                    Filter' . "\n" => "                    {{ juryBoard ? '筛选' : 'Filter' }}\n",
        'Filtered ({{ scoreFilter.filteredOn }})' => <<<'TWIG'
{% if juryBoard %}
                        已筛选（{{ scoreFilter.filteredOn|replace({'affiliations':'单位','countries':'国家和地区','categories':'组别','teams':'队伍',', ':'、'}) }}）
                    {% else %}
                        Filtered ({{ scoreFilter.filteredOn }})
                    {% endif %}
TWIG,
        '>Affiliations</label>' => '>{{ juryBoard ? "单位" : "Affiliations" }}</label>',
        '>Countries</label>' => '>{{ juryBoard ? "国家和地区" : "Countries" }}</label>',
        '>Categories</label>' => '>{{ juryBoard ? "组别" : "Categories" }}</label>',
        '>{{ category }}</option>' => '>{{ juryBoard and scoreboard.categories[categoryId] is defined ? scoreboard.categories[categoryId]|xmu_category_label : category }}</option>',
        'value="filter"' => 'value="{{ juryBoard ? "筛选" : "filter" }}"',
        'value="clear"' => 'value="{{ juryBoard ? "清空" : "clear" }}"',
        '>The public scoreboard</a>' => '>公开榜单</a>',
        'was frozen with {{ current_contest.minutesRemaining }} minutes remaining.' =>
            '在比赛结束前 {{ current_contest.minutesRemaining }} 分钟封榜。',
        'Submissions after the freeze are indicated with a blue corner.' => '蓝色角标表示封榜后的提交。',
        '{{ current_contest.name }}' => '{{ current_contest.name|xmu_contest_label }}{% if xmuContestFormat|default("icpc") == "ccpc" %}<span class="badge bg-secondary ms-2 align-middle">CCPC</span>{% endif %}',
        '<div class="card" {% if refreshstop is defined %}data-ajax-refresh-stop="1"{% endif %}>' => <<<'TWIG'
    {% set xmuStandings = not jury and scoreboard is not null and not scoreboard.isScoring %}
    <div class="card" {% if refreshstop is defined %}data-ajax-refresh-stop="1"{% endif %}>
TWIG,
        "{{ current_contest.starttime | printelapsedminutes(now) }}" => <<<'TWIG'
{{ current_contest.starttime | printelapsedminutes(now) }}
                    {% elseif jury or xmuStandings %}
                        <i class="far fa-clock" aria-hidden="true"></i>
                        {{ current_contest.starttime | printtime }} – {{ current_contest.endtime | printtime }}
TWIG,
        '</div> {# card #}' => <<<'TWIG'
    </div>
TWIG,
        "{% if showFlags and affiliation.country is defined %}\n                                                {{ affiliation.country|countryFlag }}\n                                            {% endif %}" => '',
        '<p id="lastmod">' => '{% if jury %}<p id="lastmod">',
        "Last Update: {{ null | printtime('D d M Y H:i:s T') }}<br/>" => "更新于 {{ null | printtime('H:i:s') }}",
        'using <a href="https://www.domjudge.org/"' => '<a href="https://www.domjudge.org/"',
        '    </p>' => '    </p>{% endif %}',
    ],
    'partials/scoreboard_table' => $flagCells + [
        ' style="font-size: 75%;"' => '{% if contestBoard %} style="font-size: 75%;"{% endif %}',
        ' style="font-size: 1.5rem;"' => '{% if contestBoard %} style="font-size: 1.5rem;"{% endif %}',
        "'#FFFFE0'" => "(contestBoard ? '#FFFFE0' : '#fff7c2')",
        "'#FFFF99'" => "contestBoard ? '#FFFF99' : '#fff7c2'",
        '{% set totalTime = score.totalTime %}' =>
            '{% set totalTime = xmuHistory|default(false) ? (score.totalTime | scoreTime) : score.totalTime %}',
        '{% if extra is not null %}' => '{% if extra is not null and score.team.teamid > 0 %}',
        "{% set medalColor = '' %}" => <<<'TWIG'
{% set xmuStar = xmuStars[score.team.teamid] is defined %}
        {% set medalColor = '' %}
TWIG,
        'score.team | medalType(contest, scoreboard)' => "xmuStar ? '' : score.team | medalType(contest, scoreboard)",
        '{% elseif previousTeam is null or scoreboard.scores[previousTeam.teamid].rank != score.rank %}' => <<<'TWIG'
{% elseif xmuStar %}
                        *{{ score.rank }}
                    {% elseif previousTeam is null or scoreboard.scores[previousTeam.teamid].rank != score.rank %}
TWIG,
        '{% set previousTeam = score.team %}' => '{% if not xmuStar %}{% set previousTeam = score.team %}{% endif %}',
        '<table class="d-none d-md-table scoreboard' =>
            '<div class="table-responsive-xl"><table class="d-none d-md-table scoreboard',
        "</table>\n\n<table class=\"d-md-none scoreboard" =>
            "</table></div>\n\n<table class=\"d-md-none scoreboard",
        '<p><br/><br/></p>' => '<div class="d-flex flex-wrap justify-content-center gap-3 mt-4">',
        "    {% endif %}\n{% endif %}\n\n<script>" =>
            "    {% endif %}\n    </div>\n{% endif %}\n\n<script>",
        '{% if matrixItem.isCorrect %}{{ time }}{% else %}&nbsp;{% endif %}' => <<<'TWIG'
{% if matrixItem.isCorrect %}
                                            {{ time }}
                                        {% elseif xmuBoard and scoreCssClass == 'score_pending' %}
                                            {{ matrixItem.numSubmissions ? numSubmissions : matrixItem.numSubmissionsPending }}
                                        {% else %}&nbsp;{% endif %}
TWIG,
        '{% if problem.points == 1 %}1 point' => '{% if juryBoard %}{{ problem.points }} 分{% elseif problem.points == 1 %}1 point',
        '{{ time }} mins' => '{{ time }} {{ juryBoard ? "分钟" : "mins" }}',
        '{% if numSubmissions is same as(1) %}' => <<<'TWIG'
{% if juryBoard %}
                                            {{ scoreCssClass == 'score_pending' ? '评测中' : numSubmissions ~ ' 次' }}
                                        {% elseif xmuBoard and scoreCssClass == 'score_pending' %}
                                            pending
                                        {% elseif numSubmissions is same as(1) %}
TWIG,
        '{% set problems = scoreboard.problems %}' => <<<'TWIG'
{% set problems = scoreboard.problems %}
{% set xmuBoard = not jury and not scoringScoreboard %}
{% set juryBoard = app.request and app.request.attributes.get('_route') in ['jury_scoreboard', 'jury_team'] %}
{% set contestBoard = not juryBoard and not jury %}
{% if jury %}
    {% set showAffiliations = false %}
    {% set showAffiliationLogos = false %}
{% endif %}
{% set xmuHome = xmuBoard and not public and limitToTeams is not null and submissions is defined %}
{% set xmuSolo = xmuBoard and (contest.teamCategories|first).externalid|default('') == 'xmu-solo' %}
{% set xmuImages = xmu_images(scores|map(score => score.team.teamid)) %}
{% set showFlags = scores is not empty %}
TWIG,
        'desktop-scoreboard center' => 'desktop-scoreboard center {{ xmuBoard ? "xmu-board" }}',
        'problem.externalid' => 'problem.shortname',
        'mobile-scoreboard center' => 'mobile-scoreboard center {{ xmuBoard ? "xmu-board" }}{{ xmuHistory|default(false) ? " xmu-history" }}',
        "path('public_problem_statement', {probId: problem.probid})" =>
            "path('xmu_public_problem', {cid: contest.cid, label: problem.shortname})",
        "{% set link = path('team_problem_statement', {probId: problem.probid}) %}" => <<<'TWIG'
{% set link = xmuArchive|default(false)
                                ? path(vp is defined ? 'xmu_virtual_problem' : 'xmu_after_statement', {cid: contest.cid, label: problem.shortname})
                                : path('xmu_team_problem', {cid: contest.cid, label: problem.shortname}) %}
TWIG,
        "path('team_team', {teamId: score.team.teamid})" =>
            "score.team.teamid < 0 ? null : path(xmuArchive|default(false) ? 'public_team' : 'team_team', {teamId: score.team.teamid})",
        "{% if numSubmissions != '0' %}" => <<<'TWIG'
{% set historyId = xmuAnonCell|default(false) ? null : historyLinks[score.team.teamid][problem.probid]|default(null) %}
                        {% set codeId = xmuAnonCell|default(false) ? null : (historyId ?? (matrixItem.isCorrect ? xmuCodes[score.team.teamid][problem.probid]|default(null) : null)) %}
                        {% if xmuHome %}
                            {% set link = '#xmu-submissions' %}
                            {% set extra = 'data-xmu-attempts="' ~ problem.shortname|e('html_attr') ~ '"' %}
                        {% elseif codeId %}
                            {% set link = path(historyId ? 'xmu_after_history' : 'xmu_after_code', {cid:contest.cid, label:problem.shortname, submitId:codeId}) %}
                            {% set extra = 'data-ajax-modal data-xmu-code aria-label="查看提交 #' ~ codeId ~ ' 的代码"' %}
                        {% endif %}
                        {% if numSubmissions != '0' %}
TWIG,
        $nameHeading => '{% if juryBoard %}<th scope="col" colspan="{{ teamColspan }}">选手或队伍</th>{% elseif xmuBoard %}<th class="xmu-name-col" scope="col" colspan="{{ teamColspan }}">{{ xmuSolo ? "name" : "team" }}</th>{% else %}' . $nameHeading . '{% endif %}',
        '>rank</th>' => '>{{ juryBoard ? "排名" : "rank" }}</th>',
        '>score</th>' => '>{{ juryBoard ? "成绩" : "score" }}</th>',
        '<table id="cell_legend"' => '<table id="cell_legend"{% if juryBoard %} aria-label="状态说明"{% endif %}',
        '>Cell colours</th>' => '>{{ juryBoard ? "状态说明" : "Cell colours" }}</th>',
        '<td>{{ description }}</td>' => <<<'TWIG'
<td>{% if juryBoard %}<span class="score_{{ color }}" aria-hidden="true"></span>{% endif %}{{ juryBoard ? {
    'Solved, fastest':'最快通过', 'Solved first':'首次通过', 'Solved':'已通过',
    'Tried, incorrect':'未通过', 'Tried, pending':'评测中', 'Untried':'未提交'
}[description]|default(description) : description }}</td>
TWIG,
        '>Categories</a>' => '>{{ juryBoard ? "组别" : "Categories" }}</a>',
        '>{{ category.name }}</a>' => '>{{ juryBoard ? category|xmu_category_label : category.name }}</a>',
        '{{ score.team.category.name }}' => '{{ juryBoard ? score.team.category|xmu_category_label : score.team.category.name }}',
        ' title="rank"' => '{% if not xmuBoard and not juryBoard %} title="rank"{% endif %}',
        ' title="{{ score.team.effectiveName }}"' => '{% if not xmuBoard %} title="{{ score.team.effectiveName }}"{% endif %}',
        'title="problem {{ problem.problem.name }}"' => 'title="{{ problem.problem.name }}"',
        "{% if showTeamSubmissions or jury %}\n            {% for problem in problems %}\n                {% set link = null %}" =>
            "{% if showTeamSubmissions or jury %}\n            {% for problem in (xmuCcpc|default(null) ? xmuCcpc.visible : problems) %}\n                {% set link = null %}",
        "{% endfor %}
        {% endif %}
    </tr>
    </thead>" => <<<'TWIG'
{% endfor %}
            {% if xmuCcpc|default(null) %}
                {% for hiddenProb in xmuCcpc.hidden %}
                    <th scope="col" class="xmu-ccpc-anon{{ loop.first and xmuCcpc.visibleCount > 0 ? ' xmu-ccpc-divider' }}" title="未揭晓题目">
                        <span class="badge problem-badge xmu-ccpc-badge">{{ loop.first ? '?' : '?' ~ loop.index }}</span>
                    </th>
                {% endfor %}
            {% endif %}
        {% endif %}
    </tr>
    </thead>
TWIG,
        "{% if showTeamSubmissions or jury %}
                {% for problem in problems %}" => <<<'TWIG'
{% if showTeamSubmissions or jury %}
                {% set xmuRowProblems = (xmuCcpc|default(null) and xmuCcpc.rowOrder[score.team.teamid] is defined) ? xmuCcpc.rowOrder[score.team.teamid] : problems %}
                {% for problem in xmuRowProblems %}
                    {% set xmuAnonCell = xmuCcpc|default(null) and loop.index0 >= xmuCcpc.visibleCount %}
                    {% set xmuAnonDivider = xmuAnonCell and loop.index0 == xmuCcpc.visibleCount and xmuCcpc.visibleCount > 0 %}
TWIG,
        '<td class="score_cell">' =>
            '{% if xmuAnonCell|default(false) %}{% set link = null %}{% set extra = null %}{% endif %}<td class="score_cell{{ xmuAnonCell|default(false) ? " xmu-ccpc-anon" }}{{ xmuAnonDivider|default(false) ? " xmu-ccpc-divider" }}">',
        'title="# solved / penalty time"' => 'title="{{ juryBoard ? "通过题数 / 罚时" : "# solved / penalty time" }}"',
        'title="points"' => 'title="{{ juryBoard ? "分数" : "points" }}"',
        '<tr style="height: 32px;">' => '<tr {% if xmuBoard %}class="xmu-mobile-results"{% endif %} style="height: 32px;">{% if enable_ranking or not xmuBoard %}',
        "{% set previousTeam = score.team %}\n            </td>" =>
            "{% if not xmuStar %}{% set previousTeam = score.team %}{% endif %}\n            </td>{% endif %}",
        '<td colspan="{{ problemSpan }}">' => <<<'TWIG'
            <td colspan="{{ problemSpan }}">
                {% if xmuBoard and showTeamSubmissions %}
                    {% include 'xmu/partials/board_mobile.html.twig' %}
                {% else %}
TWIG,
        "</td>\n        </tr>\n    {% endfor %}\n    </tbody>\n</table>" =>
            "{% endif %}</td>\n        </tr>\n    {% endfor %}\n    </tbody>\n</table>",
        '<col id="scoreflags"/>' . "\n        {% else %}\n            <col/>" => '<col id="scoreflags"/>',
        '<col id="scoreflagsmobile"/>' . "\n        {% else %}\n            <col/>" => '<col id="scoreflagsmobile"/>',
        '{% set teamColspan = 3 %}' => '{% set teamColspan = showFlags ? 3 : 2 %}',
        '{% set teamColspan = 2 %}' => '{% set teamColspan = showFlags ? 2 : 1 %}',
        '{% set problemSpan = 3 %}' => '{% set problemSpan = showFlags ? 3 : 2 %}',
        '{% set problemSpan = 2 %}' => '{% set problemSpan = showFlags ? 2 : 1 %}',
    ],
    'partials/scoreboard_summary' => [
        '<tr style="border-top: 2px solid black;">' =>
            '<tr {% if contestBoard %}style="border-top: 2px solid black;"{% else %}class="scoresummary"{% endif %}>',
        '{% for problem in scoreboard.problems %}' =>
            '{% for problem in (xmuCcpc|default(null) ? xmuCcpc.visible : scoreboard.problems) %}',
        "            {% endfor %}
        </tr>" => <<<'TWIG'
            {% endfor %}
            {% if xmuCcpc|default(null) %}
                {% for hiddenProb in xmuCcpc.hidden %}
                    <td class="xmu-ccpc-anon{{ loop.first and xmuCcpc.visibleCount > 0 ? ' xmu-ccpc-divider' }}"></td>
                {% endfor %}
            {% endif %}
        </tr>
TWIG,
        ' style="font-size:90%;"' => '{% if contestBoard %} style="font-size:90%;"{% endif %}',
        'title="first solved"' => 'title="{{ juryBoard ? "首次通过时间" : "first solved" }}"',
        'title="number of pending submissions"' => 'title="{{ juryBoard ? "待评测次数" : "number of pending submissions" }}"',
        'title="number of rejected submissions"' => 'title="{{ juryBoard ? "未通过次数" : "number of rejected submissions" }}"',
        'title="number of accepted submissions"' => 'title="{{ juryBoard ? "通过次数" : "number of accepted submissions" }}"',
        'title="total solved"' => 'title="{{ juryBoard ? "通过总数" : "total solved" }}"',
        'title="Summary"' => 'title="{{ juryBoard ? "汇总" : "Summary" }}"',
        '>Summary</td>' => '>{{ juryBoard ? "汇总" : "Summary" }}</td>',
        '{% set summaryColspan = 2 %}' => '{% set summaryColspan = showFlags ? 2 : 1 %}',
    ],
    'team/team_modal' => $teamModal,
    'public/team_modal' => $teamModal,
    'team/team' => $teamPage,
    'public/team' => $teamPage,
    'partials/team' => [
        'No team found by this id.' => '未找到该队伍。',
        '<th>Name</th>' => '<th scope="row">名称</th>',
        '<th>Category</th>' => '<th scope="row">组别</th>',
        '{{ team.category.name }}' => '{{ team.category|xmu_category_label }}',
        '<th>Description</th>' => '<th scope="row">简介</th>',
        '<th>Affiliation</th>' => '<th scope="row">单位</th>',
        '<th>Location</th>' => '<th scope="row">位置</th>',
        'Picture of team {{ team.effectiveName }}' => '队伍图片 {{ team.effectiveName }}',
        '<table class="table table-sm table-striped">' => <<<'TWIG'
{% set profileModal = profileModal|default(false) %}
            {% set category = team.category.externalid|default('') %}
            {% set person = category == 'xmu-solo' and not historyPage|default(false) ? xmu_public_person(team.teamid) : null %}
            {% if profileModal and person %}
                {% set medals = xmu_season_awards(team.teamid) %}
                {% include 'xmu/partials/public_person.html.twig' with {person: person, medals: medals|default([])} only %}
            {% endif %}
            {% set teamRows %}
                {% if category not in ['xmu-solo', 'xmu-team'] %}
TWIG,
        '{% if team.publicdescription is not empty %}' => <<<'TWIG'
{% elseif category == 'xmu-solo' %}
                    {% if person and not profileModal %}
                        {% for label, value in {'姓名': person.full_name, '学院': person.college, '性别': person.gender} %}
                            <tr><th scope="row" class="text-nowrap">{{ label }}</th><td class="text-break">{{ value }}</td></tr>
                        {% endfor %}
                        {% include 'xmu/partials/season_awards.html.twig' %}
                    {% endif %}
                {% else %}
                    {% include 'xmu/partials/roster.html.twig' %}
                {% endif %}
                {% if team.publicdescription is not empty %}
TWIG,
        <<<'TWIG'
                    {% if showFlags and team.affiliation.country is not empty %}
                        <tr>
                            <th>Country</th>
                            <td>
                                {{ team.affiliation.country | countryFlag(true) }}
                            </td>
                        </tr>
                    {% endif %}
TWIG => '',
        '{% if team.location is not empty %}' => <<<'TWIG'
{% if not profileModal %}{% include 'xmu/partials/xmu_flag.html.twig' %}{% endif %}
                {% if team.location is not empty %}
TWIG,
        '</table>' => <<<'TWIG'
{% endset %}
            {% if teamRows|trim %}
                <table class="table table-sm {{ profileModal ? 'xmu-profile-table align-middle mb-0' : 'table-striped' }}">
                    {{ teamRows }}
                </table>
            {% endif %}
TWIG,
    ],
];

umask(0022);
foreach (require __DIR__ . '/jury.php' as $view => $replacements) {
    $changes[$view] = ($changes[$view] ?? []) + $replacements;
}
// 未进入比赛的账号也能打开这两个独立页面，此时保留赛外导航和控件样式。
foreach ([
    'team/languages' => [
        '<span style="font-size:50%; font-weight: normal;"> with' => '<span class="small fw-normal"> with',
        'style="background-color: rgba(0,121,54,.1);"' => 'style="background-color: var(--green-3);"',
    ],
    'team/clarification_add' => [
        '<label class="rendered-preview-badge">rendered preview</label>' => '<span class="rendered-preview-badge">Preview</span>',
        'Start typing to see a preview of your message' => '',
    ],
] as $view => $outside) {
    foreach ($outside as $original => $replacement) {
        $changes[$view][$original] = '{% if contestLayout %}' . $original . '{% else %}' . $replacement . '{% endif %}';
    }
}
// 换账号后退时，部分浏览器会忽略单个字段的 autocomplete。禁用整张表单的原生回填。
foreach (['team/submit', 'team/submit_modal', 'team/clarification_add', 'team/clarification_add_modal',
    'team/partials/clarification_content', 'jury/partials/clarification_form'] as $view) {
    $changes[$view]['{{ form_start(form) }}'] =
        "{{ form_start(form, {attr: form.vars.attr|merge({autocomplete: 'off'})}) }}" .
        ($view === 'team/submit' ? "\n                {{ form_errors(form) }}" : '');
}
// DOMjudge 将新语言 ID 直接传给 Monaco。源码、编辑和对比共用 C++ 语法。
foreach (['jury/submission_source', 'jury/submission_edit_source', 'jury/partials/submission_diff'] as $view) {
    $changes[$view]['submission.language.editorLanguage'] =
        "(submission.language.editorLanguage == 'cpp23' ? 'cpp' : submission.language.editorLanguage)";
}
$overrides = [];
foreach ($changes as $view => $replacements) {
    $file = $view === 'jury/jury_macros' ? "$view.twig" : "$view.html.twig";
    $source = file_get_contents("templates/$file");
    foreach ($replacements as $from => $to) {
        $expected = match ($from) {
            'problem.externalId' => 2,
            'problem.externalid' => 5,
            'data-delete class="btn btn-danger"><i class="fas fa-trash-alt">', '<div class="form-floating">', '<div class="col">' => 2,
            ' style="font-family: Roboto, sans-serif;"', 'Picture of team {{ team.effectiveName }}',
            '{{ score.team.category.name }}', 'title="# solved / penalty time"' => 2,
            "{% set medalColor = '' %}", 'score.team | medalType(contest, scoreboard)',
            '{% elseif previousTeam is null or scoreboard.scores[previousTeam.teamid].rank != score.rank %}',
            '{% set previousTeam = score.team %}', '{% if extra is not null %}', '{% set totalTime = score.totalTime %}' => 2,
            'submission.language.editorLanguage' => $view === 'jury/partials/submission_diff' ? 2 : 1,
            ' title="rank"', ' title="{{ score.team.effectiveName }}"' => 2,
            '>rank</th>' => 2,
            '>score</th>' => 3,
            '<a href="{{ link }}"' => $view === 'jury/partials/submission_list' ? 13 : 12,
            $nameHeading, "path('team_team', {teamId: score.team.teamid})", '{%- if submission.submittime >= submission.contest.endtime %}' => 2,
            '<div class="d-flex flex-row">', '<span id="graphs" style="font-weight: bold;">' => 3,
            '<pre class="output_text">' => 8,
            ' style="font-size: 80%;"', "'#FFFF99'" => 2,
            ' style="font-size: 1.5rem;"', 'style="background-color: rgba(0,121,54,.1);"',
            '2px solid #dee2e6', '1px dotted #C0C0C0', "|default('grey') }}{% else %}grey{% endif %}" => 2,
            '.duration(250)' => $view === 'jury/partials/submission_graph' ? 1 : 2,
            '.style("stroke", "#F00")' => $view === 'jury/partials/submission_graph' ? 3 : 1,
            '.style("stroke-width", "2px")' => 3,
            ' style="font-size:90%;"' => 4,
            'data-ajax-modal-after="markSeen"' => 5,
            ' by the external CCS', '| max:', '| sum:', 'key: "Runtime"', '{{ category.name }}',
            'return "<b>Testcase " + obj.data.description + "</b><br><b>Runtime:</b> " + format(obj.data.value) + "s";' => 2,
            '                            Local', '                            External' => 2,
            '<i class="fas fa-download"></i> Download', '<i class="fas fa-pencil-alt"></i> Edit' =>
                $view === 'jury/partials/submission_diff' ? 3 : 1,
            '<i class="fas fa-arrow-right"></i>' => 2,
            default => 1,
        };
        if ($source === false || substr_count($source, $from) !== $expected) {
            throw new RuntimeException("模板 $file 与 DOMjudge 9.0.2 不匹配，未生成 XMU 品牌模板。");
        }
    }
    $overrides["templates/xmu/$file"] = strtr($source, $replacements);
}
foreach ($overrides as $file => $source) {
    $dir = dirname($file);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException("无法创建 $dir");
    }
    if (file_put_contents($file, $source) === false || !chmod($file, 0644)) {
        throw new RuntimeException("无法写入 $file");
    }
}
