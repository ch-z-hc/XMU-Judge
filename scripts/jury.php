<?php declare(strict_types=1);

// 仅匹配原版模板中的固定文案和控件。所有操作仍由 DOMjudge 原有的路由和表单处理。
$list = "{% include 'xmu/partials/jury_list.html.twig' %}";
// 只替换指定区间，保留上游的题目表、停赛时段表单和其他操作。
$section = static function (string $view, string $start, string $end): string {
    $source = file_get_contents("templates/jury/$view.html.twig");
    $from = strpos($source, $start);
    $to = $from === false ? false : strpos($source, $end, $from);
    if ($from === false || $to === false || $to <= $from) {
        throw new RuntimeException("模板 jury/$view 与 DOMjudge 9.0.2 不匹配。");
    }
    return substr($source, $from, $to - $from);
};
$pages = [
    'jury/export/layout' => [
        // 导出页独立打开，不依赖站点样式表。
        'color: #212529;' => 'color: #1c2024;',
        '1px solid #dee2e6' => '0.5px solid #d9d9e0',
        '2px solid #dee2e6' => '0.5px solid #d9d9e0',
        '1px dotted #C0C0C0' => '0.5px solid #d9d9e0',
        'background-color: #FAFAFA;' => 'background-color: #f9f9fb;',
        'font-size: 2em;' => 'font-size: 18px;',
        'font-size: 1.5em;' => 'font-size: 14px;',
        'font-size: .875em;' => 'font-size: 14px;',
        'color: rgb(214, 51, 132);' => 'color: #6550b9;',
        'border-left: darkgrey solid .2em;' => '',
        'color: darkgrey;' => 'color: #60646c;',
        'vertical-align: bottom;' => 'vertical-align: middle;',
    ],
    'base' => [
        'toggleRefresh(\'{{ refresh.url | raw }}\', {{ refresh.after }}, {{ refresh.ajax | default(0) }});' => <<<'TWIG'
toggleRefresh('{{ refresh.url | raw }}', {{ refresh.after }}, {{ refresh.ajax | default(0) }});
            if (this.dataset.enable) {
                $('#refresh-toggle').text(refreshEnabled ? this.dataset.disable : this.dataset.enable);
            }
TWIG,
    ],
    'partials/alert' => [
        '{{ message | nl2br }}' => <<<'TWIG'
{% set juryNotice = app.request.attributes.get('_route') starts with 'jury_' %}
    {{ (juryNotice ? message|xmu_jury_notice : message)|nl2br }}
TWIG,
        'aria-label="Close"' => 'aria-label="{{ juryNotice ? "关闭" : "Close" }}"',
    ],
    'jury/base' => [
        'applyEditorTheme();' => <<<'TWIG'
if (document.querySelector('.xjury-content .editor')) {
                // 默认浅色编辑器与题库共用语法配色，保留已选的深色和高对比度主题。
                if (getCurrentEditorTheme() === 'vs') {
                    require(['vs/editor/editor.main'], function () {
                        $.getScript("{{ asset('js/loj/self/monaco-editor-tomorrow.js') }}", function () {
                            monaco.editor.setTheme('tomorrow');
                        });
                    });
                } else {
                    applyEditorTheme();
                }
            }
TWIG,
        '{% block menu %}' => <<<'TWIG'
{% block container_classes %}
    {% set page = app.request.attributes.get('_route') %}
    {% set size = 'normal' %}
    {% if page in [
        'jury_language_add', 'jury_language_edit', 'jury_team_category_add', 'jury_team_category_edit',
        'jury_team_affiliation_add', 'jury_team_affiliation_edit', 'jury_executable_add', 'jury_rejudging_add',
        'jury_generate_passwords', 'jury_external_contest_manage', 'jury_contest_finalize', 'jury_refresh_cache'
    ] %}
        {% set size = 'narrow' %}
    {% elseif page ends with '_add' or page ends with '_edit' or page in [
        'jury_team', 'jury_user', 'jury_problem', 'jury_team_affiliation', 'jury_team_category', 'jury_language',
        'jury_clarification', 'jury_clarification_new', 'jury_executable', 'jury_judgehost', 'jury_internal_error', 'jury_judging_verifier', 'jury_rejudging', 'jury_config', 'jury_versions'
    ] %}
        {% set size = 'medium' %}
    {% endif %}
    {{- ' xjury-page xjury-' ~ size -}}
{% endblock %}

{% block body %}
    <div class="container-fluid">
        <main class="ui main container xjury-shell{{ block('container_classes') }}">
            <div class="padding">
                {% include 'xmu/partials/jury_tools.html.twig' %}
                <div class="xjury-content" data-editor-themes="{{ editor_themes|json_encode|escape('html_attr') }}">
                    <script>
                        {
                            const content = document.currentScript.parentElement;
                            // 保持正文原有的 :first-child 和 :last-child 间距。
                            document.currentScript.remove();
                            content.classList.add('xjury-loading');
                            document.addEventListener('DOMContentLoaded', () => content.classList.remove('xjury-loading'), {once: true});
                        }
                    </script>
                    {{ block('messages') }}
                    {{ block('content') }}
                    <script>
                        {
                            const content = document.currentScript.parentElement;
                            document.currentScript.remove();
                            document.dispatchEvent(new Event('xmu:jury-content'));
                            content.querySelectorAll('.xjury-form details').forEach(section => {
                                section.addEventListener('invalid', () => section.open = true, true);
                            });
                            {% if refresh.ajax|default(false) %}
                                {% include 'xmu/partials/jury_refresh.html.twig' %}
                            {% endif %}
                            if (window.jQuery && content.querySelector('.editor')) {
                                content.classList.add('xjury-editor-loading');
                                $(function () {
                                    const reveal = () => content.classList.remove('xjury-editor-loading');
                                    if (typeof window.require === 'function') {
                                        window.require(['vs/editor/editor.main'], reveal, reveal);
                                    } else {
                                        reveal();
                                    }
                                });
                            }
                            content.classList.remove('xjury-loading');
                        }
                    </script>
                </div>
            </div>
        </main>
    </div>
{% endblock %}

{% block menu %}
TWIG,
    ],
    'jury/contests' => [
        '{{ upcoming_contest.name }}' => '{{ upcoming_contest.name|xmu_contest_label }}',
        '{{ contest.name }}' => '{{ contest.name|xmu_contest_label }}',
        '<h1>Contests</h1>' => $list,
        '<h3>Current contests</h3>' => '{% if current_contests or upcoming_contest %}<details class="xjury-options mb-3"><summary>查看赛程与封榜时间</summary>',
        '<h3>All available contests</h3>' => '</details>{% endif %}',
        'No upcoming contest' => '暂无待开赛的比赛',
        '<strong>No active contest.</strong> Upcoming:<br/>' => '<strong>下一场比赛</strong>',
        '<strong>Warning:</strong> start time is undefined, but contest is finalized!' => '尚未设置开赛时间，比赛成绩却已确认。',
        'class="fa-regular fa-folder-open" style="float: right; color: black"' => 'class="fa-regular fa-folder-open float-end" title="比赛详情" aria-label="比赛详情"',
        $section('contests', '<table class="table table-hover">', '</table>') . '</table>' =>
            "{% include 'xmu/partials/jury_times.html.twig' with {detail: false} %}",
        "active from {{ upcoming_contest.activatetime | printtime('D d M Y H:i:s T') }}" =>
            "开放入场 {{ upcoming_contest.activatetime|round(0, 'floor')|date('Y-m-d H:i:s', 'Asia/Shanghai') }}（北京时间）",
        "'Activate now'" => "'立即开放'",
        "{{ button(path('jury_contest_add'), 'Add new contest', 'primary', 'plus') }}" => '',
        "{{ button(path('jury_import_export', {'_fragment':'contests'}), 'Import contest', 'primary', 'upload') }}" => '',
    ],
    'jury/contest' => [
        $section('contest', '{% if contest.isActive %}', '{% if allowRemovedIntervals %}') => <<<'TWIG'
{% if not contest.enabled %}<div class="alert alert-danger">本场比赛未启用。</div>{% endif %}
    {% if is_granted('ROLE_ADMIN') and contest.isLocked %}
        <div class="alert alert-warning">比赛已锁定，解锁后可编辑。</div>
    {% endif %}
    {% include 'xmu/partials/jury_contest_settings.html.twig' %}
TWIG,
        '<div class="col-lg-6">' . "\n                    " . '<table class="table data-table table-sm table-striped table-hover">' =>
            '<div class="table-responsive"><table class="table data-table table-sm table-striped table-hover xjury-intervals">',
        '<i class="fas fa-arrow-right"></i>' => '<i class="fas fa-arrow-right" aria-hidden="true"></i>',
        '<i class="fas fa-trash-alt"></i></button>' => '<i class="fas fa-trash-alt" aria-hidden="true"></i></button>',
        '<button class="btn btn-sm btn-danger remove-interval-button" type="button"' =>
            '<button class="btn btn-sm btn-outline-danger remove-interval-button" type="button" aria-label="删除暂停时段 #{{ removedInterval.intervalid }}"',
        '{{ form_widget(removedIntervalForm.starttimeString) }}' =>
            "{{ form_widget(removedIntervalForm.starttimeString, {attr:{'aria-label':'暂停开始时间'}}) }}",
        '{{ form_widget(removedIntervalForm.endtimeString) }}' =>
            "{{ form_widget(removedIntervalForm.endtimeString, {attr:{'aria-label':'暂停结束时间'}}) }}",
        '<h2>Removed intervals</h2>' => '<h3 class="mt-3">暂停计时的时段</h3>',
        '<th>From</th>' => '<th>开始</th>', '<th>To</th>' => '<th>结束</th>',
        '<th>Duration</th>' => '<th>时长</th>', '<td>new</td>' => '<td>新增</td>',
        '<p class="nodata">None.</p>' => '<p class="nodata">暂无暂停记录</p>',
        '{{ form_widget(removedIntervalForm.add) }}' => "{{ form_widget(removedIntervalForm.add, {label:'添加'}) }}",
        'Really delete interval?' => '确定删除该时段吗？',
        "Use the format <b><code>YYYY-MM-DD HH:MM:SS[.uuuuuu] timezone</code></b> for\n                    start/end times." =>
            '开始和结束时间格式为 <code>YYYY-MM-DD HH:MM:SS[.uuuuuu] 时区</code>。',
        '<h2 class="mt-2">Problems</h2>' => <<<'TWIG'
</details><div class="xjury-section-head"><h2 class="xjury-questions">比赛题目{% if problems is not empty %} <small class="xjury-count">{{ problems|length }}</small>{% endif %}</h2>{% if is_granted('ROLE_ADMIN') and not contest.isLocked %}<a href="{{ path('jury_contest_edit', {contestId: contest.cid}) }}">编辑配题</a>{% endif %}</div>
TWIG,
        $section('contest', '{% if problems is empty %}', '<div class="button-row">') =>
            "{% include 'xmu/partials/jury_contest_problems.html.twig' %}\n\n",
        $section('contest', '<div class="button-row">', '{% endblock %}') =>
            "{% include 'jury/partials/rejudge_form.html.twig' with {table: 'contest', id: contest.cid, hideButton: true} %}\n\n",
    ],
    'jury/contest_finalize' => [
        '{{ form_start(form) }}' => "{% form_theme form 'xmu/partials/jury_form_theme.html.twig' %}{{ form_start(form) }}",
        '{{ contest.name }}' => '{{ contest.name|xmu_contest_label }}',
        '<div class="col-md-5">' => '<div class="table-responsive">',
        'Contest can not yet be finalized' => '暂时无法确认成绩',
        '{{ blocker }}' => "{{ blocker|replace({'Contest not ended yet (will end at ': '比赛尚未结束（结束时间 ', ')': '）', 'Unjudged submissions found: ': '还有未评测的提交 ', 'Unanswered clarifications found: ': '还有未回复的提问 '}) }}",
        '<th>Contest ID</th>' => '<th>比赛编号</th>', '<th>Contest name</th>' => '<th>比赛名称</th>',
        '<th>Started</th>' => '<th>开赛时间</th>', '<th>Ended</th>' => '<th>结束时间</th>',
        '{{ contest.starttime | printtime }}' => "{{ contest.starttime ? contest.starttime|round(0, 'floor')|date('Y-m-d H:i:s', 'Asia/Shanghai') : '待定' }}",
        '{{ contest.endtime | printtime }}' => "{{ contest.endtime ? contest.endtime|round(0, 'floor')|date('Y-m-d H:i:s', 'Asia/Shanghai') : '待定' }}",
        '{{ form_row(form.b) }}' => "{{ form_row(form.b, {label: '追加铜牌数'}) }}",
        '{{ form_row(form.finalizecomment) }}' => "{{ form_row(form.finalizecomment, {label: '备注'}) }}",
        '{{ form_widget(form.finalize) }}' => "{{ form_widget(form.finalize, {label: '确认成绩'}) }}",
        "'Cancel', 'secondary'" => "'取消', 'secondary'",
    ],
    'jury/problems' => [
        '{% if current_contest %}' => "$list\n    {% if current_contest %}",
        '<h1>Problems in contest {{ current_contest.name }}</h1>' => '<h2 class="h5">{{ current_contest.name|xmu_contest_label }}</h2>',
        '<h1>Problems in other contests</h1>' => "{% if current_contest %}<h2 class=\"h5\">其他题目</h2>{% endif %}",
        '{{ macros.table(problems_other, table_fields) }}' =>
            "{{ macros.table(problems_other, table_fields|filter((column, key) => key != 'badges')) }}",
        "{'entities': problems_current}" => "{'entities': problems_current ?: problems_other}",
        '{% if problems_other is not empty %}' => <<<'TWIG'
{% if not current_contest and not problems_other %}<p class="nodata">暂无题目</p>{% endif %}
    {% if problems_other is not empty %}
TWIG,
        'There are no problems in this contest.' => '本场比赛还没有题目。',
        "{{ button(path('jury_problem_add'), 'Add new problem', 'primary', 'plus') }}" => '',
        "{{ button(path('jury_import_export', {'_fragment':'problemarchive'}), 'Import problem', 'primary', 'upload') }}" => '',
    ],
    'jury/teams' => [
        '<h1>Teams</h1>' => $list,
        "{{ button(path('jury_team_add'), 'Add new team', 'primary', 'plus') }}" => '',
        "{{ button(path('jury_import_export', {'_fragment':'teams'}), 'Import teams', 'primary', 'upload') }}" => '',
    ],
    'jury/partials/_delete_button' => [
        'class="btn btn-danger me-2"' => 'class="btn btn-outline-danger me-2"',
        '<i class="fas fa-trash-alt">' => '<i class="fas fa-trash-alt" aria-hidden="true">',
        ' Delete selected</button>' => ' 删除所选<span aria-live="polite"></span></button>',
    ],
    'jury/partials/rejudge_form' => [
        "{% set buttonText = 'Rejudge all for ' ~ table ~ ' ' ~ id %}" => <<<'TWIG'
{% set subject = {contest:'比赛', problem:'题目', team:'参赛者', user:'登录账号', language:'编程语言', judgehost:'评测机'}[table]|default(table) %}
{% set buttonText = '重判' ~ subject ~ (table in ['language', 'judgehost'] ? ' ' : ' #') ~ id ~ ' 的提交' %}
TWIG,
        "'Rejudge this submission'" => "'重判提交 #' ~ id",
        "'Restart judging'" => "'重新评测提交 #' ~ id",
        <<<'TWIG'
<button type="button" class="btn {{ buttonClass }}" data-bs-toggle="modal" data-bs-target="#rejudge-modal">
    <i class="fas fa-sync"></i> Rejudge
</button>
TWIG => <<<'TWIG'
{% if not hideButton|default(false) %}
<button type="button" class="btn {{ buttonClass }}" data-bs-toggle="modal" data-bs-target="#rejudge-modal">
    <i class="fas fa-sync" aria-hidden="true"></i> 重判
</button>
{% endif %}
TWIG,
        'id="rejudge-modal"' => 'id="rejudge-modal" aria-labelledby="rejudge-title"',
        '<div class="modal-dialog"' => '<div class="modal-dialog modal-dialog-scrollable modal-dialog-centered"',
        '<h5 class="modal-title">' => '<h5 class="modal-title" id="rejudge-title">',
        'aria-label="Close"' => 'aria-label="关闭"',
        "Include pending/correct\n                                submissions" => '包含已通过的提交',
        'Automatically apply judging(s) when ready' => '评测完成后自动应用结果',
        // DOMjudge 只在同时指定 include_all 和 auto_apply 时考虑待评测的提交。
        '<div id="rejudge-repeat"' => <<<'TWIG'
{% if includeAllButton %}<div class="form-text xjury-scope">同时勾选两项时，也会重判待评测的提交。</div>{% endif %}
                    <div id="rejudge-repeat"
TWIG,
        'Number of times to repeat this rejudging' => '重判次数',
        '>Reason</label>' => '>重判原因</label>', '>Priority</label>' => '>优先级</label>',
        'class="form-control" name="priority"' => 'class="form-select" name="priority"',
        '>low</option>' => '>低</option>', '>default</option>' => '>默认</option>', '>high</option>' => '>高</option>',
        'Additional grace time (in s)' => '额外时限（秒）',
        '>Cancel</button>' => '>取消</button>',
        'value="{{ buttonText }}"' => "value=\"{{ isRestart ? '重新评测' : '确认重判' }}\"",
    ],
    'jury/partials/submission_list' => [
        // 同一行的各列都可点击。键盘只需停在编号和独立操作上。
        '<a href="{{ link }}"' => '<a href="{{ link }}" tabindex="-1"',
        '<a href="{{ link }}">
                        s{{ submission.submitid }}' => '<a href="{{ link }}" class="xjury-record" aria-label="提交 s{{ submission.submitid }}">
                        s{{ submission.submitid }}',
        '{{ verified }}</a>' =>
            '{% if not submission.valid %}<span class="xjury-ignored">已忽略</span>{% endif %}{{ verified }}</a>',
        '<div class="alert alert-warning">No submissions</div>' => "{% include 'xmu/partials/jury_empty.html.twig' with {message:'暂无提交', icon:'file'} only %}",
        "    <div>\n        <span class=\"badge text-bg-info\">" => "    <div class=\"xjury-sub-counts\">\n        <span class=\"badge text-bg-info\">",
        '{{ submissionCounts.total }} submitted' => '提交 {{ submissionCounts.total }}',
        '{{ submissionCounts.correct }} correct' => '通过 {{ submissionCounts.correct }}',
        '{{ submissionCounts.unverified }} unverified' => '待核验 {{ submissionCounts.unverified }}',
        '{{ submissionCounts.shadowUnverified }} shadow differences unverified' => '待核验的差异 {{ submissionCounts.shadowUnverified }}',
        '{{ submissionCounts.ignored }} ignored' => '已忽略 {{ submissionCounts.ignored }}',
        '{{ submissionCounts.judging }} judging' => '评测中 {{ submissionCounts.judging }}',
        '{{ submissionCounts.queued }} queued (from {{submissionCounts.perteam}} teams)' => '排队中 {{ submissionCounts.queued }}（{{ submissionCounts.perteam }} 队）',
        '{{ submissionCounts.inContest }} in contest' => '赛内提交 {{ submissionCounts.inContest }}',
        '>contest</th>' => '>比赛</th>', '>time</th>' => '>时间</th>', '>team</th>' => '>选手或队伍</th>',
        '>problem</th>' => '>题目</th>', '>lang</th>' => '>语言</th>', '>old result</th>' => '>原结果</th>',
        '{%-if rejudging is defined %}new {% endif %}result</th>' => '{% if rejudging is defined %}新{% endif %}结果</th>',
        '{%- if rejudging is defined %}new {% endif %}result</th>' => '{% if rejudging is defined %}新{% endif %}结果</th>',
        '>external result</th>' => '>外部结果</th>', '>verified</th>' => '>核验状态</th>',
        '>by</th>' => '>核验人</th>', '>test results</th>' => '>测试点结果</th>',
        "set verified = 'yes'" => "set verified = '已核验'", "set verified = 'no'" => "set verified = '待核验'",
        "set verified = 'claimed'" => "set verified = '已认领'",
        '{%- for submission in submissions %}' => <<<'TWIG'
{% set verdicts = xmu_verdicts|merge({
            queued: {cls:'waiting', label:'Queued', icon:'hourglass half'},
            judging: {cls:'judging', label:'Judging', icon:'sync'}
        }) %}
        {%- for submission in submissions %}
TWIG,
        // 普通判定沿用前台图标，逾时、重判、外部结果和仍在运行的测试点保留 DOMjudge 的复合提示。
        '{{ submission | printValidJurySubmissionResult }}' => <<<'TWIG'
{% set result = submission|printValidJurySubmissionResult(false) %}
                        {% if rejudging is not defined and not showExternalResult and not submission.stillBusy
                            and submission.submittime <= submission.contest.endtime and verdicts[result] is defined %}
                            {% include 'xmu/partials/verdict.html.twig' with {verdict:verdicts[result]} only %}
                        {% else %}
                            {{ submission|printValidJurySubmissionResult }}
                        {% endif %}
TWIG,
        'class="btn btn-outline-secondary btn-sm"' => 'class="btn btn-outline-primary btn-sm showlink"',
        'class="btn btn-info btn-sm"' => 'class="btn btn-outline-secondary btn-sm showlink"',
        '>claim</a>' => ' aria-label="认领提交 s{{ submission.submitid }}">认领</a>',
        '>unclaim</a>' => ' aria-label="取消认领提交 s{{ submission.submitid }}">取消认领</a>',
        '<table class="data-table table table-hover table' => '<div class="table-responsive"><table class="w-100 data-table table table-hover table',
        '</table>' => '</table></div>',
    ],
    'jury/submission' => [
        "                Submission s{{ submission.submitid }}" => "                提交记录 s{{ submission.submitid }}",
        '<h2>Judgings</h2>' => '<h2>评测详情</h2>',
        'View {{ submission.files | printFiles }}' =>
            '{{ submission.files is empty ? "查看源码" : submission.files|printFiles }}',
        '{{ action | upper }} this submission' => '{{ submission.valid ? "忽略本次提交" : "恢复本次提交" }}',
        'Really {{ action }} submission s{{ submission.submitid }}?' => '确认{{ submission.valid ? "忽略" : "恢复" }}提交 s{{ submission.submitid }}？',
        "The problem's testcases have changed since this judging has been performed. We recommend rejudging the whole problem." =>
            '本次评测后测试数据有变更，建议重判整道题。',
        'Retrieve Full Debug Package' => '获取完整调试包',
        'value="claim" name="claim"' => 'value="认领" name="claim"',
        'value="unclaim" name="unclaim"' => 'value="取消认领" name="unclaim"',
        $section('submission', "{% set color = '#6666FF' %}", '{% if selectedJudging is not null and selectedJudging.compileMetadata is not null %}') => <<<'TWIG'
{% set output = selectedJudging is not null ? selectedJudging.outputCompile(true) : null %}
        {% set compileState = output is null ? 'pending' : (selectedJudging.result == 'compiler-error' ? 'unsuccessful' : 'successful') %}
        编译状态 <span class="compile-{{ compileState }}">
            {{- {pending:'尚未完成', unsuccessful:'失败', successful:'成功'}[compileState] -}}
            {%- if compileState == 'successful' and output is not empty %}（{{ output|lineCount }} 行输出）{% endif -%}
        </span>

TWIG,
        '>Compilation output</div>' => '>编译输出</div>',
        '<table class="judging-table table table-striped table-hover table-sm" style="width: auto;">' =>
            '<div class="table-responsive"><table class="judging-table table table-striped table-hover table-sm">',
        '</tbody>' . "\n        </table>" => '</tbody></table></div>',
    ],
    'jury/partials/verify_form' => [
        // iCAT 读取本地核验框的 #comment。影子评测与列表按来源和评测编号区分。
        '<form action="{{ form_action }}"' => <<<'TWIG'
{% set commentId = show_icat
    ? (icat_url and submission.contestProblem ? 'comment' : 'comment-local-' ~ judging.judgingid)
    : 'comment-external-' ~ judging.extjudgementid %}
<form class="xjury-verify" action="{{ form_action }}"
TWIG,
        'id="comment"' => 'id="{{ commentId }}"',
        'value="{% if judging.verified %}un{% endif %}mark verified"' => 'value="{{ judging.verified ? "撤销核验" : "标记已核验" }}"',
        "                with comment\n" => '                <label for="{{ commentId }}">核验备注</label>' . "\n",
        'Judging verified' => '已核验',
    ],
    'jury/submission_source' => [
        'Source code for submission' => '提交源码',
        '<i class="fas fa-download"></i> Download' => '<i class="fas fa-download" aria-hidden="true"></i> 下载',
        '<i class="fas fa-pencil-alt"></i> Edit' => '<i class="fas fa-pencil-alt" aria-hidden="true"></i> 编辑',
    ],
    'jury/submission_edit_source' => [
        "        Edit submission\n" => "        编辑提交源码\n",
        "        source files\n" => '',
    ],
    'jury/partials/clarification_list' => [
        '<a href="{{ link }}"' => '<a href="{{ link }}" tabindex="-1"',
        '<a href="{{ link }}">{{ clarification.clarid }}' =>
            '<a href="{{ link }}" class="xjury-record" aria-label="答疑 #{{ clarification.clarid }}">{{ clarification.clarid }}',
        '>external ID</th>' => '>外部 ID</th>', '>contest</th>' => '>比赛</th>', '>time</th>' => '>时间</th>',
        '{{ direction }}' => "{{ direction == 'from' ? '发件人' : '收件人' }}",
        '>subject</th>' => '>主题</th>', '>text</th>' => '>内容</th>',
        '>state</th>' => '>状态</th>', '>who</th>' => '>处理人</th>', '>queue</th>' => '>队列</th>',
        '<i class="fab fa-quora"></i>' => '<i class="fab fa-quora" aria-hidden="true"></i>',
        "set recipient = 'All'" => "set recipient = '所有人'",
        'problem {{ clarification.contestProblem' => '题目 {{ clarification.contestProblem',
        "categories[clarification.category]|default('general')" => "{'General issue':'一般问题', 'Technical issue':'技术问题'}[categories[clarification.category]|default('')]|default(categories[clarification.category]|default('一般问题'))",
        "\n                        general\n" => "\n                        一般问题\n",
        '<i class="fas fa-check" title="is answered"></i>' => '已回复',
        '<i class="fas fa-times" title="not answered"></i>' => '未回复',
        '<i class="fas fa-user-lock" title="claimed"></i>' => '已认领',
        'class="btn btn-outline-success btn-sm">Claim</button>' =>
            'class="btn btn-outline-primary btn-sm" aria-label="认领答疑 #{{ clarification.clarid }}">认领</button>',
        'class="btn btn-outline-success btn-sm">Unclaim</button>' =>
            'class="btn btn-outline-secondary btn-sm" aria-label="取消认领答疑 #{{ clarification.clarid }}">取消认领</button>',
        '<div class="table-wrapper">' => '<div class="table-wrapper table-responsive d-block">',
        'style="width:auto"' => 'style="width:100%"',
    ],
    'jury/problem_edit' => [
        "{% include 'jury/partials/problem_form.html.twig' %}" => <<<'TWIG'
{% if uploadForm.vars.verification %}
        {% include 'xmu/partials/jury_verify_problem.html.twig' with {upload: uploadForm, problem: problem, target: uploadForm.vars.verification} only %}
    {% else %}
        {% include 'jury/partials/problem_form.html.twig' %}
    {% endif %}
TWIG,
        $section('problem_edit', '        <hr>', '    {% endif %}') => <<<'TWIG'
        {% if not uploadForm.vars.verification %}
            <details class="xjury-import" {{ uploadForm.vars.submitted ? 'open' }}>
                <summary>从题包更新本题</summary>
                {% include 'xmu/partials/jury_problem_upload.html.twig' with {upload:uploadForm, editing:true, problem:problem} only %}
            </details>
        {% endif %}

TWIG,
    ],
    'jury/jury_macros' => [
        // 校验失败后 Symfony 保留原来的行号。新行从模板给出的最大行号继续。
        '$collectionHolder.data(\'index\', $collectionHolder.find(\'tr\').length);' => 'if (!$collectionHolder.length) return;',
        <<<'JS'
            $('[data-delete]').on('click', function () {
                $(this).closest('tr').remove();
            });
JS => <<<'JS'
            const editable = 'select:enabled, input:enabled:not([type=hidden])';
            $collectionHolder.on('click', '[data-delete]', function () {
                const row = $(this).closest('tr');
                const next = row.next().length ? row.next() : row.prev();
                row.remove();
                (next.length ? next.find(editable).first() : $('[data-add]')).trigger('focus');
            });
JS,
        <<<'JS'
                $prototype.find('[data-delete]').on('click', function () {
                    $(this).closest('tr').remove();
                });
JS => '',
        '$collectionHolder.append($prototype);' =>
            '$collectionHolder.append($prototype); $prototype.find(editable).first().trigger(\'focus\');',
        // DataTables 会把隐藏列移出 DOM。切换回完整列后也要能提交。
        "$('[data-toggle]').on('change', function() {" => "$(document).on('change', '.xjury-switch input', function() {",
        <<<'TWIG'
$(function () {
            $.fn.select2.defaults.set("theme", "bootstrap-5");
TWIG => <<<'TWIG'
document.addEventListener('{{ app.request.attributes.get('_route') starts with 'jury_' ? 'xmu:jury-content' : 'DOMContentLoaded' }}', function () {
            $.fn.select2.defaults.set("theme", "bootstrap-5");
            {% if app.request.attributes.get('_route') starts with 'jury_' %}
            $.fn.select2.defaults.set("language", {
                noResults: () => '没有匹配的选项', searching: () => '正在搜索…',
                removeItem: () => '移除选项', removeAllItems: () => '清空选项', search: () => '搜索'
            });
            {% endif %}
TWIG,
        "clearButton: {\n                    show: true\n                }" => <<<'TWIG'
clearButton: {show: true, label: '清除'},
                a11y: {
                    open: '选择颜色', close: '关闭选色器', input: '颜色值', swatch: '色样',
                    hueSlider: '色相', alphaSlider: '不透明度', marker: '饱和度 {s}，亮度 {v}',
                    instruction: '用方向键调整饱和度和亮度'
                }
TWIG,
        "$(function() {\n            bindColor();\n        });" => <<<'TWIG'
document.addEventListener('xmu:jury-content', bindColor);
        {% include 'xmu/partials/jury_color_picker.html.twig' %}
TWIG,
        "$('select[multiple]').select2();" => <<<'TWIG'
$('select[multiple]').select2();
            {% if app.request.attributes.get('_route') starts with 'jury_' %}
            // 重判表单切换比赛后会替换题目和队伍字段，复用相同的标签及校验逻辑。
            function labelPicker() {
                const label = this.labels[0];
                if (!label) return;
                label.id ||= this.id + '_label';
                const picker = $(this).next('.select2');
                picker.find('.select2-selection, .select2-search__field').attr('aria-labelledby', label.id);
                if (!this.required) return;

                // 原生多选框已隐藏，把必填提示和焦点交给可见的搜索框。
                const search = picker.find('.select2-search__field').attr('aria-required', 'true');
                const message = $('<div class="invalid-feedback">请至少选择一项。</div>')
                    .attr('id', this.id + '_required').insertAfter(picker);
                $(this).on('invalid', event => {
                    event.preventDefault();
                    message.addClass('d-block');
                    search.attr({'aria-invalid':'true', 'aria-describedby':message.attr('id')});
                    if (this === this.form.querySelector('input:invalid, select:invalid, textarea:invalid')) {
                        search.trigger('focus');
                    }
                }).on('change', () => {
                    if (!this.validity.valid) return;
                    message.removeClass('d-block');
                    search.removeAttr('aria-invalid aria-describedby');
                });
            }
            $('.xjury-form select[multiple], #filter-card select[data-filter-field]').each(labelPicker);
            $(document).on('xmu:picker-ready', '.xjury-form select[multiple]', labelPicker);
            {% endif %}
TWIG,
        // 题目列表只让题名链接到详情。其他表格保留整行点击，复选框除外。
        '{%- if item.link is defined %}<a' => <<<'TWIG'
{%- set rowLink = row.link is defined and key != 'checkbox' and item.toggle_partial is not defined and (route != 'jury_problems' or key == primary) %}
                            {%- if item.link is defined %}<a
TWIG,
        '{%- elseif row.link is defined and not item.toggle_partial is defined %}<a href="{{ row.link }}">' => <<<'TWIG'
{% elseif rowLink %}<a href="{{ row.link }}"{% if (extra or route == 'jury_rejudgings') and key != primary %} tabindex="-1"{% endif %}>
TWIG,
        '{%- if item.link is defined or (row.link is defined and not item.toggle_partial is defined) -%}</a>{% endif %}' => <<<'TWIG'
{%- if item.link is defined or rowLink -%}</a>{% endif %}
                            {% if route == 'jury_problems' and key == primary %}
                                {% include 'xmu/partials/build_state.html.twig' with {pid:row.data.probid.value, state:builds[row.data.probid.value]|default('')} only %}
                            {% endif %}
TWIG,
        '{% if item.toggle_partial is defined %}' => <<<'TWIG'
{% if key == 'checkbox' and item.value|default('') %}
                                <label class="xjury-select"><span class="visually-hidden">选择 {{ row.data[primary].value|default('记录') }}</span>{{ item.value|raw }}</label>
                            {% elseif item.toggle_partial is defined %}
TWIG,
        '{{- column.title|raw -}}' => <<<'TWIG'
{% if key == 'checkbox' %}<label class="xjury-select" title="全选当前列表"><input type="checkbox" class="select-all" aria-label="全选当前列表"></label>{% else %}{{- column.title|raw -}}{% endif %}
TWIG,
        'class="{{ item.cssclass' => 'class="{% if key in extra %}xjury-extra {% endif %}{% if key in [\'name\', \'effective_name\', \'username\', \'hostname\'] %}xjury-name {% elseif extra and key in [\'category\', \'user_roles\', \'team\'] %}xjury-info {% endif %}{{ item.cssclass',
        '{%- if row.style is defined %}' => "{%- if row.style is defined and route != 'jury_team_categories' %}",
        '<div class="table-wrapper">' => '<div class="table-wrapper table-responsive d-block">',
        '<table style="width:auto" class="data-table' => '<table style="width:100%" data-jury-table class="data-table',
        '"autoWidth": true,' => '"autoWidth": false,',
        '{% macro table(data, fields, options) %}' => <<<'TWIG'
{% macro table(data, fields, options) %}
    {% set route = app.request.attributes.get('_route') %}
    {% if route == 'jury_problems' %}
        {% set builds = xmu_build_states(data|map(row => row.data.probid.value)) %}
        {% set data = data|map(row => row|merge({actions:row.actions|filter(action => action.icon|default('') not in ['save', 'trash-alt'])})) %}
    {% elseif route == 'jury_teams' %}
        {% set fields = fields|filter((column, key) => key != 'affiliation') %}
    {% endif %}
    {% set primary = {jury_executables:'execid', jury_users: 'username', jury_teams: 'effective_name', jury_judgehosts: 'hostname', jury_rejudgings: 'rejudgingid'}[route]|default('name') %}
    {% set extra = {
        jury_contests: ['cid', 'externalid', 'shortname', 'scoreboard_type', 'activatetime', 'process_balloons', 'medals_enabled', 'num_teams'],
        jury_problems: ['externalid', 'num_contests', 'outputlimit', 'type'],
        jury_teams: ['teamid', 'externalid', 'label', 'num_contests', 'ip_address', 'location', 'stats'],
        jury_users: ['externalid', 'teamid', 'email', 'ip_address', 'last_ip_address'],
        jury_team_categories: ['categoryid', 'externalid', 'icpcid', 'sortorder'],
        jury_team_affiliations: ['affilid', 'externalid', 'icpcid'],
        jury_judgehosts: ['judgehostid', 'load15m', 'load1h', 'load5h'],
        jury_executables: ['badges'],
        jury_languages: ['langid', 'externalid', 'executable']
    }[route]|default([]) %}
    {% set wide = {
        jury_contests: ['endtime', 'public', 'num_problems'],
        jury_problems: ['timelimit', 'memlimit', 'num_testcases']|merge(fields.badges is defined ? ['probid'] : []),
        jury_teams: ['status'],
        jury_users: ['name', 'team', 'status'],
        jury_team_categories: ['num_teams', 'allow_self_registration'],
        jury_team_affiliations: ['country', 'affiliation_logo'],
        jury_judgehosts: ['load', 'last_judgingid'],
        jury_executables: ['description'],
        jury_languages: ['entrypoint', 'timefactor', 'extensions']
    }[route]|default([]) %}
    {% set headings = {
        'CID':'编号', 'external ID':'外部 ID', 'shortname':'简称', 'name':'名称', 'scoreboard type':'赛制', 'activate':'开放',
        'start':'开赛', 'end':'结束', 'process balloons?':'气球', 'medals?':'奖牌', 'public?':'公开',
        '# teams':'参赛数', '# problems':'题数', 'label':'编号', 'category':'组别', 'affiliation':'学校',
        '# contests':'比赛数', 'autologin IP':'自动登录 IP', 'last IP':'上次登录 IP', 'location':'座位', 'stats':'统计', 'username':'登录名',
        'email':'邮箱', 'roles':'角色', 'team':'选手或队伍', 'time limit':'时限', 'memory limit':'内存限制',
        'output limit':'输出限制', '# test cases':'测试点', 'type':'类型', 'enabled':'启用', 'status':'状态',
        'hostname':'主机名', 'last judging':'最近评测', 'language':'语言', 'time':'时间', 'problem':'题目',
        'judgingid':'评测编号', 'priority':'优先级', 'team priority':'队伍优先级', 'start time':'开始时间',
        'result':'结果', 'contest':'比赛', 'judgehost':'评测机', 'description':'说明',
        'sort':'排序', 'visible':'可见', 'self-registration':'自行注册', 'country':'国家或地区', 'logo':'标志',
        'user':'账号', 'action':'操作', 'jid':'评测编号',
        'reason':'原因', 'repetitions':'次数', 'startuser':'发起人', 'finishuser':'处理人',
        'starttime':'开始时间', 'finishtime':'结束时间', 'valid':'有效', 'run ID':'运行编号',
        'entity type':'实体类型', 'entity ID':'实体 ID', 'last event':'最近事件', 'content':'内容',
        'entry point':'程序入口', 'allow judge':'允许评测', 'timefactor':'时间倍率', 'extensions':'扩展名', 'executable':'编译脚本'
    } %}
TWIG,
        '{%- if column.sort is defined and column.sort %}sortable{%- endif %}' =>
            "{% if key in extra %}xjury-extra {% elseif key in wide %}xjury-wide-field {% endif %}{% if key == 'timelimit' %}text-end {% endif %}{% if column.sort is defined and column.sort %}sortable{% endif %}",
        '{{- column.title|nl2br -}}' => <<<'TWIG'
{% if key == 'badges' %}题号
                        {%- elseif extra and key == 'status' and route != 'jury_judgehosts' %}状态
                        {%- elseif route == 'jury_users' and key == 'teamid' %}队伍 ID
                        {%- elseif route == 'jury_executables' and key == 'execid' %}脚本 ID
                        {%- else %}{{- headings[column.title]|default(column.title)|nl2br -}}{% endif %}
TWIG,
        // 保留原组名用于搜索和导入核对，自定义组别直接显示原名。
        '{%- set item = attribute(row.data, key) %}' => <<<'TWIG'
{%- if route == 'jury_judgehosts' and column.loadIndex is defined %}
                            {% set sample = row.data.load.value|split(' / ')[column.loadIndex] %}
                            {% set item = {value: (sample * 100)|round} %}
                        {% else %}
                            {% set item = attribute(row.data, key) %}
                        {% endif %}
                        {% if route == 'jury_teams' and key == 'category' %}
                            {% set groupName = item.value|xmu_category_label %}
                        {% elseif route == 'jury_users' and key == 'user_roles' %}
                            {% set roles = {admin:'管理员', jury:'评委', team:'参赛者', balloon:'气球发放员', clarification_rw:'答疑员',
                                judgehost:'评测机', api_source_reader:'源码读取', api_reader:'API 读取', api_writer:'API 写入'} %}
                            {% set roleNames = item.value|split(', ')|map(role => roles[role]|default(role))|join('、') %}
                        {% endif %}
TWIG,
        '{%- if item.filterKey is defined and item.filterValue is defined %}' => <<<'TWIG'
{% if route == 'jury_teams' and key == 'category' %} data-search="{{ groupName }} {{ item.value }}" data-order="{{ item.value }}"{% endif %}
                                {% if route == 'jury_users' and key == 'user_roles' %} data-search="{{ roleNames }} {{ item.value }}" data-order="{{ item.value }}"{% endif %}
                                {% if route == 'jury_languages' and key == 'allowjudge' %} data-order="{{ item.partial_arguments.value ? 1 : 0 }}"{% endif %}
                                {%- if item.filterKey is defined and item.filterValue is defined %}
TWIG,
        '{% elseif key == "status" %}' => <<<'TWIG'
{% elseif route == 'jury_rejudgings' and key == 'rejudging_status' %}
                                {{- {applied:'已应用', canceled:'已取消', ready:'待应用'}[item.value] ?? item.value|replace({'% done':'% 已完成'}) -}}
                            {% elseif route == 'jury_rejudgings' and key == 'finishuser' %}
                                {{- {'automatically applied':'自动应用', 'part of repeated rejudging':'重复评测'}[item.value] ?? item.value -}}
                            {% elseif route == 'jury_executables' and key == 'description' %}
                                {% import 'xmu/partials/jury_config_label.html.twig' as text %}
                                {{- text.choice('default_run', row.data.execid.value, item.value) -}}
                            {% elseif route == 'jury_internal_errors' and key == 'status' %}
                                {{- {open:'待处理',ignored:'已忽略',resolved:'已解决'}[item.value] ?? item.value -}}
                            {% elseif route == 'jury_teams' and key == 'category' %}
                                <span class="xjury-group" title="{{ item.value }}">{{ groupName }}</span>
                            {% elseif route == 'jury_users' and key == 'user_roles' %}
                                <span title="{{ item.value }}">{{ roleNames }}</span>
                            {% elseif key == 'status' and route in ['jury_teams', 'jury_users', 'jury_judgehosts'] %}
                                {% set states = {
                                    jury_teams: {noconn:'未访问', crit:'未提交', warn:'尚未过题', ok:'已过题'},
                                    jury_users: {noconn:'从未登录', ok:'有登录记录'},
                                    jury_judgehosts: {noconn:'未连接', crit:'离线', warn:'响应延迟', ok:'在线'}
                                } %}
                                <span class="xjury-status is-{{ item.value }}">{{ states[route][item.value]|default(item.value) }}</span>
                            {% elseif key == "status" %}
TWIG,
        '{{- item.value|printWarningContent -}}' =>
            "{% include 'xmu/partials/jury_external_warning.html.twig' with {warning:item.value} only %}",
        '{% elseif key == "country" %}' => <<<'TWIG'
{% elseif route == 'jury_team_categories' and key == 'name' %}
                                {% if row.style|default('') %}<span class="xjury-group-color" style="{{ row.style }}" aria-hidden="true"></span>{% endif %}{{ item.value }}
                            {% elseif route == 'jury_team_categories' and key in ['visible', 'allow_self_registration'] %}
                                {{- item.value == 'yes' ? '是' : '否' -}}
                            {% elseif route == 'jury_contests' and key == 'name' %}
                                {{- item.value|xmu_contest_label -}}
                            {% elseif route == 'jury_judgehosts' and key == 'enabled' %}
                                <span class="xjury-host-mode">{{ item.value == 'yes' ? '已启用' : '已暂停' }}</span>
                            {% elseif route == 'jury_judgehosts' and column.loadIndex is defined %}
                                <span class="xjury-host-load">
                                    {% if key == 'load' %}<progress value="{{ item.value }}" max="100" aria-hidden="true"></progress>{% endif %}
                                    {{- item.value }}%
                                </span>
                            {% elseif route == 'jury_judgehosts' and key == 'last_judgingid' %}
                                {{- item.value|default('—') -}}
                            {% elseif route == 'jury_queue_tasks' and key == 'priority' %}
                                {{- {low:'低', default:'默认', high:'高'}[item.value]|default(item.value) -}}
                            {% elseif route == 'jury_queue_task_judge_tasks' and key == 'valid' %}
                                {{- item.value == 'yes' ? '是' : '否' -}}
                            {% elseif route == 'jury_external_contest' and key in ['entity_type', 'type'] %}
                                {% import 'xmu/partials/jury_config_label.html.twig' as text %}
                                {{- text.choice(key == 'type' ? 'warning_type' : 'entity-type', item.filterValue, item.value) -}}
                            {% elseif route == 'jury_external_contest' and key == 'last_event' %}
                                {{- item.value|replace({' at ':' '}) -}}
                            {% elseif route in ['jury_queue_tasks', 'jury_queue_task_judge_tasks'] and key == 'starttime' and item.value == 'not started yet' %}
                                尚未开始
                            {% elseif key == 'num_teams' and item.value == 'all' %}
                                全部
                            {% elseif route == 'jury_languages' and key == 'entrypoint' %}
                                {{- item.value == 'yes' ? '需要' : '无需指定' -}}
                            {% elseif route == 'jury_contests' and key in ['activatetime', 'starttime', 'endtime'] and item.sortvalue is not null and item.value matches '/^[0-9]{1,2}:[0-9]{2}/' %}
                                <time><span>{{ item.title|slice(0, 10) }}</span> {{ item.value }}</time>
                            {% elseif key == "country" %}
TWIG,
        'title="{{ action.title }}"' => <<<'TWIG'
{% set actionLabel = {
    'edit this contest':'编辑比赛', 'delete this contest':'删除比赛', 'edit this team':'编辑参赛者',
    'delete this team':'删除参赛者', 'send clarification to this team':'发送消息', 'edit this user':'编辑账号',
    'edit this executable':'编辑脚本', 'delete this executable':'删除脚本', 'download this executable':'下载脚本',
    'edit this category':'编辑参赛分组', 'delete this category':'删除参赛分组',
    'edit this affiliation':'编辑学校或机构', 'delete this affiliation':'删除学校或机构',
    'edit this language':'编辑语言', 'delete this language':'删除语言',
    'enable judgehost':'启用评测机', 'disable judgehost':'暂停评测机', 'delete this judgehost':'删除评测机',
    'change priority to low':'设为低优先级', 'change priority to default':'恢复默认优先级',
    'change priority to high':'设为高优先级', 'view judgetasks':'查看评测任务',
    'delete this user':'删除账号', 'view problem statement':'查看题面', 'export problem as zip-file':'导出题包',
    'edit this problem':'编辑题目', 'delete this problem':'删除题目',
    'delete this problem - problem belongs to a locked contest':'题目属于已锁定的比赛，无法删除',
    'view contest problemset document':'查看比赛题面'
}[action.title]|default(action.title) %}title="{{ actionLabel }}" aria-label="{{ actionLabel }}"
TWIG,
        '<i class="fas fa-{{ action.icon }}">' =>
            '<i class="fas fa-{{ action.icon in [\'file-html\', \'file-txt\'] ? \'file-alt\' : action.icon }}" aria-hidden="true">',
        '"paging": false,' => <<<'TWIG'
"paging": false,
                {% if route == 'jury_judgehosts' %}"search": {"search": document.getElementById('xjury-search')?.value || ''},{% endif %}
                {% if extra %}"layout": {"topStart": null, "topEnd": null, "bottomStart": null, "bottomEnd": null},{% endif %}
TWIG,
        '"searchPlaceholder": "filter table",' => <<<'TWIG'
"searchPlaceholder": "搜索列表", "emptyTable": "暂无记录", "zeroRecords": "没有匹配的记录",
                    "aria": {"orderable": "，排序", "orderableReverse": "，反向排序", "orderableRemove": "，取消排序"},
TWIG,
        // 管理列表在每张表输出后立即初始化，避免等待页尾脚本时闪出完整表格。
        <<<'TWIG'
$().ready(function () {
            $('.data-table').DataTable({
TWIG => <<<'TWIG'
$('[data-jury-table]:not(.dataTable)').each(function () {
            $(this).DataTable({
TWIG,
        "{aTargets: ['sortable'], bSortable: true}," => <<<'TWIG'
{% if extra %}{aTargets: ['xjury-extra'], bVisible: $('#xjury-columns').is(':checked')},{% endif %}
                    {% if wide %}{aTargets: ['xjury-wide-field'], bVisible: !matchMedia('(max-width: 767.98px)').matches || $('#xjury-columns').is(':checked')},{% endif %}
                    {aTargets: ['sortable'], bSortable: true},
TWIG,
    ],
    'jury/versions' => [
        $section('versions', '{% for lang in data %}', '{% endblock %}') =>
            "{% include 'xmu/partials/jury_versions.html.twig' with {data:data} only %}\n",
    ],
    'jury/queue_tasks' => [
        "{{ macros.table(queueTasksTable, tableFields, numActions, {'ordering': 'false'}) }}" => <<<'TWIG'
{% if queueTasksTable %}
        {{ macros.table(queueTasksTable, tableFields, {ordering:'false'}) }}
    {% else %}
        {% include 'xmu/partials/jury_empty.html.twig' with {message:'暂无排队任务', icon:'tasks'} only %}
    {% endif %}
TWIG,
    ],
    'jury/partials/judgehost_list' => [
        "{{ macros.table(judgehosts, table_fields, {ordering: 'false'}) }}" => <<<'TWIG'
{% if judgehosts %}
    {% set fields = {
        judgehostid: table_fields.judgehostid, hostname: table_fields.hostname,
        status: {title: '连接'}, enabled: {title: '调度'},
        load: {title: '5 分钟负载', loadIndex: 0}, load15m: {title: '15 分钟负载', loadIndex: 1},
        load1h: {title: '1 小时负载', loadIndex: 2}, load5h: {title: '5 小时负载', loadIndex: 3},
        last_judgingid: table_fields.last_judgingid
    } %}
    {{ macros.table(judgehosts, fields, {ordering: 'false'}) }}
{% else %}
    {% include 'xmu/partials/jury_empty.html.twig' with {message:'暂无评测机', icon:'server'} only %}
{% endif %}
TWIG,
    ],
    'jury/judgehosts' => [
        '<div data-ajax-refresh-target>' => '<div class="xjury-host-table" data-ajax-refresh-target>',
        $section('judgehosts', "    {%- if is_granted('ROLE_ADMIN') %}", '{% endblock %}') => '',
    ],
    'jury/submissions' => [
        '<h1>Submissions</h1>' => '<h1 class="visually-hidden">{{ block(\'title\') }}</h1>',
        // 视图切换使用普通链接，避免方向键触发整页刷新。
        $section('submissions', '<div class="btn-group btn-group-sm mb-3"', '    {% if disabledLangs %}') => <<<'TWIG'
<div class="xjury-statusbar">
        <nav class="xmu-segmented xjury-views" aria-label="提交状态">
            {% for idx, type in viewTypes %}
                <a href="{{ path('jury_submissions', {view: type}) }}"
                   {% if idx == view %}aria-current="page"{% endif %}>
                    {{ {all:'全部', unverified:'待核验', unjudged:'待评测', judging:'评测中'}[type]|default(type) }}
                </a>
            {% endfor %}
        </nav>
        <button type="button" class="ui mini labeled icon button" id="filter-toggle" data-bs-toggle="collapse"
                data-bs-target="#filter-card" aria-controls="filter-card" aria-expanded="{{ hasFilters ? 'true' : 'false' }}">
            <i class="filter icon" aria-hidden="true"></i> 筛选
        </button>
    </div>
    <div id="filter-card" class="collapse{{ hasFilters ? ' show' }}">
        <div class="card mb-3">
            <div class="card-body">
                {% form_theme form 'xmu/partials/jury_form_theme.html.twig' %}
                {{ form_start(form, {attr: {class: 'row row-cols-2 row-cols-lg-3 gx-2 gx-md-3'}}) }}
                {% do form.affiliation_id.setRendered() %}
                {% for key, label in {
                    problem_id:'题目', language_id:'编程语言', category_id:'参赛分组',
                    team_id:'选手或队伍', result:'评测结果'
                } %}
                    {{ form_row(form[key], {
                        label: label, label_attr: {id: form[key].vars.id ~ '_label'}, row_attr: {class: 'mb-2'},
                        attr: form[key].vars.attr|merge({'data-placeholder':'不限'})
                    }) }}
                {% endfor %}
                <div class="col-12 d-flex gap-2">
                    {{ form_widget(form.apply, {label:'应用筛选'}) }}
                    {{ form_widget(form.clear, {label:'清空筛选'}) }}
                </div>
                {{ form_end(form) }}
            </div>
        </div>
    </div>

TWIG,
        'The following languages are currently not allowed to be judged:' => '以下语言已暂停评测',
        'The following problems are currently not allowed to be judged:' => '以下题目已暂停评测',
        $section('submissions', "$('input[name=viewtype]')", "            $('#submissions_filter_clear')") => '',
        "$('select[data-filter-field]').val([]).trigger('change');" => <<<'TWIG'
$('select[data-filter-field]').val([]).trigger('change');
                $('input:checkbox[data-filter-field]').prop('checked', false);
TWIG,
    ],
    'jury/rejudgings' => [
        '<div class="alert alert-warning">No rejudgings defined</div>' => "{% include 'xmu/partials/jury_empty.html.twig' with {message:'暂无重判记录', icon:'history'} only %}",
        $section('rejudgings', '    <p>', '{% endblock %}') => '',
    ],
    'jury/check_judgings' => [
        '{{ numChecked }} submissions checked:' => '已检查 {{ numChecked }} 份提交，',
        '{{ unexpected | length }} unexpected results,' => '其中 {{ unexpected | length }} 份与预期不符，',
        '{{ multiple | length }} automatically verified (multiple outcomes),' => '{{ multiple | length }} 份符合多个预期结果之一，',
        '{{ multiple | length }} to check manually,' => '{{ multiple | length }} 份需人工核对，',
        '{{ verified | length }} automatically verified' => '{{ verified | length }} 份符合预期。',
        '{{ numUnchecked }} submissions not checked:' => '本次跳过 {{ numUnchecked }} 份，',
        '{{ earlier | length }} verified earlier,' => '其中 {{ earlier | length }} 份之前已核对，',
        '{{ nomatch | length }} without magic string' => '{{ nomatch | length }} 份未指定预期结果。',
        '<th>problem</th><th>file(s)</th>' => '<th>题目</th><th>提交文件</th>',
        '<th>actual</th>' => '<th>实际判定</th>', '<th>expected (one of)</th>' => '<th>预期判定（任一）</th>',
        "'Automatically verified'" => "'已自动核对'", "'Verified earlier'" => "'此前已核对'",
        "'Without magic string'" => "'未指定预期结果'",
        '<h2>Problem runtime analytics</h2>' => '<h2>各题运行时间</h2>',
        <<<'TWIG'
        You probably want to <a href="{{ path('jury_contest', {'contestId': contestId }) }}">rejudge</a>
        all submissions with a reasonable overshoot and
        {%- if not is_granted('ROLE_ADMIN') %} let an admin {% endif %}
        judge the
        {%- if is_granted('ROLE_ADMIN') %}<a href="{{ path('jury_contest_request_remaining', {'contestId': contestId}) }}">{% endif %}
          remaining testcases
        {%- if is_granted('ROLE_ADMIN') %}</a>{% endif %}.
        After this compare the maximum runtime for <code>Accepted</code>
        solutions and tune those against expected <code>Time Limit Exceeded</code> solutions.<br>
TWIG => <<<'TWIG'
        <p>数据不全时，可在<a href="{{ path('jury_contest', {contestId: contestId}) }}">比赛详情</a>中调整额外时限后重判，
        {%- if is_granted('ROLE_ADMIN') %}再<a href="{{ path('jury_contest_request_remaining', {contestId: contestId}) }}">评测剩余测试点</a>{% else %}并请管理员评测剩余测试点{% endif %}。</p>
TWIG,
    ],
    'jury/clarifications' => [
        '<h1>Clarifications</h1>' => '<h1 class="visually-hidden">{{ block(\'title\') }}</h1>',
        '<div class="alert alert-danger">No active contests</div>' => "{% include 'xmu/partials/jury_empty.html.twig' with {message:'当前没有开放的比赛', icon:'calendar'} only %}",
        $section('clarifications', '<div class="float-end">', "    {%- endif %}\n\n    <script>") => <<<'TWIG'
{% set currentFilter = currentFilter in ['new', 'handled', 'general'] ? currentFilter : null %}
        <div class="xjury-statusbar">
            <nav class="xmu-segmented xjury-views" aria-label="答疑状态">
                {% for type, label in {all:'全部', new:'待回复', handled:'已处理', general:'公告'} %}
                    {% set active = type == currentFilter|default('all') %}
                    <a href="{{ path('jury_clarifications', {filter: type, queue: currentQueue}) }}"
                       {% if active %}aria-current="page"{% endif %}>{{ label }}</a>
                {% endfor %}
            </nav>
            <div class="xjury-head-actions">
                <a href="{{ path('jury_html_export_clarifications') }}" target="_blank" rel="noopener" class="ui mini button">打印记录</a>
                <a href="{{ path('jury_clarification_new') }}" class="ui mini labeled icon button"><i class="write icon" aria-hidden="true"></i>发送消息</a>
            </div>
        </div>
        {% if queues %}
            <nav class="d-flex flex-wrap align-items-center gap-2 mb-3" aria-label="答疑队列">
                <span>队列</span>
                {% for choices in [{all:'全部', unassigned:'未分配'}, queues] %}
                    {% for queue, label in choices %}
                        <a href="{{ path('jury_clarifications', {queue: queue, filter: currentFilter|default('all')}) }}"
                           class="btn btn-sm btn-secondary{{ queue == currentQueue ? ' active' }}"
                           {% if queue == currentQueue %}aria-current="page"{% endif %}>{{ label }}</a>
                    {% endfor %}
                {% endfor %}
            </nav>
        {% endif %}

        {% set groups = {
            new: {id:'newrequests', title:'待回复', items:newClarifications, empty:'暂无待回复的问题'},
            handled: {id:'oldrequests', title:'已处理', items:oldClarifications, empty:'暂无已处理的问题'},
            general: {id:'clarifications', title:'公告', items:generalClarifications, empty:'暂无公告'}
        } %}
        {% for type, group in groups %}
            {% if currentFilter is null or currentFilter == type %}
                {% if group.items %}
                    <h2 id="{{ group.id }}">{{ group.title }}</h2>
                    {% include 'jury/partials/clarification_list.html.twig' with {clarifications: group.items, direction: type == 'general' ? 'to' : 'from'} %}
                {% elseif currentFilter == type %}
                    {% include 'xmu/partials/jury_empty.html.twig' with {id:group.id, message:group.empty, icon:'comments'} only %}
                {% else %}
                    <span id="{{ group.id }}"></span>
                {% endif %}
            {% endif %}
        {% endfor %}
        {% if currentFilter is null and not (newClarifications or oldClarifications or generalClarifications) %}
            {% include 'xmu/partials/jury_empty.html.twig' with {message:'暂无答疑记录', icon:'comments'} only %}
        {% endif %}

TWIG,
        // 筛选仅改变 URL，表格内变更队列的 POST 请求沿用原版。
        "$(this).closest('label').text().trim()" => '$(this.labels).text().trim()',
        $section('clarifications', '        function doSwitch()', '        $().ready(function () {') => '',
        $section('clarifications', "            $('input[name=queue]')", "        });\n    </script>") => '',
    ],
    'jury/clarification_new' => [
        '<h1>Send Clarification</h1>' => '<h1>发送消息</h1>',
        '<div class="container clarificationform">' => '<div class="clarificationform">',
    ],
    'jury/partials/clarification_form' => [
        '{{ form_row(form.recipient) }}' => "{% form_theme form 'xmu/partials/jury_form_theme.html.twig' %}{{ form_row(form.recipient, {label:'收件人'}) }}",
        '{{ form_row(form.subject) }}' => "{{ form_row(form.subject, {label:'主题'}) }}",
        '{{ form_row(form.message) }}' => "{{ form_row(form.message, {label:'内容'}) }}",
        'rendered preview' => '预览', 'Start typing to see a preview of your message' => '',
        '<i class="fas fa-envelope"></i> Send</button>' => '<i class="fas fa-envelope" aria-hidden="true"></i> 发送</button>',
        'Add canned answer...' => '选择常用回复',
    ],
    'jury/scoreboard' => [
        '<div data-ajax-refresh-target' => "<h1 class=\"visually-hidden\">{{ block('title') }}</h1>\n    <div data-ajax-refresh-target",
        $section('scoreboard', "{% include 'partials/scoreboard.html.twig'", "\n    </div>") => <<<'TWIG'
{% if current_contest %}
            {% include 'partials/scoreboard.html.twig' with {jury: is_granted('ROLE_JURY'), public: not is_granted('ROLE_JURY'), show_balloon_public_message: not is_granted('ROLE_JURY')} %}
        {% else %}
            {% include 'xmu/partials/jury_empty.html.twig' with {message: current_contests ? '请选择比赛' : '当前没有开放的比赛', icon:'calendar'} only %}
        {% endif %}
TWIG,
        ' data-ajax-refresh-after="pinScoreheader"' => '',
        $section('scoreboard', '{% block extrafooter %}', '{% endblock %}') . '{% endblock %}' => '',
    ],
    'jury/partials/team_score_and_submissions' => [
        '>Score</h2>' => '>本场成绩</h2>',
        "{% include 'partials/scoreboard_table.html.twig' with {displayRank: true, jury: true} %}" => <<<'TWIG'
{% if scoreboard.scores[team.teamid] is defined %}
        {% include 'partials/scoreboard_table.html.twig' with {displayRank: true, jury: true} %}
    {% else %}
        <p class="xjury-empty">该参赛者暂无本场成绩。</p>
    {% endif %}
TWIG,
        '    Submissions' => '    提交记录',
        'restricted to {{ restrictionText }}' => '仅显示 {{ restrictionText }}',
        '>show all</a>' => '>查看全部</a>',
    ],
];

// 沿用原有 POST 表单及权限，用可直接操作的原生开关替代加载后拼装的按钮。
foreach ([
    'contest' => "contest.name|xmu_contest_label ~ ' ' ~ {submit:'允许提交', balloons:'发放气球', tiebreaker:'同分时比较运行时间', medals:'启用奖牌', public:'公开比赛'}[type]",
    'problem' => "contestProblem.contest.name|xmu_contest_label ~ ' 题目 ' ~ contestProblem.shortname ~ ' ' ~ (type == 'submit' ? '允许提交' : '允许评测')",
    'language' => "language.name ~ ' ' ~ {jury_language_toggle_submit:'允许提交', jury_language_toggle_judge:'允许评测', jury_language_toggle_filter_compiler_files:'按扩展名过滤文件'}[path]",
] as $entity => $label) {
    $pages["jury/partials/{$entity}_toggle"] = [
        '<input type="checkbox" data-toggle="toggle" data-size="mini" data-on="Yes" data-off="No"' =>
            '<label class="form-switch xjury-switch"><input class="form-check-input" type="checkbox" role="switch" aria-label="{{ ' . $label . ' }}"',
        '</form>' => '</label></form>',
    ];
}
foreach (['contest', 'contests', 'language', 'languages'] as $view) {
    $pages["jury/$view"]['{{ macros.toggle_extrahead() }}'] = '';
}

// 标签页沿用页面标题。详情页用编号区分，避免把姓名、账号或题目内容带入浏览历史。
$tabTitles = [
    'contests' => '比赛', 'contest' => '比赛 #{{ contest.cid }}',
    'problems' => '题目管理',
    'problemset' => '预览题面',
    'teams' => '选手与队伍',
    'team_category' => '参赛分组 #{{ teamCategory.categoryid }}',
    'team_affiliation' => '学校与机构 #{{ teamAffiliation.affilid }}',
    'scoreboard' => '榜单', 'balloons' => '气球发放',
    'submissions' => '提交', 'clarifications' => '答疑',
    'clarification' => '答疑 #{{ origclar.clarid }}', 'clarification_new' => '发送消息',
    'submission' => '提交 #{{ submission.submitid }}',
    'submission_source' => '源码 #{{ submission.submitid }}',
    'submission_edit_source' => '编辑源码 #{{ submission.submitid }}',
    'analysis/contest_overview' => '比赛统计', 'analysis/problem' => '题目统计 #{{ problem.probid }}',
    'analysis/team' => '队伍统计 #{{ team.teamid }}',
    'rejudging' => '重判 #{{ rejudging.rejudgingid }}',
    'rejudging_finish' => '处理重判 #{{ rejudging.rejudgingid }}',
    'print' => '打印', 'print_result' => '打印结果',
    'judgehost' => '评测机 {{ judgehost.hostname }}',
    'judge_tasks' => '评测任务 #{{ queueTask.queueTaskid }}',
    'executable' => '评测脚本 {{ executable.execid }}', 'executables' => '评测脚本',
    'languages' => '编程语言', 'language' => '{{ language.name }}',
    'language_edit' => '编辑语言 {{ language.langid }}',
    'config_check' => '检查配置', 'tail_log' => '系统日志',
];
foreach ([
    'contest_add' => ['Add contest', '新建比赛'], 'contest_edit' => ['Edit contest {{ contest.cid }}', '编辑比赛 #{{ contest.cid }}'],
    'problem_add' => ['Add problem', '新建题目'],
    'problem_edit' => ['Edit problem {{ problem.probid }}', "{{ uploadForm.vars.verification ? '本场验题' : '编辑题目' }} #{{ problem.probid }}"],
    'team_add' => ['Add team', '添加参赛者'], 'team_edit' => ['Edit team {{ team.teamid }}', '编辑参赛者 #{{ team.teamid }}'],
    'user_add' => ['Add user', '新建登录账号'], 'user_edit' => ['Edit user {{ user.userid }}', '编辑登录账号 #{{ user.userid }}'],
    'check_judgings' => ['Judging verifier', '核对评测结果'],
    'rejudgings' => ['Rejudgings', '重判记录'],
    'judgehosts' => ['Judgehosts', '评测机'], 'versions' => ['Compiler and runner version overview', '编译器与运行环境'],
    'internal_errors' => ['Internal errors', '评测错误'], 'team_categories' => ['Categories', '参赛分组'],
    'team_affiliations' => ['Affiliations', '学校与机构'], 'auditlog' => ['Auditlog', '操作日志'],
    'config' => ['Configuration', '系统设置'],
    'contest_finalize' => ['Finalize contest', '确认比赛成绩'],
    'user_generate_passwords' => ['Generate passwords', '参赛密码'],
    'team_category_add' => ['Add category', '新建参赛分组'],
    'team_category_edit' => ['Edit category {{ teamCategory.categoryid }}', '编辑参赛分组 #{{ teamCategory.categoryid }}'],
    'team_affiliation_add' => ['Add affiliation', '添加学校或机构'],
    'team_affiliation_edit' => ['Edit affiliation {{ teamAffiliation.affilid }}', '编辑学校或机构 #{{ teamAffiliation.affilid }}'],
    'rejudging_form' => ['Add rejudging', '发起重判'],
    'rejudging_add' => ['Creating rejudging...', '正在创建重判任务…'],
    'analysis/languages' => ['Language stats', '编程语言统计'],
    'analysis/team' => ['Team {{ team.teamid }}: {{ team.effectiveName }}', '<small class="xjury-kind">队伍统计</small> {{ team.effectiveName }}'],
    'judgehosts_edit_multiple' => ['Edit Judgehosts', '批量编辑评测机'],
    'internal_error' => ['Internal error e{{ internalError.errorid }}', '评测错误 #{{ internalError.errorid }}'],
    'internal_error_resolve' => ['Resolving internal error...', '正在处理评测错误…'],
    'language_add' => ['Add language', '添加编程语言'],
    'language_edit' => ['Edit language {{ language.langid }}', '编辑编程语言 {{ language.langid }}'],
    'executable' => ['Executable <code>{{ executable.execid }}</code>', '<small class="xjury-kind">评测脚本</small> <code>{{ executable.execid }}</code>'],
    'executable_add' => ['Add executable', '添加评测脚本'],
    'queue_tasks' => ['Queue tasks', '后台任务'],
    'error' => ['Error', '操作失败'],
    'judge_tasks' => ['Judge tasks for queue task {{ queueTask.queueTaskid }}', '队列任务 #{{ queueTask.queueTaskid }} 的评测记录'],
    'refresh_cache' => ['Refresh cache', '刷新榜单缓存'],
    'external_contest' => ['External contest', '外部比赛'],
    'external_contest_manage' => ['Configure external contest', '配置外部比赛'],
    'shadow_differences' => ['Shadow differences', '影子评测差异'],
    'tail_log' => ['Last 200 lines of <kbd>{{ logFile }}</kbd>', '日志 <kbd>{{ logFile }}</kbd> 的最近 200 行'],
    'balloons' => ['Balloons - {{ current_contest.name }}', '<small class="xjury-kind">气球发放</small> {{ current_contest.name|xmu_contest_label }}'],
] as $view => [$from, $to]) {
    $pages["jury/$view"]["<h1>$from</h1>"] = match ($view) {
        'judgehosts', 'team_categories', 'team_affiliations' => $list,
        'check_judgings', 'versions', 'internal_errors', 'auditlog', 'config', 'analysis/languages',
        'queue_tasks', 'external_contest', 'shadow_differences' => '<h1 class="visually-hidden">' . $to . '</h1>',
        'rejudgings' => <<<'TWIG'
<header class="xjury-page-head justify-content-end">
        <h1 class="visually-hidden">重判记录</h1>
        <a href="{{ path('jury_rejudging_add') }}" class="ui mini labeled icon button"><i class="plus icon" aria-hidden="true"></i>发起重判</a>
    </header>
TWIG,
        default => "<h1>$to</h1>",
    };
    $tabTitles[$view] ??= $to;
}
// 参赛分组和机构与人员页共用搜索及列选择，批量删除仍使用原表单。
$pages['jury/team_categories']["{{ button(path('jury_team_category_add'), 'Add new category', 'primary', 'plus') }}"] = '';
$pages['jury/team_affiliations']["{{ button(path('jury_team_affiliation_add'), 'Add new affiliation', 'primary', 'plus') }}"] = '';
// 保留原始的级联影响清单、错误信息和提交地址。
foreach (['delete', 'delete_modal'] as $view) {
    $pages["jury/$view"] = [
        '{% block title %}' => <<<'TWIG'
{% set removeProblem = type == 'contest problem' %}
{% set deleteVerb = removeProblem ? '移出' : '删除' %}
{% set type = {
    'problem':'题目', 'problem attachment':'题目附件', 'contest':'比赛', 'team':'参赛者', 'user':'登录账号', 'language':'编程语言',
    'judgehost':'评测机', 'team category':'参赛分组', 'team affiliation':'学校或机构', 'executable':'评测脚本'
}[type]|default(type) %}
{% set deleteTitle = removeProblem ? '从比赛移出题目' : '删除 ' ~ type ~ ' #' ~ primaryKey %}
{% block title %}
TWIG,
        "You're about to delete {{ type }} {{ primaryKey }} \"{{ description }}\"." => <<<'TWIG'
{% if removeProblem %}
    将从比赛 #{{ app.request.attributes.get('contestId') }} 移出题目 #{{ app.request.attributes.get('probId') }}「{{ description }}」。题库中的题目会保留。
{% else %}
    将删除 {{ type }} #{{ primaryKey }}「{{ description }}」。
{% endif %}
TWIG,
        'Warning, this will:' => '此操作会影响以下数据',
        'Are you sure?' => '确认{{ deleteVerb }}吗？',
        '<li>{{ message }}</li>' => "<li>{{ message == 'Cascade to problem attachment contents' ? '一并删除附件内容' : message }}</li>",
        'Error: {{ messages.0 }}' => '无法{{ deleteVerb }}。{{ messages.0 }}',
    ];
}
$pages['jury/delete'] += [
    'Delete {{ type }} {{ primaryKey }} - "{{ description }}" - {{ parent() }}' => '{{ deleteTitle }}',
    '<h1>Delete {{ type }} {{ primaryKey }} - "{{ description }}"</h1>' => '<h1>{{ deleteTitle }}</h1>',
    '>Cancel</a>' => '>取消</a>', '>Delete</button>' => '>{{ deleteVerb }}</button>',
];
$plural = "{{ count }} {% if type|slice(-1) == 'y' %}{{ type|slice(0, -1) }}ies{% else %}{{ type }}s{% endif %}";
$pages['jury/delete_modal'] += [
    "Delete $plural" => '删除 {{ count }} 项记录',
    "You're about to delete the following $plural:" => '将删除以下 {{ count }} 项记录',
    'Delete {{ type }} {{ primaryKey }} - "{{ description }}"' => '{{ deleteTitle }}',
    '{% if isError %}OK{% else %}Cancel{% endif %}' => '{% if isError %}关闭{% else %}取消{% endif %}',
    '{% block buttonText %}Delete' => '{% block buttonText %}{{ deleteVerb }}',
];
$pages['jury/balloons']['<h1>Balloons</h1>'] = '<h1 class="visually-hidden">气球发放</h1>';
$pages['jury/language'][$section('language', '<h1>Language {{ language.name }}</h1>', '<div data-ajax-refresh-target>')] =
    "{% include 'xmu/partials/jury_language_overview.html.twig' %}\n    <h2>最近提交</h2>\n    ";
$pages['jury/languages'][$section('languages', '<h1>Enabled languages</h1>', '{% endblock %}')] =
    $list . "\n    {% include 'xmu/partials/jury_language_list.html.twig' %}\n";
$pages['jury/executable']['<h1>Content</h1>'] = '<h2>脚本内容</h2>';
$pages['jury/analysis/problem']['<h1>Problem {{ problem.probid }}: '] = '<h1><small class="xjury-kind">题目统计</small> ';
$pages['jury/analysis/contest_overview']['<h1>{{ current_contest.name }}</h1>'] = '<h1><small class="xjury-kind">比赛统计</small> {{ current_contest.name|xmu_contest_label }}</h1>';
// 保留 DOMjudge 的字段名、选项值、警告和权限判断，只修改展示层。
$pages['jury/config'] += [
    $section('config', '{% block extrahead %}', '{% block content %}') => '',
    $section('config', '    {% if diffs is not null %}', '    <h1>Configuration</h1>') => '',
    $section('config', '    <form method="post">', '{% endblock %}') =>
        "    {% include 'xmu/partials/jury_config.html.twig' %}\n",
    $section('config', '{% block extrafooter %}', '{% endblock %}') . '{% endblock %}' => '',
];
$pages['jury/refresh_scoreboard'] = [
    '<strong>Warning:</strong> Refresh scoreboard cache' => '<strong>刷新榜单缓存</strong>',
    '{{ message }}' => '{{ message|xmu_jury_notice }}',
    'Recalculate caches now' => '重新计算榜单',
];
$pages['jury/user_generate_passwords'] += [
    "Generating a new password for a logged-in user\n    will cause them to be logged out immediately." => '为已登录的用户生成新密码后，该用户会立即退出登录。',
    'The passwords will be downloaded as tab-separated file as documented' => '密码将以 TSV 文件下载，请妥善保管。查看',
    '>here</a>.' => '>文件格式说明</a>。',
    '{{ form(form) }}' => <<<'TWIG'
{% form_theme form 'xmu/partials/jury_form_theme.html.twig' %}
    {{ form_start(form, {attr:{class:'mt-4'}}) }}
    {{ form_errors(form) }}
    {{ form_row(form.group, {label:'选择要重新生成密码的账号'}) }}
    {{ form_row(form.generate, {label:'生成并下载密码'}) }}
    {{ form_end(form) }}
TWIG,
];
$pages['jury/refresh_cache'] += [
    'Significant database impact' => '此操作会显著增加数据库负载',
    $section('refresh_cache', 'Refreshing the scoreboard cache', '</p>') => <<<'TWIG'
正常运行时无需刷新。确定要立即刷新{% if current_contest is not empty %}比赛「{{ current_contest.name|xmu_contest_label }}」{% else %}所有已开放比赛{% endif %}的榜单缓存吗？
TWIG,
    '<i class="fas fa-sync-alt"></i> Refresh now!' => '<i class="fas fa-sync-alt" aria-hidden="true"></i> 立即刷新',
];
$pages['jury/balloons'] += [
    '<p class="nodata">No active contest</p>' => "{% include 'xmu/partials/jury_empty.html.twig' with {message:'当前没有开放的比赛', icon:'calendar'} only %}",
    'is now frozen.' => '已封榜。',
    '<i class="fas fa-snowflake"></i> Scoreboard of c' => '<i class="fas fa-snowflake" aria-hidden="true"></i> 比赛 c',
    '<i class="fas fa-filter"></i> Filter' => '<i class="fas fa-filter" aria-hidden="true"></i> 筛选',
    $section('balloons', '<label for="affiliation-filter">', '<label for="location-filter">') => '',
    'Filter on locations(s)' => '座位', 'Filter on category(s)' => '参赛分组',
    '<i class="fas fa-times-circle"></i> Reset all' . "\n                    filters" =>
        '<i class="fas fa-times-circle" aria-hidden="true"></i> 清空筛选',
];
$pages['jury/partials/balloon_list'] = [
    '<div class="alert alert-warning">No balloons</div>' => "{% include 'xmu/partials/jury_empty.html.twig' with {message:'暂无待发放的气球', icon:'gift'} only %}",
    '<table class="data-table table table-hover table-striped table-sm balloons-table" style="width:auto">' =>
        '<div class="table-responsive"><table class="data-table table table-hover table-striped table-sm balloons-table w-100">',
    '</table>' => '</table></div>',
    '>time</th>' => '>时间</th>', '>solved</th>' => '>通过题目</th>', '>team</th>' => '>选手或队伍</th>',
    '<th scope="col">affiliation</th>' => '', 'data-affiliation-id="{{ balloon.data.affiliationid }}"' => '',
    '<td>{{ balloon.data.affiliation }}</td>' => '',
    '>location</th>' => '>座位</th>', '>category</th>' => '>参赛分组</th>', '>total</th>' => '>合计</th>',
];
$pages['jury/partials/analysis_filter'] = [
    '<div class="btn-group btn-group-sm mb-3" role="group">' => '<div class="xmu-segmented xjury-analysis-filter" role="group" aria-label="统计范围">',
    '<span class="input-group-text listtoggles">Filter:</span>' => '',
    '<label class="btn btn-secondary" for="viewtype{{ key }}">{{ label }}</label>' => <<<'TWIG'
<label for="viewtype{{ key }}">{{ {visiblecat:'可见组别', hiddencat:'隐藏组别', all:'全部队伍'}[key]|default(label) }}</label>
TWIG,
];
$pages['jury/analysis/contest_overview'] += [
    'Delayed Judgings (by more than {{ delayed_judgings.delay }}s)' => '延迟评测（超过 {{ delayed_judgings.delay }} 秒）',
    'Contest Stats' => '比赛概览', 'Language Stats' => '编程语言', 'Problems Attempted/Solved' => '各题尝试与通过队伍数',
    'Submissions Over Time' => '提交趋势', "          Problems\n" => "          题目\n", '          Teams' => '          队伍',
    "trigger: 'hover'" => "trigger: 'hover focus'",
    $section('analysis/contest_overview', '<abbr data-bs-toggle="popover"', ' {{ misc.misery_index') => <<<'TWIG'
<button type="button" class="btn btn-link p-0" data-bs-toggle="popover" data-bs-placement="bottom"
                  data-bs-title="受挫指数" data-bs-content="每队从最后一次通过题目到当前或比赛结束的分钟数乘以 3，再对所有队伍取平均。尚未通过任何题目的队伍按整场比赛时长计算。">受挫指数</button>
TWIG,
    ' }} minutes<br>' => ' }} 分钟<br>',
    "default('default')" => "default('默认')",
    '{{ j.timediff | number_format(2) }}s' => '{{ j.timediff | number_format(2) }} s',
    '<i class="fas fa-list"></i>' => '<i class="fas fa-list" aria-hidden="true"></i>',
    '# Submissions:' => '提交数 ', '# Accepted Submissions:' => '通过数 ', '# of Teams:' => '队伍数 ',
    '                Details' => '                详情',
    'scope="col">name</th>' => 'scope="col">名称</th>',
    'style="max-width: 200px">name</th>' => 'style="max-width: 200px">名称</th>',
    '>time<br>limit</th>' => '>时限</th>', '>memory<br>limit</th>' => '>内存限制</th>',
    '>test<br>cases</th>' => '>测试点</th>', '># <br>attempts/solutions</th>' => '>提交 / 通过</th>',
    '># teams<br>attempted/solved</th>' => '>尝试 / 通过队伍</th>',
    '<th scope="col">affiliation</th>' => '',
    '<td><a href="{{ link }}">{% if t.affiliation %}{{ t.affiliation.name }}{% else %}-{% endif %}</a></td>' => '',
    '>#<br>submitted/correct</th>' => '>提交 / 通过</th>', '># problems<br>attempted/solved</th>' => '>尝试 / 通过题目</th>',
    '>Misery<br>Index</th>' => '>受挫指数</th>',
    '>submit ID</th>' => '>提交编号</th>', '>judging ID</th>' => '>评测编号</th>',
    '>submit time</th>' => '>提交时间</th>', '>num judgings</th>' => '>评测次数</th>',
    '>time to<br/>first judging</th>' => '>首次评测耗时</th>',
    'There are no judgings delayed so far.' => '暂无延迟评测。',
    'There are {{ delayed_judgings.overflow }} more delayed judgings which are not shown.' => '还有 {{ delayed_judgings.overflow }} 条延迟评测未显示。',
    '.card-body.tablecard{' => '.xjury-analysis .card-body.tablecard{',
    'table tr a {' => '.xjury-analysis table tr a {',
];
$pages['jury/analysis/languages'] += [
    $section('analysis/languages', '<div class="row">', '{% endblock %}') =>
        "{% include 'xmu/partials/jury_language_stats.html.twig' %}\n",
    $section('analysis/languages', '{% block extrafooter %}', '{% endblock %}') . '{% endblock %}' => '',
];

$pages['jury/analysis/problem'] += [
    ' style="font-size: 60%;"' => '',
    '># Teams Attempted</dt>' => '>尝试队伍数</dt>', '># Teams Correct</dt>' => '>通过队伍数</dt>',
    'Submissions over Time' => '提交趋势', '          Max Runtimes' => '          最长运行时间',
    '<b>Team:</b>' => '<b>队伍</b>',
];
$pages['jury/analysis/team'] = [
    '<h1>Team {{ team.teamid }}: ' => '<h1><small class="xjury-kind">队伍统计</small> ',
    'class="col-3 mt-3"' => 'class="col-12 col-sm-6 col-lg-4 mt-3"',
    'Max Runtimes for problem {{ problem.name }}' => '{{ problem.name }} 的最长运行时间',
    '<b>(INVALID)</b>' => '<b>已忽略</b>',
    ".axisLabel('Contest Time(minutes)')" => ".axisLabel('比赛用时（分钟）')",
    ".axisLabel('Total Submissions')" => ".axisLabel('累计提交次数')",
    'key: "{{ result }}"' => 'key: "{{ text.choice(\'results_remap\', result, result)|e(\'js\') }}"',
    ".attr({id: 'maxline'})" => ".attr({class: 'maxline'})",
    'svg #maxline' => 'svg .maxline',
    'Submissions over Time' => '提交趋势',
];
foreach (['team', 'problem'] as $view) {
    $pages["jury/analysis/$view"] += [
        'Misc Statistics' => '统计概览', '># Submissions</dt>' => '>提交数</dt>', '># Correct</dt>' => '>通过数</dt>',
        '          Judging Results' => '          评测结果',
        'key: "Max Runtimes"' => 'key: "最长运行时间"',
        'key: "Judging Results"' => 'key: "评测结果"',
        '"label" : "{{ result }}"' => '"label" : "{{ text.choice(\'results_remap\', result, result)|e(\'js\') }}"',
        ".axisLabel('Runtime(in s)')" => ".axisLabel('运行时间（秒）')",
        '.axisLabel("Judgings")' => '.axisLabel("评测编号")',
        ".axisLabel('Number of submissions')" => ".axisLabel('提交次数')",
        '.axisLabel("Judgement")' => '.axisLabel("评测结果")',
        '<b>Submitted:</b>' => '<b>提交时间</b>',
        '<b>First file:</b>' => '<b>首个文件</b>',
        '<b>max. Runtime:</b>' => '<b>最长运行时间</b>',
        "'s</b><br/>'" => "' s<br/>'",
        '<small>click to view judging</small>' => '<small>点击查看评测详情</small>',
    ];
}

// DOMjudge 先按原始结果键统计，再把图表加入 NVD3 1.8.6 的异步队列。
// 只给本次提交趋势图设置中文显示名与坐标轴，不改公用绘图函数或其他页面。
foreach (['contest_overview' => '', 'problem' => ', minBucketCount = 10, maxBucketCount = 101'] as $view => $limits) {
    $draw = "createSubmissionGraph(submission_stats, contest_start_time, contest_duration_seconds, submissions$limits);";
    $pages["jury/analysis/$view"]['key: "{{ result }}"'] =
        'key: "{{ result }}", label: "{{ text.choice(\'results_remap\', result, result)|e(\'js\') }}"';
    $pages["jury/analysis/$view"][$draw] =
        "const graphIndex = nv.render.queue.length;\n" . str_replace(['minBucketCount = ', 'maxBucketCount = '], '', $draw) . "\n" . <<<'JS'
submission_stats.forEach(series => { series.key = series.label; });
nv.render.queue[graphIndex].callback = chart => {
    const units = {seconds:'秒', minutes:'分钟', hours:'小时', days:'天', weeks:'周', years:'年'};
    const unit = chart.xAxis.axisLabel().match(/\((\w+)\)$/)?.[1];
    if (units[unit]) chart.xAxis.axisLabel('比赛用时（' + units[unit] + '）');
    chart.yAxis.axisLabel('提交次数');
    chart.update();
};
JS;
}

// 标准单场视图的列顺序固定。多场、重判对照和影子评测保留完整的横向表格。
$pages['jury/partials/submission_list']['submissions-table table-full-clickable-cell'] =
    "submissions-table table-full-clickable-cell{{ not showContest and not showExternalResult and rejudging is not defined ? ' xjury-attempts' }}";
$pages['jury/partials/clarification_list']['table-sm table-full-clickable-cell'] =
    "table-sm table-full-clickable-cell{{ not shadowMode() and (current_contest or current_contests|length <= 1) and queues|length <= 1 ? ' xjury-questions-list' }}";
$pages['jury/analysis/contest_overview'] += [
    "height: 500px;\n  max-height: 500px;" => 'max-height: 500px;',
    ".axisLabel('# of Submissions')" => ".axisLabel('提交次数')", '.axisLabel("Language")' => ".axisLabel('语言')",
    ".axisLabel('# of Teams')" => ".axisLabel('队伍数')", '.axisLabel("Problem")' => ".axisLabel('题目')",
];
foreach (['Attempted' => ['尝试', 'red', '#0d74ce'], 'Accepted' => ['通过', 'green', '#218358']] as $series => [$caption, $color, $newColor]) {
    foreach (['lang,count', 'prob'] as $entry) {
        $start = "key: \"$series\",\n    color: '$color',\n    values: [\n      {% for $entry ";
        $pages['jury/analysis/contest_overview'][$start] = strtr($start, [$series => $caption, $color => $newColor]);
    }
}

// 图表下载按钮会改变标题栏高度，与图表容器同时生成。
$downloadGraphs = "{% include 'jury/analysis/download_graphs.html.twig' %}";
foreach (['contest_overview', 'team', 'problem'] as $view) {
    $boundary = "{% endblock %}\n\n{% block extrafooter %}";
    // 原模板从上游布局闭合两层栅格容器。新版布局需要在统计页内部配对，避免图表落到正文外。
    $pages["jury/analysis/$view"]['{% block content %}'] =
        '{% block content %}<div class="xjury-analysis"><div class="row"><div class="col-12">';
    $close = $view === 'team' ? '</div></div>' : '</div></div></div>';
    $pages["jury/analysis/$view"][$boundary] = "$close\n$downloadGraphs\n$boundary\n{% import 'xmu/partials/jury_config_label.html.twig' as text %}";
    $pages["jury/analysis/$view"][$downloadGraphs] = '';
}
$pages['jury/analysis/download_graphs'] = [
    '$(function () {' => "document.addEventListener('xmu:jury-content', function () {",
    '<button class="btn btn-sm btn-outline-secondary"' =>
        '<button type="button" aria-label="下载 SVG 图表" class="btn btn-sm btn-outline-secondary"',
    '<i class="fas fa-download"></i>' => '<i class="fas fa-download" aria-hidden="true"></i>',
];
// SVG 也可离线下载，图表的判定色直接使用 Radix 浅色值。
$chartColors = <<<'TWIG'
set colors = {
    'correct': '#218358', 'wrong-answer': '#ce2c31', 'timelimit': '#e2a336',
    'run-error': '#c2298a', 'compiler-error': '#60646c', 'no-output': '#6550b9',
    'frozen': '#0d74ce', 'output-limit': '#1c2024', 'aborted': '#641723',
}
TWIG;
foreach (['analysis/contest_overview', 'analysis/problem', 'analysis/team', 'partials/submission_graph'] as $view) {
    $pages["jury/$view"][$section($view, 'set colors = {', '%}')] = $chartColors . ' ';
    $pages["jury/$view"]['.duration(250)'] = ".duration(0).noData('暂无数据')";
    if ($view === 'analysis/team' || $view === 'analysis/problem') {
        $pages["jury/$view"]['.style("stroke", "#F00")'] =
            '.style("stroke", "#ce2c31").style("stroke-width", "0.5px")';
    }
}
$pages['jury/analysis/team']['nv.models.stackedAreaChart()'] =
    "nv.models.stackedAreaChart().duration(0).noData('暂无数据')";
$pages['jury/partials/submission_graph'] += [
    '$(function () {' => "document.addEventListener('xmu:jury-content', function () {",
    '.style("stroke", "#F00")' => '.style("stroke", "#ce2c31")',
    '.style("stroke-width", "2px")' => '.style("stroke-width", "0.5px")',
    "|default('grey') }}{% else %}grey{% endif %}" => "|default('#60646c') }}{% else %}#60646c{% endif %}",
];
$pages['jury/submission'] += [
    'color: silver' => 'color: var(--slate-11)',
    'border: 3px solid #438ec3;' => 'border: var(--xmu-rule);',
];
$pages['jury/rejudging'] = [
    '<h1>Rejudging r{{ rejudging.rejudgingid }} {% if not rejudging.valid %}(canceled){% endif %}</h1>' =>
        '<h1>重判 #{{ rejudging.rejudgingid }} {% if not rejudging.valid %}（已取消）{% endif %}</h1>',
    // 新建任务尚未加入提交时，隐藏的进度条也会参与 Twig 渲染。
    '(done / (todo + done)) * 100 | number_format' => 'todo + done > 0 ? (done * 100 / (todo + done))|round : 0',
];
foreach (['print', 'print_result'] as $view) {
    $pages["jury/$view"]['<h1 class="text-center">Print source</h1>'] = '<h1>打印源代码</h1>';
}
// 标题已经显示编号，登录名和测试数据入口分别放在对应的表单里。
foreach (['contest', 'team', 'user', 'problem'] as $kind) {
    $view = $kind . '_edit';
    $pages["jury/$view"][$section($view, '    <div class="row">', "    {% include 'jury/partials/{$kind}_form.html.twig' %}")] = '';
}
foreach (['problem_add', 'problem_edit'] as $view) {
    $pages["jury/$view"]['{% block content %}'] = <<<'TWIG'
{% block extrahead %}
    {{ parent() }}
    {{ macros.select2_extrahead() }}
{% endblock %}

{% block content %}
TWIG;
}
// 更换字段布局，保留上游选题原型、动态增删控件、颜色选择和账号联动脚本。
foreach (['contest' => '<table class="table table-sm table-striped">', 'team' => '<script>'] as $kind => $marker) {
    $view = "jury/partials/{$kind}_form";
    $prefix = strstr(file_get_contents("templates/$view.html.twig"), $marker, true);
    if (!$prefix || !str_contains($prefix, '{{ form_start(form) }}')) {
        throw new RuntimeException("模板 $view 与 DOMjudge 9.0.2 不匹配。");
    }
    $pages[$view] = [$prefix => "{% include 'xmu/partials/jury_{$kind}_fields.html.twig' %}\n"];
}
// 在正文解析完成时同步设置联动字段，避免刷新时先显示全部选项。
foreach (['partials/team_form', 'partials/contest_form', 'partials/language_form'] as $form) {
    $pages["jury/$form"]['$(function () {'] = "document.addEventListener('xmu:jury-content', function () {";
}
$pages['jury/partials/contest_form'] += [
    'data-collection-holder data-after-add="bindColor"' =>
        'data-collection-holder data-index="{{ max(form.problems|keys|merge([-1])) + 1 }}" data-after-add="bindColor"',
    'data-delete class="btn btn-danger"><i class="fas fa-trash-alt">' =>
        'data-delete class="btn btn-outline-danger" title="移出本场比赛" aria-label="移出本场比赛"><i class="fas fa-trash-alt" aria-hidden="true">',
    '</table>' . "\n\n" . '<script type="text/html" data-prototype>' =>
        '</table></div></section>' . "\n" . '<script type="text/html" data-prototype>',
    <<<'TWIG'
    <tfoot>
    <tr>
        <td colspan="7"></td>
        <td>
            <button type="button" data-add class="btn btn-success"><i class="fas fa-plus"></i></button>
        </td>
    </tr>
    </tfoot>
TWIG => '',
    '{{ form_end(form) }}' => "{{ form_row(form.save, {label:'保存比赛'}) }}\n{{ form_end(form) }}",
];
foreach (['problem'=>'题目', 'shortname'=>'题号', 'points'=>'分值', 'allowSubmit'=>'提交', 'allowJudge'=>'评测', 'color'=>'颜色', 'lazyEvalResults'=>'提前停止评测'] as $key => $label) {
    $pages['jury/partials/contest_form']["{{ form.problems.vars.prototype.$key.vars.label }}"] = $label;
    foreach (["problem.$key", "form.problems.vars.prototype.$key"] as $field) {
        $pages['jury/partials/contest_form']["{{ form_widget($field) }}"] =
            "{{ form_widget($field, {attr:$field.vars.attr|merge({'aria-label':'$label'})}) }}";
    }
}
// 只替换指定整页模板中的单行 title 块。弹窗的同名块是可见的对话框标题。
foreach ($tabTitles as $view => $caption) {
    $template = file_get_contents("templates/jury/$view.html.twig");
    if (!preg_match('/^{% block title %}.*{% endblock %}$/m', $template, $block)) {
        throw new RuntimeException("无法定位评委页面 $view 的标题。");
    }
    $pages["jury/$view"][$block[0]] = '{% block title %}' . $caption . '{% endblock %}';
}
foreach (require __DIR__ . '/jury_views.php' as $view => $updates) {
    $key = "jury/$view";
    $pages[$key] = ($pages[$key] ?? []) + $updates;
}

// 同一行的各列指向同一份评测，只把编号加入键盘导航。
$judgingRow = $section('submission', '{% for judging in judgings %}', '{% endfor %}');
$pages['jury/submission'][$judgingRow] = strtr($judgingRow, $pages['jury/submission'] + [
    '<a href="{{ link }}"' => '<a href="{{ link }}" tabindex="-1"',
    '<a href="{{ link }}">j{{ judging.judgingid }}' =>
        '<a href="{{ link }}" aria-label="评测 j{{ judging.judgingid }}"{% if selectedJudging and selectedJudging.judgingid == judging.judgingid %} aria-current="true"{% endif %}>j{{ judging.judgingid }}',
]);

// 调试包和测试点的下载链接只保留一个键盘焦点。
foreach ([
    '                    {% if selectedJudging.debugPackages | length > 0 %}',
    "                            <a href=\"{{ path('jury_problem_testcase_fetch'",
] as $first) {
    $block = $section('submission', "<div style=\"float: right;\">\n" . $first, '</div>');
    $actions = strtr($block, $pages['jury/submission'] + [
        '<div style="float: right;">' => '<div class="xjury-submission-actions">',
        '<i class="fas fa-download"></i>' => '<i class="fas fa-download" aria-hidden="true"></i>',
        '<i class="fas fa-upload"></i>' => '<i class="fas fa-upload" aria-hidden="true"></i>',
        '<i class="fas fa-gavel"></i>' => '<i class="fas fa-gavel" aria-hidden="true"></i>',
        '&nbsp;' => '',
    ]);
    $pages['jury/submission'][$block] = preg_replace(
        '~<a (href="[^"]+")>\s*<button class="btn btn-sm btn-outline-secondary" >(.+?)</button>\s*</a>~s',
        '<a $1 class="btn btn-sm btn-outline-secondary">$2</a>',
        $actions
    );
}
return $pages;
