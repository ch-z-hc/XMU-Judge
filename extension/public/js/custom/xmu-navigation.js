// 浏览器可直接恢复整页快照，跳过服务器。只记录登录状态的变化，不保存账号或会话信息。
let xmuPageState;
window.addEventListener('pageshow', event => {
    const account = document.querySelector('.xmu-navigation .xmu-account');
    if (!account && !document.getElementById('loginform')) return;
    const key = 'xmu.loginState';
    const state = account?.querySelector('a[href*="/logout"]') ? 'in:' : 'out:';
    try {
        const current = localStorage.getItem(key);
        if (!event.persisted) {
            xmuPageState = current?.startsWith(state) ? current : state + Date.now();
            if (current !== xmuPageState) localStorage.setItem(key, xmuPageState);
            return;
        }
        if (current && current === xmuPageState) {
            document.body.style.visibility = '';
            return;
        }
    } catch {
        if (!event.persisted) return;
    }
    // 用 GET 重新验证，避免重发上一页的表单。
    location.replace(location.pathname + location.search);
});
window.addEventListener('pagehide', event => {
    // DOMjudge 首次启用自动刷新时写入 42，离开页面前保存实际滚动位置。
    if (window.refreshEnabled && document.querySelector('.xjury-page')) {
        try {
            if (localStorage.getItem('lastUrl') === location.href) {
                localStorage.setItem('scrollTop', String(window.scrollY));
            }
        } catch { /* 浏览器禁用存储时继续使用原生滚动恢复。 */ }
    }
    if (event.persisted && document.querySelector('.xmu-navigation, #loginform')) {
        document.body.style.visibility = 'hidden';
    }
});

// 异步弹窗、切换版本和独立详情页共用同一份源码预览。
const xmuSourceModule = '../xmu-submission.js' + new URL(document.currentScript.src).search;
function xmuHighlightSources(root) {
    for (const code of root.querySelectorAll('.xmu-source code[data-highlight]')) {
        import(xmuSourceModule).then(module => module.highlight(code)).catch(() => {
            // 资源不可用时保留可复制的纯文本。
        });
    }
}
document.addEventListener('DOMContentLoaded', () => xmuHighlightSources(document));
document.addEventListener('show.bs.modal', event => xmuHighlightSources(event.target));

document.addEventListener('click', async event => {
    const link = event.target.closest('.modal [data-xmu-version]');
    if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    const body = link.closest('.modal-body');
    if (body.ariaBusy === 'true') return;
    body.ariaBusy = 'true';
    try {
        const response = await fetch(link.href, {headers: {'X-Requested-With': 'XMLHttpRequest'}});
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const code = doc.querySelector('.modal-body .xmu-code');
        if (!response.ok || !code) throw new Error();
        body.replaceChildren(code);
        body.scrollTop = 0;
        xmuHighlightSources(code);
        code.querySelector('[aria-current="true"]')?.focus();
    } catch {
        location.assign(link.href);
    } finally {
        body.ariaBusy = 'false';
    }
});

document.addEventListener('change', event => {
    const select = event.target.closest('[data-source-file]');
    if (!select) return;
    const viewer = select.closest('.xmu-source');
    viewer.querySelectorAll('pre').forEach((pre, index) => {
        pre.hidden = index !== select.selectedIndex;
    });
    const copyBtn = viewer.querySelector('[data-copy-source]');
    if (copyBtn) {
        clearTimeout(copyBtn._copyTimer);
        copyBtn.classList.remove('is-copied');
        copyBtn.querySelector('span').textContent = '复制';
    }
});

// 只使用经校验的题号或单个题目字母。正式赛和 VP 由命令行查询当前场次。
function updateSubmitExample(panel) {
    const form = panel.closest('form');
    const { mode, pid } = panel.dataset;
    const problem = form.querySelector('#vp_problem_id, #submit_problem_problem')?.selectedOptions[0];
    const letter = mode === 'vp' ? /^([A-Za-z])\. / : /^([A-Za-z]) - /;
    const target = mode === 'practice' && /^[1-9]\d*$/.test(pid)
        ? '--practice -p ' + pid
        : problem?.value && !problem.disabled && problem.text.trim().match(letter)?.[1].toUpperCase();
    const lang = form.querySelector('#xmu-language-select, #vp_language, #submit_problem_language');
    const lid = lang?.value || Array.from(lang?.options ?? []).find(o => o.value && !o.disabled)?.value;
    const uploads = form.querySelector('input[type=file]:enabled')?.files;
    const selected = uploads?.[0]?.name;
    const files = { cpp: 'main.cpp', cpp23: 'main.cpp', c: 'main.c', py3: 'main.py', java: 'Main.java' };
    // 命令只允许使用 CLI 支持的纯文件名，避免将 shell 元字符带入复制内容。
    const file = selected && /^[A-Za-z0-9_][A-Za-z0-9+_.-]*$/.test(selected) ? selected : files[lid];
    const ext = file?.includes('.') ? file.split('.').pop() : '';
    const inferred = ext === 'C' ? 'cpp'
        : { cpp: 'cpp', cc: 'cpp', cxx: 'cpp', 'c++': 'cpp', c: 'c', py: 'py3', java: 'java' }[ext?.toLowerCase()];
    const flag = lid === inferred ? '' : ' -l ' + lid;
    const example = panel.querySelector('[data-xmu-example]');
    const command = target && (uploads?.length ?? 0) <= 1 && Object.hasOwn(files, lid)
        ? 'submit ' + (mode === 'practice' ? '' : '-p ') + target + ' ' + file + flag : '';
    const code = example.querySelector('code');
    if (code.textContent !== command) {
        code.textContent = command;
        const button = example.querySelector('button');
        button.classList.remove('is-copied');
        if (button._copyLabel) button.querySelector('span').textContent = button._copyLabel;
    }
    example.hidden = !command;
    panel.querySelector('[data-xmu-cli-empty]').hidden = !!command;
}

document.addEventListener('toggle', event => {
    if (event.target.matches('details.xmu-cli[open]')) updateSubmitExample(event.target);
}, true);
document.addEventListener('change', event => {
    // DOMjudge 处理上传文件后会直接更改选中的题目和语言。
    const panel = event.target.form?.querySelector('details.xmu-cli[open]');
    if (panel) updateSubmitExample(panel);
});

document.addEventListener('click', async event => {
    const command = event.target.closest('button[data-xmu-copy-cli]');
    if (command) {
        updateSubmitExample(command.closest('.xmu-cli'));
        const label = command.querySelector('span');
        command._copyLabel ??= label.textContent;
        return copyXmuText(command, command.parentElement.querySelector('code'), label);
    }
    const button = event.target.closest('[data-copy-source]');
    if (!button) return;
    const content = button.closest('.xmu-source').querySelector('pre:not([hidden]) code');
    const label = button.querySelector('span');
    return copyXmuText(button, content, label);
});

async function copyXmuText(button, content, label) {
    const panel = button.closest('.xmu-cli');
    const text = content.textContent;
    if (!text) return;
    let copied = false;
    try {
        await navigator.clipboard.writeText(text);
        copied = true;
    } catch {
        // 校园网 HTTP 下 Clipboard API 可能不可用。
        window.getSelection()?.selectAllChildren(content);
        try { copied = document.execCommand('copy'); } catch { /* 保留选区供手动复制。 */ }
        if (copied) window.getSelection()?.removeAllRanges();
    }
    if (panel && content.textContent !== text) return;
    clearTimeout(button._copyTimer);
    button.classList.toggle('is-copied', copied);
    label.textContent = panel?.dataset.mode === 'contest'
        ? (copied ? 'Copied' : 'Select and copy') : (copied ? '已复制' : '已选中，请复制');
    button._copyTimer = window.setTimeout(() => {
        button.classList.remove('is-copied');
        if (panel) {
            label.textContent = button._copyLabel;
            return;
        }
        label.textContent = button.closest('.xmu-submission-detail') ? '复制代码' : '复制';
    }, 1800);
}

// 公开榜的提交记录由 DOMjudge 异步插入，接口使用语言 ID。
function formatPublicLanguages(container) {
    if (!container) return;
    const names = new Map([['py3', 'Python 3'], ['python3', 'Python 3'], ['cpp', 'C++'], ['cpp23', 'GNU C++23']]);
    const format = () => {
        container.querySelectorAll('[data-language-id]').forEach(cell => {
            const name = names.get(cell.textContent.trim());
            if (name) cell.textContent = name;
        });
    };
    format();
    new MutationObserver(format).observe(container, {childList: true});
}
document.addEventListener('DOMContentLoaded', () => {
    // 原生榜单只局部刷新表格。到结束或解冻时间后同步导航，避开正在填写的弹窗。
    const remaining = Number(document.querySelector('[data-phase-change]')?.dataset.phaseChange);
    if (remaining > 0) {
        // 预约最长 30 天，可能超出单次 setTimeout 能表示的毫秒数。
        const due = Date.now() + (remaining + 1) * 1000;
        const refresh = () => {
            const delay = due - Date.now();
            if (delay > 0) {
                setTimeout(refresh, Math.min(delay, 2147483647));
                return;
            }
            const modal = document.querySelector('.modal.show');
            if (modal) modal.addEventListener('hidden.bs.modal', () => location.reload(), {once:true});
            else location.reload();
        };
        refresh();
    }
    formatPublicLanguages(document.querySelector('#submission-list-item')?.closest('[data-submissions-url]'));
});
// 服务器确认入队后才离开当前页面。网络错误时不自动重试，避免重复提交。
async function xmuPostSubmission(form, send, message) {
    if (send.disabled) return;
    message('');
    send.disabled = true;
    send.dataset.xmuSending = '1';
    send.classList.add('loading');
    const timeout = new AbortController();
    const timer = setTimeout(() => timeout.abort(), 45000);
    let accepted = false;
    try {
        const response = await fetch(form.action, {
            method: 'POST', headers: {'X-Requested-With': 'XMLHttpRequest'},
            body: new FormData(form), signal: timeout.signal
        });
        if (response.status === 413) {
            message('上传内容超过服务器限制，请缩小文件后重试。');
            return;
        }
        if (response.redirected || response.status === 401) {
            message('登录已过期。请先复制代码，再重新登录。');
            return;
        }
        if (response.status === 403 && !response.headers.get('content-type')?.includes('json')) {
            message('当前账号无法提交，请先复制代码，再检查登录状态和参赛组别。');
            return;
        }
        const data = await response.json();
        const detailUrl = data.detailUrl || data.url;
        if (response.ok && detailUrl) {
            accepted = true;
            location.assign(detailUrl);
        } else {
            message(data.error || '提交未成功，请检查登录状态和提交设置。');
        }
    } catch {
        message('未能确认提交结果。请在新标签页查看提交记录，确认后再重试。');
    } finally {
        clearTimeout(timer);
        if (!accepted) {
            send.disabled = false;
            delete send.dataset.xmuSending;
            send.classList.remove('loading');
        }
    }
}

window.addEventListener('pageshow', () => {
    for (const send of document.querySelectorAll('[data-xmu-sending]')) {
        send.disabled = false;
        delete send.dataset.xmuSending;
        send.classList.remove('loading');
    }
});

// DOMjudge 从同一个文件控件读取源码并生成提交确认。切换到粘贴时暂存原文件。
const practiceDrafts = new WeakMap();
function syncPracticeSource(event) {
    const input = event.target;
    if (event.type === 'input' && !input.matches('[data-xmu-paste]')) return;
    if (event.type === 'change' && !input.matches('#submit_problem_language, .xmu-source-methods input')) return;
    const form = input.form;
    const paste = form?.querySelector('[data-xmu-paste]');
    if (!paste) return;
    const file = form.querySelector('#submit_problem_code');
    const language = form.querySelector('#submit_problem_language');
    if (input.name === 'source_mode') {
        const editing = input.value === 'paste';
        const entry = form.querySelector('#submit_problem_entry_point');
        const previous = editing ? file : paste;
        const next = editing ? paste : file;
        practiceDrafts.set(previous, { files: editing ? file.files : null, language: language.value, entry: entry.value });
        const saved = practiceDrafts.get(next);
        form.querySelector('#xmu-upload').hidden = editing;
        paste.hidden = paste.disabled = !editing;
        file.required = !editing;
        if (!editing && saved) file.files = saved.files;
        if (saved && (!editing || paste.value)) {
            language.value = saved.language;
            language.dispatchEvent(new Event('change', { bubbles: true }));
            entry.value = saved.entry;
            return;
        }
    }
    if (paste.disabled) return;
    const files = new DataTransfer();
    const ext = language.selectedOptions[0]?.dataset.ext;
    const hasCode = paste.value.trim().length > 0;
    paste.setCustomValidity(paste.value && !hasCode ? '请输入代码。' : '');
    if (hasCode && ext) files.items.add(new File([paste.value], 'Main.' + ext, {type:'text/plain'}));
    file.files = files.files;
}
document.addEventListener('input', syncPracticeSource);
document.addEventListener('change', syncPracticeSource);

function practiceMessage(form, text) {
    const notice = form.querySelector('[data-xmu-submit-error]');
    notice.hidden = !text;
    notice.textContent = text;
    if (text) notice.scrollIntoView({block: 'nearest'});
}

// 原生确认框会读取第一个文件。先确认粘贴的代码已转换为源文件，再执行确认流程。
document.addEventListener('submit', event => {
    const form = event.target;
    const fieldset = form.querySelector('.xmu-practice-source[data-xmu-limit]');
    if (!fieldset) return;
    const files = Array.from(form.querySelector('#submit_problem_code').files);
    const limit = Number(fieldset.dataset.xmuLimit);
    let error = '';
    if (!files.length || files.some(file => !file.size)) {
        error = '请选择语言，并粘贴代码或上传非空源文件。';
    } else if (files.reduce((total, file) => total + file.size, 0) > limit * 1024) {
        error = '源代码超过 ' + limit + ' KiB，请缩小后再提交。';
    }
    practiceMessage(form, error);
    if (error) {
        event.preventDefault();
        event.stopPropagation();
    }
}, true);

// 在 body 上的 DOMjudge 确认框之后处理，尊重取消操作。赛时提交仍完全由原生表单处理。
document.addEventListener('submit', event => {
    const form = event.target;
    if (event.defaultPrevented || !form.querySelector('[data-xmu-submit-error]')) return;
    event.preventDefault();
    xmuPostSubmission(form, form.querySelector('button[type=submit]'), text => practiceMessage(form, text));
});

// Submissions 的题格与下方提交表共用同一批可见记录。局部刷新后再取当前表格。
document.addEventListener('click', event => {
    const cell = event.target.closest('#teamscoresummary [data-xmu-attempts]');
    if (!cell) return;
    const table = document.getElementById('xmu-submissions');
    if (!table) return;
    const rows = Array.from(table.tBodies[0].rows).filter(row => row.dataset.problem === cell.dataset.xmuAttempts);
    if (!rows.length) return;
    event.preventDefault();
    const detail = 'a[data-ajax-modal][href]';
    const only = rows.length === 1 && rows[0].querySelector(detail);
    if (only) {
        only.click();
        return;
    }

    const dialog = document.getElementById('xmu-attempt-list').content.firstElementChild.cloneNode(true);
    const list = table.cloneNode(false);
    list.removeAttribute('id');
    list.append(table.tHead.cloneNode(true));
    const body = list.createTBody();
    const problem = rows[0].querySelector('.probid a');
    dialog.querySelector('.modal-title').textContent = problem.textContent.trim() + '. ' + problem.dataset.problemName;
    const content = dialog.querySelector('.modal-body');
    content.classList.add('table-responsive');
    content.append(list);
    document.body.append(dialog);
    const modal = new bootstrap.Modal(dialog);
    for (const row of rows) {
        const copy = row.cloneNode(true);
        copy.removeAttribute('id');
        copy.addEventListener('click', click => {
            const link = click.target.closest(detail);
            if (!link) return;
            click.preventDefault();
            click.stopPropagation();
            // 先关列表，再交由原生行链接打开详情，避免两层弹窗叠在一起。
            dialog.addEventListener('hidden.bs.modal', () => {
                const original = document.getElementById(row.id)?.querySelector(detail);
                if (original?.href === link.href) original.click();
            }, {once:true});
            modal.hide();
        });
        body.append(copy);
    }
    dialog.addEventListener('hidden.bs.modal', () => {
        modal.dispose();
        dialog.remove();
        cell.focus({preventScroll:true});
    }, {once:true});
    modal.show();
});

// 题卡的答疑列表本身是弹窗。关闭后再让 DOMjudge 打开详情，避免两层弹窗抢占焦点。
document.addEventListener('click', event => {
    const link = event.target.closest('.modal.show .xmu-clarifications a[data-ajax-modal][href]');
    if (!link) return;
    const dialog = link.closest('.modal');
    event.preventDefault();
    event.stopPropagation();
    dialog.addEventListener('hidden.bs.modal', () => {
        // 原列表已从文档移除，临时挂回链接以触发 body 上的原生事件委托。
        link.hidden = true;
        document.body.append(link);
        link.click();
        link.remove();
    }, {once:true});
    bootstrap.Modal.getInstance(dialog).hide();
}, true);

function closeCompetitionMenu() {
    const menu = document.querySelector('.xmu-dj-header .navbar-collapse.show');
    const toggle = document.querySelector('.xmu-dj-header .navbar-toggler');
    if (!menu || !toggle?.offsetWidth) return;
    bootstrap.Collapse.getOrCreateInstance(menu, {toggle:false}).hide();
    return toggle;
}

document.addEventListener('keydown', event => {
    if (event.key !== 'Escape' || !(event.target instanceof Element)) return;
    // 原生选择器打开时，第一次 Escape 只收起选项，保留弹窗内已填的内容。
    const select = event.target.closest('.modal select');
    if (select && CSS.supports('selector(select:open)') && select.matches(':open')) {
        event.stopPropagation();
    } else if (event.target.closest('.xmu-dj-header')) {
        closeCompetitionMenu()?.focus();
    }
}, true);

document.addEventListener('show.bs.modal', event => {
    const jury = document.querySelector('.xjury-shell');
    if (!jury && !document.querySelector('.xmu-dj-header')) return;
    const dialog = event.target;
    if (jury) dialog.querySelector('.btn-close[aria-label="Close"]')?.setAttribute('aria-label', '关闭');
    const title = dialog.querySelector('.modal-title')?.textContent.trim();
    if (title && !dialog.hasAttribute('aria-labelledby') && !dialog.hasAttribute('aria-label')) {
        dialog.setAttribute('aria-label', title);
    }
    // DOMjudge 用 AJAX 打开弹窗，Bootstrap 无法自行识别触发链接。
    const trigger = document.activeElement?.closest('[data-ajax-modal]');
    closeCompetitionMenu();
    if (!trigger) return;
    dialog.addEventListener('hidden.bs.modal', () => {
        if (trigger.offsetWidth) trigger.focus();
        else document.querySelector('.xmu-dj-header .navbar-toggler')?.focus();
    }, {once:true});
});

document.addEventListener('shown.bs.modal', event => {
    if (event.target.querySelector('[data-problem-badge]')) {
        formatPublicLanguages(event.target.querySelector('.modal-body'));
    }
});

// 只在一屏放不下时缩短每页，页码、筛选及总页数仍由服务端计算。
function fitSubmissionPage() {
    const table = document.querySelector('.xmu-submission-records');
    if (!table) return;
    let timer, pending;
    const fit = async (resizing = false) => {
        const rows = table.tBodies[0].rows;
        const size = Number(table.dataset.rows);
        const pager = table.parentElement.querySelector('.xmu-pagination');
        // 沿用已能放下的分页大小，避免末页或较短的语言名称改变相邻页的分界。
        if (!resizing && rows.length === size && Math.max(document.body.scrollHeight, document.documentElement.scrollHeight) <= innerHeight) return;
        const height = table.tBodies[0].getBoundingClientRect().height / rows.length;
        const top = rows[0].getBoundingClientRect().top + window.scrollY + document.body.scrollTop;
        const room = innerHeight - top - (pager?.offsetHeight || 42) - 36;
        const capacity = Math.max(1, Math.min(10, Math.floor(room / height)));
        if (size === capacity || (!resizing && capacity > size) || (!pager && rows.length <= capacity)) return;

        // 窗口大小变化后，原先第一条记录仍在当前页。
        const first = (Number(table.dataset.page) - 1) * size;
        const url = new URL(location.href);
        if (capacity < 10) url.searchParams.set('rows', capacity);
        else url.searchParams.delete('rows');
        const page = Math.floor(first / capacity) + 1;
        if (page > 1) url.searchParams.set('page', page);
        else url.searchParams.delete('page');

        pending?.abort();
        const controller = pending = new AbortController();
        try {
            const response = await fetch(url, {signal: controller.signal});
            if (!response.ok || response.redirected) return;
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = doc.querySelector('.xmu-submission-records');
            if (!next || controller.signal.aborted) return;
            table.tBodies[0].replaceWith(next.tBodies[0]);
            table.dataset.rows = next.dataset.rows;
            table.dataset.page = next.dataset.page;
            pager?.remove();
            const nav = doc.querySelector('.xmu-pagination');
            if (nav) table.after(nav);
            history.replaceState(history.state, '', url);
        } catch {
            // 网络暂时不可用时原分页仍可使用。
        }
    };
    document.fonts.ready.then(() => fit());
    window.addEventListener('resize', () => {
        pending?.abort();
        clearTimeout(timer);
        timer = setTimeout(() => fit(true), 220);
    });
}
document.addEventListener('DOMContentLoaded', fitSubmissionPage);
