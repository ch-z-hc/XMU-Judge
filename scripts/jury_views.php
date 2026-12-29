<?php declare(strict_types=1);

// 仅替换评委模板。表单提交、权限、评测与赛内模板仍由 DOMjudge 处理。
$views = [];
foreach (['team_affiliation' => 'group', 'team_category' => 'group', 'judgehost' => 'host',
          'config_check' => 'checks', 'problemset' => 'problemset'] as $view => $partial) {
    $views[$view][$section($view, '{% block content %}', '{% endblock %}')] =
        "{% block content %}\n    {% include 'xmu/partials/jury_$partial.html.twig' %}\n";
}

$views['language_add']['{% block content %}'] = <<<'TWIG'
{% import "jury/jury_macros.twig" as macros %}
{% block extrahead %}{{ parent() }}{{ macros.select2_extrahead() }}{% endblock %}
{% block content %}
TWIG;
$views['language_edit'][$section('language_edit', '    <div class="row">', "    {% include 'jury/partials/language_form.html.twig' %}")] = '';
$views['partials/language_form'] = [
    '$extensionsHolder.find(\':input\').length' => '{{ max(form.extensions|keys|merge([-1])) + 1 }}',
    $section('partials/language_form', '<div class="row">', '<script>') =>
        "{% include 'xmu/partials/jury_language_fields.html.twig' %}\n",
    '<button type="button" class="btn btn-secondary"><i class="fas fa-plus"></i></button>' =>
        '<button type="button" class="btn btn-link p-0"><i class="fas fa-plus" aria-hidden="true"></i> 添加扩展名</button>',
    'class="btn btn-danger"><i class="fas fa-trash">' =>
        'class="btn btn-outline-secondary" aria-label="移除扩展名"><i class="fas fa-trash-alt" aria-hidden="true">',
    '$inputGroup.append($formControl);' => '$inputGroup.append($formControl.attr("aria-label", "文件扩展名"));',
    'addDeleteLink($newForm);' => 'addDeleteLink($newForm); $newForm.find("input").trigger("focus");',
    '$extensionDiv.remove();' => '$extensionDiv.remove(); $addExtensionButton.trigger("focus");',
];
$views['rejudging_form'] = [
    $section('rejudging_form', '    <script>', '    </script>') . '    </script>' => '',
    $section('rejudging_form', '    <div class="row">', '{% endblock %}') =>
        "    {% include 'xmu/partials/jury_rejudging_fields.html.twig' %}\n",
];
$views['executables'] = [
    $section('executables', '<h1>Used executables</h1>', '{% endblock %}') => <<<'TWIG'
{% include 'xmu/partials/jury_list.html.twig' %}
    <h2>使用中</h2>
    {{ macros.table(executables_used, table_fields, {'ordering': 'false'}) }}
    <h2>未使用</h2>
    {{ macros.table(executables_unused, table_fields, {'ordering': 'false'}) }}
TWIG,
];
$views['executable'] = [
    "{{ form(uploadForm, { 'id': 'execUploadForm'}) }}" => <<<'TWIG'
{% form_theme uploadForm 'xmu/partials/jury_form_theme.html.twig' %}
                {{ form_start(uploadForm, {id:'execUploadForm', attr:{class:'xjury-form'}}) }}
                {{ form_errors(uploadForm) }}
                {{ form_row(uploadForm.archive, {label:'替换脚本的 ZIP 压缩包'}) }}
                {{ form_row(uploadForm.upload, {label:'替换脚本', attr:{class:'btn-outline-danger'}}) }}
                {{ form_end(uploadForm) }}
TWIG,
    '{{ form_widget(form) }}' => "{% if form.submit is defined %}{{ form_row(form.submit, {label:'保存文件'}) }}{% endif %}{{ form_widget(form) }}",
];

$views['clarification'][$section('clarification', '    <div class="container clarificationform">', '{% endblock %}')] =
    "    {% include 'xmu/partials/jury_clarification.html.twig' %}\n";
foreach (['rejudging' => 'false', 'shadow_differences' => 'true'] as $view => $shadow) {
    $views[$view][$section($view, '<h2 class="mt-4">Details</h2>', '<div data-ajax-refresh-target')] =
        "{% include 'xmu/partials/jury_result_filters.html.twig' with {shadow:$shadow} %}\n    ";
    $views[$view][$section($view, "$('input[name=viewtype]')", $view === 'rejudging' ? "$('#statistics-toggle')" : "$('.select2').select2();")] = '';
    $views[$view]["$('.select2').select2();"] = '';
}

$views['print'] = [
    '<div class="container submitform">' => '<div class="submitform">',
    '{{ form(form) }}' => <<<'TWIG'
{% form_theme form 'xmu/partials/jury_form_theme.html.twig' %}
        {{ form_start(form, {attr:{class:'xjury-form'}}) }}{{ form_errors(form) }}
        {{ form_row(form.code, {label:'源文件'}) }}
        {{ form_row(form.langid, {label:'编程语言'}) }}
        {{ form_row(form.print, {label:'打印'}) }}{{ form_end(form) }}
TWIG,
];

$views['print_result'] = [
    '<div class="container">' => '<div>',
    'File has been printed' => '打印完成',
    'Error while printing. Contact staff.' => '打印失败，请联系管理员。',
];

$views['external_contest_manage'] = [
    '{{ form_start(form) }}' =>
        '{% form_theme form \'xmu/partials/jury_form_theme.html.twig\' %}{{ form_start(form) }}{{ form_errors(form) }}',
    '{{ form_row(form.type) }}' => '{{ form_row(form.type, {label:\'数据来源\'}) }}',
    '{{ form_row(form.source) }}' => '{{ form_row(form.source, {label:\'地址\', help:\'使用比赛包时填写目录，使用 CCS 时填写比赛接口地址。\'}) }}',
    '{{ form_row(form.username) }}' => '{{ form_row(form.username, {label:\'用户名\'}) }}',
    '{{ form_label(form.password) }}' => '{{ form_label(form.password, \'密码\') }}',
    '{{ form_widget(form.password) }}' => '{{ form_widget(form.password, {type:\'password\'}) }}',
    '<i class="fa fa-eye"></i>' => '<i class="fa fa-eye" aria-hidden="true"></i>',
    'id="show-hide-password-button"' => 'id="show-hide-password-button" aria-label="显示或隐藏密码"',
    '{{ form_row(form.save) }}' => '{{ form_row(form.save, {label:\'保存更改\'}) }}',
];

$views['executable'] += [
    '{% block content %}' => <<<'TWIG'
{% block content %}
    <div class="xjury-crumb"><a href="{{ path('jury_executables') }}">← 评测脚本</a></div>
TWIG,
    '<a class="btn btn-secondary btn-sm"' . "\n                               data-ajax-modal" =>
        '<a class="btn btn-outline-danger btn-sm" data-ajax-modal',
    '\'Download ZIP\'' => '\'下载 ZIP\'',
    '\'Delete\', \'danger\'' => '\'删除\', \'outline-danger\'',
    '<th>Description</th>' => '<th>说明</th>',
    '<th>Type</th>' => '<th>类型</th>',
    '<th>Used as {{ executable.type }} script</th>' => '<th>使用范围</th>',
    '<td>{{ executable.type }}</td>' =>
        '<td>{{ {compare:\'答案比较\', run:\'运行\', debug:\'调试\', compile:\'编译\'}[executable.type] ?? executable.type }}</td>',
    '{{ executable.description }}' =>
        '{% import \'xmu/partials/jury_config_label.html.twig\' as text %}{{ text.choice(\'default_run\', executable.execid, executable.description) }}',
    '<em>default compare</em>' => '默认比较脚本',
    '<em>default run</em>' => '默认运行脚本',
    '<span class="nodata">none</span>' => '<span class="nodata">未使用</span>',
    'We exclude these files from editing since we could not detect their encoding (e.g. they are binary files):' =>
        '以下文件的编码无法识别，不能在线编辑。',
    'No files in this executable.' => '脚本中没有文件。',
    '<i class="fas fa-download"></i> Download file' => '<i class="fas fa-download" aria-hidden="true"></i> 下载文件',
    '<i class="fas fa-trash"></i> Delete file' => '<i class="fas fa-trash" aria-hidden="true"></i> 删除文件',
    '<i>or</i>' => '',
    '<sub>x-bit</sub>' => '<small>可执行</small>',
];

$views['balloons'] = [
    '{{ category.name }}' => '{{ category|xmu_category_label }}',
    '<label for="category-filter">' => '{% if filteredCategories|length + availableCategories|length > 1 %}<label for="category-filter">',
    "</select>\n                    </div>" => "</select>{% endif %}\n                    </div>",
];
$views['partials/balloon_list'] = [
    'title="mark balloon as done"' => 'title="标为已发放" aria-label="标记气球 #{{ balloon.data.balloonid }} 已发放"',
    '<i class="fas fa-running">' => '<i class="fas fa-running" aria-hidden="true">',
    '<i class="far fa-check-circle"></i>' => '<i class="far fa-check-circle" aria-hidden="true"></i><span class="visually-hidden">已发放</span>',
    '<i class="far fa-hourglass"></i>' => '<i class="far fa-hourglass" aria-hidden="true"></i><span class="visually-hidden">待发放</span>',
    '<td>{{ balloon.data.balloonid }}' => '</td><td>{{ balloon.data.balloonid }}',
    '{{ balloon.data.category }}' => '{{ balloon.data.team.category|xmu_category_label }}',
    "</td>\n                {%- endif -%}" => '{%- endif -%}</td>',
];

$views['auditlog'] = [
    $section('auditlog', '{% block extrahead %}', '{% block content %}') => '',
    $section('auditlog', '{% if maxPages > 1 %}', '{% endblock %}') =>
        "{% include 'xmu/partials/jury_auditlog.html.twig' %}\n",
];

$views['clarification'] += [
    "$('#clar_answers').change(clarificationAppendAnswer);" => <<<'TWIG'
$('#clar_answers').change(clarificationAppendAnswer);
        $('#xjury-insert-answer').on('click', function () {
            const box = $('#jury_clarification_message');
            const message = box.val().replace(/\n$/, '');
            box.val(message ? message + '\n' + this.value : this.value).trigger('focus');
            box.scrollTop(box[0].scrollHeight);
            previewClarification(box, $('#messagepreview'));
        });
TWIG,
    '\'Are you sure you want to change the \' + field + \' of clarification \' + clarId + \' to "\' + value + \'"?\'' =>
        '\'将答疑 #\' + clarId + \' 的\' + (field === \'subject\' ? \'主题\' : \'队列\') + \'改为「\' + value + \'」吗？\'',
    '$(this).closest(\'div\').find(\'.clarification-\' + field + \'-form\').show();' =>
        '$(this).closest(\'div\').find(\'.clarification-\' + field + \'-form\').show().find(\'select\').trigger(\'focus\');',
    '$(this).closest(\'div\').find(\'.clarification-\' + field).show();' =>
        '$(this).closest(\'div\').find(\'.clarification-\' + field).show().find(\'button\').trigger(\'focus\');',
];

$views['partials/clarification_form'] = [
    '{% if answers is defined and answers|length > 0 %}' => <<<'TWIG'
{% if answers is defined and answers|length == 1 %}
            <button type="button" class="btn btn-outline-secondary" id="xjury-insert-answer" value="{{ answers|first }}" title="{{ answers|first }}">插入常用回复</button>
        {% elseif answers is defined and answers|length > 1 %}
TWIG,
    '<span class="input-group-text"><i class="fas fa-fish"></i></span>' => '',
    'id="clar_answers"' => 'id="clar_answers" aria-label="常用回复"',
];

$views['internal_error'] = [
    '<div class="col-lg-6">' => '<div class="col-12">',
    '{% if affectedText is not null %}' => <<<'TWIG'
{% set kind = {judgehost:'评测机',language:'语言',problem:'题目',executable:'脚本'}[internalError.disabled.kind] ?? internalError.disabled.kind %}
                {% if affectedText is not null %}
TWIG,
    "{% else %}\n                                {{ affectedText }}" => <<<'TWIG'
{% elseif internalError.disabled.kind == 'judgehost' %}
                                {{ internalError.disabled.hostname|default('') }} <span class="text-muted">已删除</span>
                            {% else %}
                                {{ affectedText }}
TWIG,
    '<pre class="output_text">{{ internalError.judgehostlog | base64_decode }}</pre>' => <<<'TWIG'
{% set log = internalError.judgehostlog|base64_decode %}
                        {% if log|trim != '' %}
                            <pre class="output_text" tabindex="0" aria-label="评测机日志">{{ log }}</pre>
                        {% else %}
                            <span class="text-muted">暂无日志</span>
                        {% endif %}
TWIG,
    "{% if internalError.status == 'open' %}" => "{% if internalError.status == 'open' %}\n        <div class=\"d-flex flex-wrap gap-2\">",
    "</form>\n    {% endif %}" => "</form>\n        </div>\n    {% endif %}",
    '<th>Description</th>' => '<th>说明</th>',
    '<th>Time</th>' => '<th>时间</th>',
    '<th>Status</th>' => '<th>状态</th>',
    '<th>Related judging</th>' => '<th>关联评测</th>',
    '<th>Related judging run / testcase</th>' => '<th>关联测试点</th>',
    '<th>All affected judgings</th>' => '<th>涉及评测</th>',
    '<th>Related contest</th>' => '<th>关联比赛</th>',
    '<th>Judgehost log snippet</th>' => '<th>日志</th>',
    '{{ internalError.status | capitalize }}' =>
        '{{ {open:\'待处理\', ignored:\'已忽略\', resolved:\'已解决\'}[internalError.status] ?? internalError.status }}',
    '<span class="nodata">None</span>' => '<span class="nodata">无</span>',
    'rank: {{ tc.rank }}' => '序号 {{ tc.rank }}',
    'description: {{ tc.description }}' => '说明 {{ tc.description }}',
    'original filename:' => '原文件名',
    'testcase group: {{ (tc.sample) ? \'sample\' : \'secret\' }}' => '{{ tc.sample ? \'样例\' : \'正式测试点\' }}',
    '<th>Affected {{ internalError.disabled.kind }}</th>' => '<th>{{ kind }}</th>',
    'class="btn btn-danger"' => 'class="btn btn-outline-danger"',
    'class="btn btn-success"' => 'class="btn btn-primary"',
    '<i class="fas fa-times"></i> Ignore error' => '<i class="fas fa-times" aria-hidden="true"></i> 忽略错误',
    '<i class="fas fa-check"></i> Mark as resolved and re-enable {{ internalError.disabled.kind }}' =>
        '<i class="fas fa-check" aria-hidden="true"></i> 标为已解决并重新启用{{ kind }}',
    '<table class="table table-sm table-striped">' => '<table class="table xjury-attributes">',
];

$views['internal_error_resolve'] = [
    'Resolving internal error. This might take a while...' => '正在处理评测错误，请稍候…',
];

$views['rejudging_add'] = [
    'Creating rejudging. This might take a while...' => '正在创建重判任务，请稍候…',
];

$views['error'] = [
    "{{ error|default('Unknown error') }}" => "{{ error|default('未知错误')|xmu_jury_notice }}",
];

$views['judge_tasks'] = [
    '{{ judgeTaksPriority }}' => "{{ {low:'低', default:'默认', high:'高'}[judgeTaksPriority]|default(judgeTaksPriority) }}",
    'macros.table(judgeTasksTable, tableFields, numActions, ' => 'macros.table(judgeTasksTable, tableFields, ',
    '<th>Submission</th>' => '<th>提交</th>',
    '<th>Judging</th>' => '<th>评测</th>',
    '<th>Priority</th>' => '<th>优先级</th>',
];

$views['check_judgings'] = [
    '\'Unexpected results\'' => '\'结果与预期不符\'',
    '\'Automatically verified (multiple outcomes)\'' => '\'已自动核对（多种预期结果）\'',
    '\'Check manually\'' => '\'待人工核对\'',
    'Verify all multiple outcome submissions:' => '核对有多种预期结果的提交',
    '<i class="fas fa-check"></i> Verify</button>' => '<i class="fas fa-check" aria-hidden="true"></i> 全部核对</button>',
];

$views['rejudging'] += [
    '<th>Reason</th>' => '<th>原因</th>',
    '<th>Issued by</th>' => '<th>发起人</th>',
    '<th>{% if rejudging.valid %}Accepted{% else %}Canceled{% endif %} by</th>' =>
        '<th>{{ rejudging.valid ? \'应用人\' : \'取消人\' }}</th>',
    '<th>Start time</th>' => '<th>开始时间</th>',
    '<th>Apply time</th>' => '<th>结束时间</th>',
    '<th>Queued</th>' => '<th>进度</th>',
    '<th>Repetitions</th>' => '<th>重复评测</th>',
    '>none<' => '>无<',
    'automatically applied' => '自动应用',
    'part of a repeated judging' => '重复评测',
    'unfinished judgings (out of {{ todo + done }})' => '份待完成，共 <span data-total>{{ todo + done }}</span> 份',
    'role="progressbar"' => 'role="progressbar" aria-label="重判进度"',
    $section('rejudging', '                var $matrixData =', "            }\n        });") => <<<'JS'
                const counts = document.querySelector('[data-new-todo]');
                if (!counts) return;
                const matrix = $('[data-new-rejudging-matrix]');
                const buttons = $('[data-new-rejudging-buttons]');
                const actions = $('[data-rejudging-buttons]');
                $('[data-rejudging-matrix]').html(matrix.children());
                // 已完成的重判保留原有对话框，避免自动刷新时中断确认操作并留下遮罩。
                if (!actions.find('.modal').length || !buttons.find('.modal').length) {
                    actions.html(buttons.children());
                }
                buttons.remove();

                const todo = Number(counts.textContent);
                const total = Number(counts.dataset.total);
                const percent = total ? Math.round(100 * (total - todo) / total) : 0;
                const row = $('[data-todo]').text(todo).closest('tr').toggleClass('d-none', todo <= 0);
                row.find('[data-total]').text(total);
                row.find('.progress-bar').attr('aria-valuenow', percent).css('width', percent + '%');

JS,
    'Judgings in this rejudging will be applied automatically.' => '本次重判结果将自动应用。',
    'The following languages are currently not allowed to be judged:' => '以下语言已暂停评测',
    'The following problems are currently not allowed to be judged:' => '以下题目已暂停评测',
    'Statistics over repeated rejudgings' => '重判统计',
    'Runtime spread' => '用时差异',
    'Judging Run Differences' => '评测结果不一致的提交',
    'Judgehost stats' => '评测机统计',
    'Judging verdicts' => '评测结果',
    '<th>submission/testcase</th><th>spread</th><th>#judgings</th><th>result</th>' =>
        '<th>提交 / 测试点</th><th>用时差</th><th>评测次数</th><th>结果</th>',
    '<th>Judgehost</th><th>#judgings</th><th>avg. runtime</th><th>std.dev.</th><th>avg. duration</th>' =>
        '<th>评测机</th><th>评测次数</th><th>平均用时</th><th>标准差</th><th>平均时长</th>',
    '<th>jID</th><th>rID</th><th>Judgehost</th><th>duration (incl. compile)</th><th>verdict</th>' =>
        '<th>评测编号</th><th>重判编号</th><th>评测机</th><th>总时长（含编译）</th><th>结果</th>',
    'Left out {{ stats.judging_runs_differ_overflow }} submissions with different judging results.' =>
        '另有 {{ stats.judging_runs_differ_overflow }} 份结果不一致的提交。',
];

// 宽统计表独立滚动，保留各表标题和筛选区的位置。
$stats = $section('rejudging', '    {% if stats %}', '    <h2 class="mt-4">Details</h2>');
$views['rejudging'][$stats] = strtr($stats, $views['rejudging'] + [
    '<table class="table table-sm table-striped">' => '<div class="table-responsive"><table class="table table-sm table-striped">',
    '</table>' => '</table></div>',
]);
$views['partials/rejudging_submissions'] = [
    'data-new-todo>' => 'data-new-todo data-total="{{ todo + done }}">',
];

$views['partials/rejudging_buttons'] = [
    '\'Cancel rejudging\', \'danger\'' => '\'取消重判\', \'outline-danger\'',
    '\'Apply rejudging\', \'success\'' => '\'应用重判结果\', \'primary\'',
    '<i class="fas fa-sync"></i> Repeat rejudging' => '<i class="fas fa-sync" aria-hidden="true"></i> 再次重判',
    '>Repeat rejudging<' => '>再次重判<',
    'value="Repeat rejudging"' => 'value="确认重判"',
    'This will create a new rejudging with the same submissions as this rejudging.' => '将对同一批提交再次发起重判。',
    'aria-label="Close"' => 'aria-label="关闭"',
    'id="rejudge-modal"' => 'id="rejudge-modal" aria-labelledby="rejudge-title"',
    '<div class="modal-dialog"' => '<div class="modal-dialog modal-dialog-scrollable modal-dialog-centered"',
    '<h5 class="modal-title">' => '<h5 class="modal-title" id="rejudge-title">',
    '<div class="modal-body">' => '<div class="modal-body d-block">',
    '>Cancel<' => '>取消<',
];

$views['partials/rejudging_matrix'] = [
    '<div class="mt-2">' => '<div class="table-responsive mt-3"{% if not used %} hidden{% endif %}>',
    'Overview of changes' => '结果变化',
    'old vs. new verdicts' => '行表示原结果，列表示新结果',
    '{{ verdict }} (new)' => '新结果 {{ verdict }}',
    '{{ originalVerdict }} (old)' => '原结果 {{ originalVerdict }}',
    'newverdict: newVerdict}' => 'newverdict: newVerdict, show_statistics: showStatistics}',
];

$views['rejudging_finish'] = [
    'Applying rejudge may take some time, please be patient.' => '正在应用重判结果，请稍候。',
    '<h1>{{ action | capitalize }} rejudging' => '<h1>{{ action == \'apply\' ? \'应用重判结果\' : \'取消重判\' }}',
];

$views['shadow_differences'] += [
    'No active contest' => '暂无已开放的比赛',
];

$views['partials/shadow_matrix'] = [
    '<div class="mt-2">' => '<div class="mt-2 table-responsive">',
    '{{ verdict }} (local)' => '{{ verdict }}（本地）',
    '{{ externalVerdict }} (external)' => '{{ externalVerdict }}（外部）',
    'external vs. local verdicts' => '行表示外部结果，列表示本地结果',
];

$views['base'] = [
    '<h1>Keyboard shortcuts</h1>' => '<h2>键盘快捷键</h2>',
    'display this help, ' => '显示帮助，',
    'to exit' => '退出',
    'go to the next item, e.g. next submission' => '下一条',
    'go to the previous item, e.g. previous submission' => '上一条',
    'open the list of submissions' => '打开提交列表',
    'open a specific submission, e.g. <code>s42↵</code> to go to submission 42' => '查看指定提交',
    'open the list of teams' => '打开人员管理',
    'open to a specific team' => '查看指定参赛者',
    'open the list of problems' => '打开题目列表',
    'open a specific problem' => '查看指定题目',
    'open the list of clarifications' => '打开答疑列表',
    'open a specific clarification' => '查看指定答疑',
    'open a specific judging' => '查看指定评测',
    'open the scoreboard' => '打开榜单',
];

$views['submission'] = [
    '{{- selectedJudging.result | printValidJuryResult -}}' => <<<'TWIG'
{% if xmu_verdicts[selectedJudging.result] is defined %}
                                    {% include 'xmu/partials/verdict.html.twig' with {verdict:xmu_verdicts[selectedJudging.result]} only %}
                                {% else %}
                                    {{ selectedJudging.result | printValidJuryResult }}
                                {% endif %}
TWIG,
    'Judging is not ready yet!' => '评测尚未完成。',
    'Note that this is a multi-pass problem, and only data of the failing pass is presented.' =>
        '本题采用多轮评测，仅显示未通过的那一轮数据。',
    '<pre class="output_text">' => '<pre class="output_text" tabindex="0">',
    '{{ maxRunTimes[judging.judgingId] }}s' => '{{ maxRunTimes[judging.judgingId] }} s',
    '{{ externalJudgement.starttime | printtimediff(externalJudgement.endtime) }}s' =>
        '{{ externalJudgement.starttime | printtimediff(externalJudgement.endtime) }} s',
    ' style="padding: 0.1rem 0.5rem; font-size: 0.7em"><i class="fa-solid fa-gavel"></i> judge remaining' =>
        '><i class="fa-solid fa-gavel" aria-hidden="true"></i> 评测剩余测试点',
    "                                external\n" => "                                外部结果\n",
    "(external:\n" => "（外部结果\n",
    '-#})' . "\n                            {% endif %}" => '-#}）' . "\n                            {% endif %}",
    'There was no interaction log.' => '无交互日志',
    '<div class="card card-body output_text">{{ selectedJudging.compileMetadata }}</div>' =>
        '<div class="card card-body output_text" tabindex="0">{{ selectedJudging.compileMetadata }}</div>',
    '<div class="mb-2">' . "\n            {# Display testcase results #}" =>
        '<div class="xjury-run-results table-responsive">',
    '{{ runsOutput[runIdx].metadata | printMetadata }}' =>
        '{% if runsOutput[runIdx].metadata is not null %}{{ runsOutput[runIdx].metadata | printMetadata }}',
    '{% if runsOutput[runIdx].metadata is not null %}' => '',
    '<i class="fa-regular fa-copy"></i>' => '<i class="fa-regular fa-copy" aria-hidden="true"></i>',
    '<button type="button" class="btn btn-link" onclick="navigator.clipboard.writeText(' =>
        '<button type="button" class="btn btn-link" aria-label="复制测试点目录" onclick="navigator.clipboard.writeText(',
    "<div class=\"card\">\n        <div class=\"card-header\">\n            <h1 style=\"display: inline;\">" =>
        "<div>\n        <div class=\"xjury-submission-head\">\n            <h1>",
    '<div class="submission-summary mb-2">' => '<div class="xjury-submission-meta">',
    "{% if not submission.importError %}\n                <div style=\"float: right;\">" =>
        "{% if not submission.importError %}\n                <div class=\"xjury-submission-actions\">",
    '<div class="mb-2">' . "\n                " . '<h3 style="display: inline;">' =>
        '<div class="xjury-judging-head"><h3>',
    '<span style="font-size: 70%; font-weight: normal;">' => '<span class="xjury-judging-result">',
    '{{ submission.problem.timelimit * submission.language.timeFactor }}s' =>
        '<span>{{ submission.problem.timelimit * submission.language.timeFactor }} s</span>',
    "{{ submission.user | entityIdBadge('u') }}" =>
        "{% if submission.user.externalid != submission.user.username %}{{ submission.user | entityIdBadge('u') }}{% endif %}",
    '(ignored)' => '（已忽略）',
    'This submission is not used during scoreboard calculations.' => '本次提交不计入榜单。',
    '(external: {{ externalJudgement.result | printValidJuryResult }})' => '（外部结果 {{ externalJudgement.result | printValidJuryResult }}）',
    ', on {{ judgehosts | printHosts }}' => '，评测机 {{ judgehosts | printHosts }}',
    '&nbsp;[aborted]' => '（已中止）',
    '(resubmit of ' => '（原提交 ',
    's{{ submission.originalSubmission.submitid }}</a>)' => 's{{ submission.originalSubmission.submitid }}</a>）',
    '(resubmitted as' => '（重新提交为',
    "{%- endfor -%}\n                    )" => "{%- endfor -%}\n                    ）",
    '<i class="fas fa-users" title="Team:"></i>' => '<span class="xjury-field-label">参赛者</span>',
    '<i class="fas fa-user" title="User:"></i>' => '<span class="xjury-field-label">账号</span>',
    '<i class="fas fa-trophy" title="Contest:"></i>' => '<span class="xjury-field-label">比赛</span>',
    '<i class="fas fa-book-open" title="Problem:"></i>' => '<span class="xjury-field-label">题目</span>',
    '<i class="fas fa-comments" title="Language:"></i>' => '<span class="xjury-field-label">语言</span>',
    '<i class="fas fa-clock" title="Submittime:"></i>' => '<span class="xjury-field-label">提交时间</span>',
    '<i class="fas fa-stopwatch" title="Allowed runtime:"></i>' => '<span class="xjury-field-label">时间限制</span>',
    '<i class="fas fa-code" title="Source code:"></i>' => '<span class="xjury-field-label">源码</span>',
    '<i class="fas fa-link" title="External link:"></i>' => '<span class="xjury-field-label">外部链接</span>',
    '<th scope="col">start</th>' => '<th scope="col">开始时间</th>',
    '<th scope="col">max runtime</th>' => '<th scope="col">最长用时</th>',
    '<th scope="col">judgehost</th>' => '<th scope="col">评测机</th>',
    '<th scope="col">result</th>' => '<th scope="col">结果</th>',
    '<th scope="col">rejudging</th>' => '<th scope="col">重判</th>',
    'remaining test cases requested to be judged' => '已请求评测剩余测试点',
    'Waiting for {{ requestedOutputCount }} team output(s) (or full debug package) to be grabbed and uploaded.' =>
        '正在等待评测机上传 {{ requestedOutputCount }} 份选手输出或完整调试包。',
    'Actual result {{ selectedJudging.result | printValidJuryResult }} does NOT match expected result(s):' =>
        '实际结果为 {{ selectedJudging.result | printValidJuryResult }}，与下列预期结果不符。',
    'Actual result {{ selectedJudging.result | printValidJuryResult }} matches one of multiple expected results:' =>
        '实际结果为 {{ selectedJudging.result | printValidJuryResult }}，符合下列预期结果之一。',
    'Actual result matches the expected result ({{ selectedJudging.result | printValidJuryResult }}).' =>
        '实际结果 {{ selectedJudging.result | printValidJuryResult }} 符合预期。',
    'This judging did not use the same {{ type}} version for all testcases.' => '各测试点使用的 {{ type }} 版本不一致。',
    'This may lead to unexpected results. Versions used:' => '版本差异可能影响评测结果。使用的版本如下。',
    'External ID: {{- submission.externalid -}}' =>
        '<span><span class="xjury-field-label">外部 ID</span><span>{{ submission.externalid }}</span></span>',
    '(ID: {{- submission.externalid -}})' => '（ID {{ submission.externalid }}）',
    'View in external CCS' => '在外部系统查看',
    'This submission could not be imported into DOMjudge and thus will only show external data.' => '提交导入失败，仅显示外部数据。',
    'The error during import was:' => '导入错误',
    'This submission is for a problem that is not part (anymore) of the contest of the submission.' => '本题已不在这场比赛中。',
    'Results differ!' => '评测结果不一致',
    'This submission was judged as' => '外部评测结果为',
    ', but as' => '，本地评测结果为',
    'by DOMjudge.' => '。',
    'Shadow difference verified' => '差异已核验',
    'Judging j{{ selectedJudging.judgingid }}' => '评测 j{{ selectedJudging.judgingid }}',
    '(rejudging' => '（重判',
    ', reason: {{ selectedJudging.rejudging.reason }})' => '，原因 {{ selectedJudging.rejudging.reason }}）',
    'r{{ judging.rejudging.rejudgingid }} ({{ judging.rejudging.reason }})' =>
        'r{{ judging.rejudging.rejudgingid }}（{{ judging.rejudging.reason }}）',
    '(Invalid)' => '（无效）',
    'External result:' => '外部结果',
    ', started at ' => '，开始于 ',
    ', took ' => '，用时 ',
    'title="completed: ' => 'title="完成时间 ',
    '&nbsp;[still judging - busy {{ selectedJudging.starttime | printtimediff }}]' =>
        '，已评测 {{ selectedJudging.starttime | printtimediff }} 秒',
    ', not started yet' => '，尚未开始',
    '(external judging started: ' => '（外部评测开始于 ',
    '                            )</span>' => '                            ）</span>',
    ', finished in ' => '，用时 ',
    '&nbsp;[still judging - busy {{ externalJudgement.starttime | printtimediff }}]' =>
        '，已评测 {{ externalJudgement.starttime | printtimediff }} 秒',
    'Debug Package ({{ debug_package.judgehost.hostname }})' => '调试包（{{ debug_package.judgehost.hostname }}）',
    '(claimed by {{ selectedJudging.juryMember }})' => '（{{ selectedJudging.juryMember }} 已认领）',
    'Judge submission' => '评测此提交',
    'compilation metadata' => '编译信息',
    'compilation output' => '编译输出',
    'There were no compiler errors or warnings.' => '没有编译错误或警告。',
    'previous s{{ lastSubmission.submitid }}' => '上次提交 s{{ lastSubmission.submitid }}',
    "(verify comment: '{{ lastJudging.verifyComment }}')" => '（核验备注「{{ lastJudging.verifyComment }}」）',
    'Comment posted to iCAT.' => '已将备注发送至 iCAT。',
    'Run #{{ run.rank }}' => '测试点 #{{ run.rank }}',
    '(terminated)' => '（已终止）',
    '(finished late)' => '（延迟完成）',
    '                                       queued' => '                                       排队中',
    '                                       judging' => '                                       评测中',
    '                                    Input' => '                                    输入数据',
    'Reference Output' => '参考输出',
    'Truncated' => '已截断',
    '                                        Team Output' => '                                        选手输出',
    'Retrieve Full Team Output' => '获取完整选手输出',
    'show complete metadata' => '查看完整运行信息',
    'The submission output (<code>{{ runsOutput[runIdx].output_limit }}</code>) was' =>
        '输出超过上限 <code>{{ runsOutput[runIdx].output_limit }}</code>，',
    'truncated because of the configured output limit.' => '已截断。',
    'Run not used for final result.' => '此测试点未计入最终结果。',
    'Run not started/finished yet.' => '此测试点尚未完成评测。',
    '<h5>Validator output</h5>' => '<h5>校验器输出</h5>',
    '<h5>Diff output</h5>' => '<h5>输出差异</h5>',
    '<h5>Validator/Submission interaction</h5>' => '<h5>校验器与程序的交互</h5>',
    '<h5>Program output</h5>' => '<h5>程序输出</h5>',
    '<h5>Program error output</h5>' => '<h5>标准错误输出</h5>',
    '<h5>Judging system output (info/debug/errors)</h5>' => '<h5>评测系统日志</h5>',
    '<h5>Judge message for the team</h5>' => '<h5>给选手的反馈</h5>',
    '<h5>Validator metadata</h5>' => '<h5>校验器信息</h5>',
    'There was no validator output.' => '无校验器输出',
    'There was no diff output.' => '无差异输出',
    'There was no program output.' => '无程序输出',
    'There was no stderr output.' => '无标准错误输出',
    'There was no judging system output.' => '无评测系统日志',
    'show complete validator metadata' => '查看完整校验器信息',
    ' by the external CCS' => '',
];

$views['partials/submission_graph'] = [
    '<span id="graphs" style="font-weight: bold;">' => '<span class="fw-bold">',
    '            <div class="card" style="display: inline-block" id="externalruntime">' =>
        '            <div>',
    '<script>' => "<script>\n    {% import 'xmu/partials/jury_config_label.html.twig' as text %}",
    'j{{ judging.judgingid }} ({{ judging.result }})' =>
        'j{{ judging.judgingid }}（{{ text.choice(\'results_remap\', judging.result, judging.result)|e(\'js\') }}）',
    'return "<b>Testcase " + obj.data.description + "</b><br><b>Runtime:</b> " + format(obj.data.value) + "s";' =>
        'return "<b>测试点 " + obj.data.description + "</b><br><b>运行时间</b> " + format(obj.data.value) + " s";',
    'max runtime:</b> " + format(obj.data.value) + "s"' => '最长运行时间</b> " + format(obj.data.value) + " s"',
    "d3.format(',f')(d) + 's'" => "d3.format(',f')(d) + ' s'",
    "d3.format(',.1f')(d) + 's'" => "d3.format(',.1f')(d) + ' s'",
    'run.description(true)|default(run.rank)|escape("js")' => 'run.description(true)|default(run.rank)|e("html")|e("js")',
    'run.description|default(run.rank)' => 'run.description|default(run.rank)|e("html")|e("js")',
    'testcase CPU times' => '各测试点 CPU 用时',
    'External Testcase CPU times' => '外部测试点 CPU 用时',
    'Max. CPU times' => '最长 CPU 用时',
    '.axisLabel(\'CPU time\')' => '.axisLabel(\'CPU 用时\')',
    '.axisLabel("testcase rank")' => '.axisLabel("测试点编号")',
    '.axisLabel("Testcase Rank")' => '.axisLabel("测试点编号")',
    '.axisLabel("Judging")' => '.axisLabel("评测编号")',
    'key: "Max Runtime"' => 'key: "最长用时"',
    '| max:' => '　最长',
    '| sum:' => '　合计',
    'key: "Runtime"' => 'key: "用时"',
];

foreach (['selectedJudging', 'externalJudging'] as $judging) {
    foreach (['maxRuntime', 'sumRuntime'] as $metric) {
        $duration = "{{ $judging.$metric | number_format(3, '.', '') }}";
        $views['partials/submission_graph'][$duration . 's'] = $duration . ' s';
    }
}

$views['submission_source'] = [
    '(resubmitted as' => '（重新提交为',
    'Entry point' => '程序入口',
    'Go to diff to original submission' => '查看与原提交的差异',
    'Diff to original submission' => '与原提交的差异',
    'and diff to previous submission' => '与上次提交的差异',
    '(resubmit of' => '（原提交',
    's{{ submission.originalSubmission.submitid }}</a>)' => 's{{ submission.originalSubmission.submitid }}</a>）',
    "{%- endfor -%}\n            )" => "{%- endfor -%}\n            ）",
];

$views['partials/submission_diff'] = [
    'Files added' => '新增文件',
    'Files removed' => '删除文件',
    'Files changed' => '修改文件',
    'Files unchanged' => '未修改文件',
    '<i class="fas fa-download"></i> Download' => '<i class="fas fa-download" aria-hidden="true"></i> 下载',
    '<i class="fas fa-pencil-alt"></i> Edit' => '<i class="fas fa-pencil-alt" aria-hidden="true"></i> 编辑',
];

$views['partials/verify_form'] = [
    'with comment "{{ judging.verifyComment }}"' => '，备注「{{ judging.verifyComment }}」',
    'by <code>{{ judging.juryMember }}</code>' => '（<code>{{ judging.juryMember }}</code>）',
    'post to iCAT' => '发送至 iCAT',
    '<button class="btn btn-outline-secondary btn-sm" id="post-to-icat">' =>
        '<button type="button" class="btn btn-outline-secondary btn-sm" id="post-to-icat">',
    '<i class="fas fa-external-link-alt"></i>' => '<i class="fas fa-external-link-alt" aria-hidden="true"></i>',
];

$views['partials/external_contest_info'] = [
    "{{ externalContestSource.getReadableType }}\n                    at" =>
        "{{ {'CCS API (URL)':'CCS 接口', 'Contest package (directory)':'比赛包目录'}[externalContestSource.getReadableType]|default(externalContestSource.getReadableType) }}",
    '{{ status }}' => "{{ {OK:'正常', Critical:'超时'}[status]|default(status) }}",
    '<th>Source</th>' => '<th>数据来源</th>',
    '<th>Username</th>' => '<th>用户名</th>',
    '<th>Password</th>' => '<th>密码</th>',
    '<th>Command</th>' => '<th>导入命令</th>',
    '<th>Status</th>' => '<th>状态</th>',
    '<th>Last event ID</th>' => '<th>最近事件 ID</th>',
    '<th>External provider information</th>' => '<th>外部系统</th>',
    '<th>External contest information</th>' => '<th>外部比赛</th>',
    'Event feed reader never checked in.' => '尚未收到事件读取器的心跳。',
    'Received {{ externalContestSource.lastHTTPCode }} HTTP code.' =>
        '收到 HTTP 状态码 {{ externalContestSource.lastHTTPCode }}。',
    ', last checked in {{ externalContestSource.lastPollTime | printtimediff }}s ago.' =>
        '，上次心跳在 {{ externalContestSource.lastPollTime | printtimediff }} 秒前。',
    'Version:' => '版本',
    'Provider name:' => '名称',
    'Provider version:' => '服务版本',
    'Provider build date:' => '构建时间',
    'Valid: {{ sourceService.validContestSource | printYesNo }}' =>
        '数据源{{ sourceService.validContestSource ? \'有效\' : \'无效\' }}',
    'Error: {{ sourceService.loadingError }}' => '错误 {{ sourceService.loadingError }}',
    'Name: {{ sourceService.contestName }}' => '比赛名称 {{ sourceService.contestName }}',
    'Start time:' => '开始时间',
    'Duration:' => '比赛时长',
];

$views['external_contest'] = [
    "'Edit', 'primary', 'edit'" => "'编辑', 'primary', 'edit'",
    '<i class="fas fa-filter"></i> Filter' => '<i class="fas fa-filter" aria-hidden="true"></i> 筛选',
    '{{ form(form) }}' => <<<'TWIG'
{% form_theme form 'xmu/partials/jury_form_theme.html.twig' %}
                {{ form_start(form) }}
                {{ form_errors(form) }}
                {{ form_row(form['entity-type'], {label:'实体类型'}) }}
                {{ form_row(form.type, {label:'警告类型'}) }}
                {{ form_row(form.clear, {label:'清空筛选'}) }}
                {{ form_end(form) }}
TWIG,
    '#external_configuration_warnings_filter_clear' => '#{{ form.clear.vars.id }}',
    'domjudge_external_configuration_filter' => 'domjudge_external_source_filter',
];

$views['partials/external_contest_warnings'] = [
    'macros.table(warningTable, warningTableFields, 0, ' => 'macros.table(warningTable, warningTableFields, ',
];

$views['partials/external_contest_warning_header'] = [
    '    Warnings' => '    警告',
];

$views['partials/submission_list'] = [
    '                            Local' => '                            本地',
    '                            External' => '                            外部',
];

return $views;
