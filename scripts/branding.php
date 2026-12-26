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

{% block content %}
    {% if team.category.externalid|default('') == 'xmu-solo' %}
        {% include 'xmu/partials/person_history.html.twig' %}
    {% else %}
    {% set profileModal = team.category.externalid|default('') == 'xmu-team' %}
    <main class="ui main container xmu-profile">
      <div class="padding">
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
        '<div class="container-fluid">' => '<div class="container-fluid{% block container_classes %}{% endblock %}">',
        '<html lang="en">' => <<<'TWIG'
{% set routeName = app.request.attributes.get('_route')|default('') %}
<html lang="{{ (status_code is defined or routeName starts with 'jury_' or routeName starts with 'analysis_' or routeName starts with 'xmu_problemset' or routeName starts with 'xmu_manage_' or routeName starts with 'xmu_virtual_' or routeName in ['login','register','xmu_register','xmu_register_team','xmu_password_reset','xmu_change_email','xmu_sessions','xmu_teams','xmu_home','xmu_contests','xmu_submissions','xmu_rating','xmu_seasons','xmu_guide','xmu_profile','xmu_members','public_team','team_team']) ? 'zh-CN' : 'en' }}">
TWIG,
        "{{ asset('js/custom/' ~ file) }}" => "{{ asset('js/custom/' ~ file) }}{{ '?' in asset('js/custom/' ~ file) ? '&amp;' : '?' }}xmu=$revision",
        "{{ asset('css/custom/' ~ file) }}" => "{{ asset('css/custom/' ~ file) }}{{ '?' in asset('css/custom/' ~ file) ? '&amp;' : '?' }}xmu=$revision",
        '<title>{% block title %}DOMjudge{% endblock %}</title>' =>
            "{% set pageTitle %}{% block title %}{% if status_code is defined %}{{ status_code }} {{ status_text }}{% endif %}{% endblock %}{% endset %}",
        '<link rel="icon" href="{{ asset(\'favicon.ico\') }}">' =>
            "{% include 'xmu/partials/browser_tab.html.twig' with {pageTitle:pageTitle} only %}",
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
            "vp is defined ? path('xmu_virtual_clarification', {cid: contest.cid, clarId: clarification.clarid}) : path('team_clarification', {clarId: clarification.clarid})",
        'team.unreadClarifications.contains(clarification)' => 'vp is not defined and team.unreadClarifications.contains(clarification)',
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
        '{% if team is not empty %}Submissions for team {{ team.effectiveName }} on problem {{ problem.problem.name }} - {% endif %}{{ parent() }}' => '提交记录',
    ],
    'team/clarification' => ['View clarification - {{ parent() }}' => '答疑'],
    'team/clarification_modal' => [],
    'team/submit' => $submitFields + [
        'Submit - {{ parent() }}' => '提交代码',
        '{{ form_start(form) }}' => "{{ form_start(form) }}\n                {{ form_errors(form) }}",
    ],
    'team/submit_modal' => $submitFields + [
        '<div class="alert d-none" id="files_selected"></div>' => '',
        "const fileInput = document.getElementById('submit_problem_code');\n        fileInput.addEventListener" =>
            "document.getElementById('submit_problem_code')?.addEventListener",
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
        "path('team_submission_download', {'submitId': submission.submitid})" =>
            "path('team_submission_download', {submitId:submission.submitid}|merge(vp is defined ? {cid:contest.cid} : {}))",
        ' title="{{ submission.problem.name }}"' => ' title="{{ submission.problem.name }}" data-problem-name="{{ submission.problem.name }}"',
        '<table class="data-table table table-hover table-striped table-sm submissions-table">' =>
            '<div class="table-responsive"><table id="xmu-submissions" aria-label="Submissions" class="data-table table table-hover table-striped table-sm submissions-table xmu-submissions">',
        '<tr class="{{ classes }}">' =>
            '<tr id="s{{ submission.submitid }}" data-problem="{{ submission.problem.probid }}" class="{{ classes }}">',
        "{% set link = path('team_submission', {submitId: submission.submitid}) %}" => <<<'TWIG'
{% set link = path(submission.valid ? 'xmu_submission' : 'team_submission', {submitId:submission.submitid}) %}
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
            "path('team_submission_download', {submitId:judging.submission.submitid}|merge(vp is defined ? {cid:contest.cid} : {}))",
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
        '<link rel="stylesheet" href="{{ asset(\'style_jury.css\') }}">' => <<<TWIG
<link rel="stylesheet" href="{{ asset('style_jury.css') }}">
    {% include 'xmu/partials/loj_head.html.twig' %}
    <link rel="stylesheet" href="{{ asset('css/xmu-jury.css') }}{{ '?' in asset('css/xmu-jury.css') ? '&amp;' : '?' }}xmu=$juryRevision">
TWIG,
        'updateMenuAlerts();' => "{% if is_granted('ROLE_JURY') or is_granted('ROLE_BALLOON') %}\n            updateMenuAlerts();",
        'setInterval(updateMenuAlerts, 20000);' => "setInterval(updateMenuAlerts, 20000);\n            {% endif %}",
    ],
    'jury/contest' => [
        '<h1>Contest {{ contest.name }}</h1>' => <<<'TWIG'
<header class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
    <h1 class="my-0 text-break">{{ contest.name|xmu_contest_label }}</h1>
    {% if is_granted('ROLE_ADMIN') and not contest.isLocked %}
        {{ button(path('jury_contest_edit', {contestId: contest.cid}), '编辑比赛', 'primary', 'edit') }}
    {% endif %}
</header>
<div class="xjury-contest-meta">
    {% if contest.starttimeEnabled and contest.starttime and contest.endtime %}
        {% set start = contest.starttime|round(0, 'floor') %}
        {% set end = contest.endtime|round(0, 'floor') %}
        {% set sameDay = start|date('Y-m-d', 'Asia/Shanghai') == end|date('Y-m-d', 'Asia/Shanghai') %}
        <span>北京时间 {{ start|date('Y-m-d H:i', 'Asia/Shanghai') }} – {{ end|date(sameDay ? 'H:i' : 'Y-m-d H:i', 'Asia/Shanghai') }}</span>
    {% endif %}
    {% if contest.finalizetime %}<span><i class="fas fa-check" aria-hidden="true"></i> 成绩已确认</span>
    {% elseif contest.isActive %}<span>已开放</span>{% endif %}
</div>
    {% if not contest.freezeData.started %}
        {% set check = xmu_contest_check(contest) %}
        <details class="mb-3" {{ check.errors ? 'open' }}>
            <summary>赛前检查 <span class="ms-1 {{ check.errors ? 'text-danger' : 'text-secondary' }}">{{ check.errors ? '有错误' : (check.review or not check.rows ? '待核对' : '已通过') }}</span></summary>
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
    'partials/scoreboard' => [
        '{% if current_contest.finalizetime is empty %}' =>
            '{% if current_contest.finalizetime is empty and not xmuHistory|default(false) %}',
        'scoreboard.freezeData.showFinal(jury)' => '(vp is defined ? current_contest : scoreboard).freezeData.showFinal(jury)',
        'scoreboard.freezeData.stopped' => '(vp is defined ? current_contest : scoreboard).freezeData.stopped',
        '>No active contest</p>' => ">{{ jury ? '暂无进行中的比赛' : 'No active contest' }}</p>",
        'preliminary results - not final' => "{{ jury ? '成绩待确认' : 'preliminary results - not final' }}",
        'final standings' => "{{ jury ? '最终成绩' : 'final standings' }}",
        'contest over, waiting for results' => "{{ jury ? '比赛已结束，等待成绩' : 'contest over, waiting for results' }}",
        '>The public scoreboard</a>' => '>公开榜单</a>',
        'was frozen with {{ current_contest.minutesRemaining }} minutes remaining.' =>
            '在比赛结束前 {{ current_contest.minutesRemaining }} 分钟封榜。',
        'Submissions after the freeze are indicated with a blue corner.' => '蓝色角标表示封榜后的提交。',
        '{{ current_contest.name }}' => '{{ current_contest.name|xmu_contest_label }}',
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
        '{% if numSubmissions is same as(1) %}' => <<<'TWIG'
{% if xmuBoard and scoreCssClass == 'score_pending' %}
                                            pending
                                        {% elseif numSubmissions is same as(1) %}
TWIG,
        '{% set problems = scoreboard.problems %}' => <<<'TWIG'
{% set problems = scoreboard.problems %}
{% set xmuBoard = not jury and not scoringScoreboard %}
{% set juryBoard = app.request and app.request.attributes.get('_route') in ['jury_scoreboard', 'jury_team'] %}
{% if jury %}
    {% set showAffiliations = false %}
    {% set showAffiliationLogos = false %}
{% endif %}
{% set xmuHome = xmuBoard and not public and limitToTeams is not null and submissions is defined %}
{% set xmuUpsolves = xmuBoard and vp is not defined and showTeamSubmissions and (not xmuArchive|default(false) or xmuHome) ? xmu_upsolves(contest) : {} %}
{% set xmuSolo = xmuBoard and (contest.teamCategories|first).externalid|default('') == 'xmu-solo' %}
{% set xmuImages = xmu_images(scores|map(score => score.team.teamid)) %}
{% set showFlags = scores is not empty %}
TWIG,
        'desktop-scoreboard center' => 'desktop-scoreboard center {{ xmuBoard ? "xmu-board" }}',
        'mobile-scoreboard center' => 'mobile-scoreboard center {{ xmuBoard ? "xmu-board" }}{{ xmuHistory|default(false) ? " xmu-history" }}',
        "{% set link = path('team_problem_statement', {probId: problem.probid}) %}" => <<<'TWIG'
{% set link = xmuArchive|default(false)
                                ? path(vp is defined ? 'xmu_virtual_problem' : 'xmu_after_statement', {cid: contest.cid, pid: problem.probid})
                                : path('xmu_team_problem', {cid: contest.cid, pid: problem.probid}) %}
TWIG,
        "path('team_team', {teamId: score.team.teamid})" =>
            "score.team.teamid < 0 ? null : path(xmuArchive|default(false) ? 'public_team' : 'team_team', {teamId: score.team.teamid})",
        "{% if numSubmissions != '0' %}" => <<<'TWIG'
{% set upsolvedAt = matrixItem.isCorrect ? null : xmuUpsolves[score.team.teamid][problem.probid]|default(null) %}
                        {% set historyId = historyLinks[score.team.teamid][problem.probid]|default(null) %}
                        {% set codeId = historyId ?? (matrixItem.isCorrect or upsolvedAt is not null
                            ? xmuCodes[score.team.teamid][problem.probid][matrixItem.isCorrect ? 0 : 1]|default(null) : null) %}
                        {% if xmuHome %}
                            {% set link = '#xmu-submissions' %}
                            {% set extra = 'data-xmu-attempts="' ~ problem.probid ~ '"' %}
                        {% elseif codeId %}
                            {% set link = path(historyId ? 'xmu_after_history' : 'xmu_after_code', {cid:contest.cid, pid:problem.probid, submitId:codeId}) %}
                            {% set extra = 'data-ajax-modal data-xmu-code aria-label="查看提交 #' ~ codeId ~ ' 的代码"' %}
                        {% endif %}
                        {% if upsolvedAt is not null %}
                            {% set upsolveLabel = '于 ' ~ (upsolvedAt|printtime('Y-m-d H:i:s')) ~ ' 补题通过' ~ (numSubmissions != '0' ? '，赛时提交 ' ~ numSubmissions ~ ' 次' : '') %}
                            {% if xmuHome or codeId %}<a href="{{ link }}" {{ extra|raw }}>{% endif %}
                            <div class="score_upsolved" role="img" title="{{ upsolveLabel }}" aria-label="{{ upsolveLabel }}">
                                <i class="fas fa-check" aria-hidden="true"></i>
                            </div>
                            {% if xmuHome or codeId %}</a>{% endif %}
                        {% elseif numSubmissions != '0' %}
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
        ' title="rank"' => '{% if not xmuBoard %} title="rank"{% endif %}',
        ' title="{{ score.team.effectiveName }}"' => '{% if not xmuBoard %} title="{{ score.team.effectiveName }}"{% endif %}',
        'title="problem {{ problem.problem.name }}"' => 'title="{{ problem.problem.name }}"',
        'title="# solved / penalty time" colspan="1"' => 'title="# solved / penalty time" colspan="1"',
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
        '<table class="table table-sm table-striped">' => <<<'TWIG'
{% set profileModal = profileModal|default(false) %}
            {% set category = team.category.externalid|default('') %}
            {% set person = category == 'xmu-solo' and not historyPage|default(false) ? xmu_public_person(team.teamid) : null %}
            {% if profileModal and person %}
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
            'data-delete class="btn btn-danger"', '<div class="form-floating">', '<div class="col">', '<th>Compare script</th>' => 2,
            "{% set medalColor = '' %}", 'score.team | medalType(contest, scoreboard)',
            '{% elseif previousTeam is null or scoreboard.scores[previousTeam.teamid].rank != score.rank %}',
            '{% set previousTeam = score.team %}', '{% if extra is not null %}', '{% set totalTime = score.totalTime %}' => 2,
            'submission.language.editorLanguage' => $view === 'jury/partials/submission_diff' ? 2 : 1,
            ' title="rank"', ' title="{{ score.team.effectiveName }}"' => 2,
            '>rank</th>' => 2,
            '>score</th>' => 3,
            '<a href="{{ link }}"' => $view === 'jury/partials/submission_list' ? 13 : 12,
            $nameHeading, "path('team_team', {teamId: score.team.teamid})", '{%- if submission.submittime >= submission.contest.endtime %}' => 2,
            '<div class="d-flex flex-row">' => 3,
            '<span class="badge text-bg-' => 4,
            'data-ajax-modal-after="markSeen"' => 5,
            ' by the external CCS', '| max:', '| sum:', 'key: "Runtime"' => 2,
            '                            Local', '                            External' => 2,
            '</i> Download', '</i> Edit' => 3,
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
