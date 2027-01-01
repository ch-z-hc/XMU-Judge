// 浏览器可直接恢复整页快照，跳过服务器。只记录登录状态的变化，不保存账号或会话信息。
let xmuPageState;
// 赛内导航只在登录后显示，没有赛外的账号菜单。离开和恢复时必须识别同一批页面。
const xmuSessionPage = '.xmu-dj-header, .xmu-navigation .xmu-account, #loginform';
// 赛外页面不启用赛内转场。返回列表或场次题单时，在旧页面退出前取消快照。
window.addEventListener('pageswap', event => {
    if (!event.viewTransition || !event.activation?.entry?.url) return;
    const back = document.querySelector('a[data-xmu-contest-back]');
    if (!back) return;
    const target = new URL(event.activation.entry.url);
    if (target.origin === back.origin && (target.pathname === back.pathname || target.pathname.startsWith(back.pathname + '/'))) {
        event.viewTransition.skipTransition();
    }
});
window.addEventListener('pageshow', event => {
    const page = document.querySelector(xmuSessionPage);
    if (!page) return;
    const key = 'xmu.loginState';
    const state = page.matches('.xmu-dj-header') || page.querySelector('a[href*="/logout"]') ? 'in:' : 'out:';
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
    if (event.persisted && document.querySelector(xmuSessionPage)) {
        document.body.style.visibility = 'hidden';
    }
});

// 选手和评委沿用 DOMjudge 的答疑预览入口。粘贴、清空和插入常用回复也要更新预览。
if (window.setupPreviewClarification) {
    window.previewClarification = input => input.trigger('input');
    window.setupPreviewClarification = (input, preview, initial) => {
        const placeholder = preview.text();
        const chinese = document.documentElement.lang === 'zh-CN';
        const updating = () => preview.attr('aria-busy', 'true').text(chinese ? '正在更新预览…' : 'Updating preview…');
        let timer, request, composing = false;
        function refresh() {
            const message = input.val();
            if (!message?.trim()) return;
            function unavailable() {
                if (input.val() !== message) return;
                preview.text(chinese ? '预览暂不可用' : 'Preview unavailable');
            }
            request = $.ajax({
                url: window.markdownPreviewUrl, method: 'POST', data: {message}, dataType: 'json', timeout: 10000
            }).done(data => {
                if (input.val() !== message) return;
                if (typeof data?.html === 'string') preview.html(data.html);
                else unavailable();
            }).fail((_, status) => {
                if (status !== 'abort') unavailable();
            }).always(() => preview.removeAttr('aria-busy'));
        }
        input.on('input compositionstart compositionend', event => {
            clearTimeout(timer);
            request?.abort();
            if (event.type === 'compositionstart') composing = true;
            if (event.type === 'compositionend') composing = false;
            // 已经渲染的上一条消息也会过期，不能在新请求阻塞时继续显示。
            if (!input.val().trim()) {
                preview.removeAttr('aria-busy').text(placeholder);
                return;
            }
            updating();
            if (composing || event.originalEvent?.isComposing) return;
            timer = setTimeout(refresh, 250);
        });
        if (initial && input.val()?.trim()) {
            updating();
            refresh();
        }
    };
}

// DOMjudge 会替换整张榜单。保留表格内的阅读位置和正在操作的筛选器，仍执行原有的进度条、表头等回调。
function xmuKeepBoardState(target) {
    const board = () => target.querySelector('.desktop-scoreboard')?.closest('.table-responsive-xl');
    const before = target.dataset.ajaxRefreshBefore;
    const after = target.dataset.ajaxRefreshAfter;
    let position, filter, focus, expanded;
    target.dataset.ajaxRefreshBefore = 'xmuSaveBoardState';
    target.dataset.ajaxRefreshAfter = 'xmuRestoreBoardState';
    window.xmuSaveBoardState = () => {
        window[before]?.();
        const box = board();
        position = box && [box.scrollLeft, box.scrollTop];
        focus = target.contains(document.activeElement) ? document.activeElement : null;
        expanded = Array.from(target.querySelectorAll('.xmu-grid .xmu-attempts.show'), detail => detail.id);
        filter = target.querySelector('#filter-toggle.show')?.closest('.dropdown');
        filter?.remove();
    };
    window.xmuRestoreBoardState = () => {
        window[after]?.();
        xmuBadgeContrast(target);
        if (position) board()?.scrollTo(...position);
        const toggle = target.querySelector('#filter-toggle');
        if (filter && toggle) {
            toggle.closest('.dropdown').replaceWith(filter);
            bootstrap.Dropdown.getInstance(filter.querySelector('#filter-toggle'))?.update();
        } else if (filter) {
            bootstrap.Dropdown.getInstance(filter.querySelector('#filter-toggle'))?.dispose();
        }
        // 只还原展开的题号，提交次数和判题状态取自刚刷新的榜单。
        for (const id of expanded) {
            const detail = document.getElementById(id);
            if (!detail) continue;
            detail.classList.add('show');
            detail.previousElementSibling.setAttribute('aria-expanded', 'true');
        }
        if (focus && document.activeElement === document.body) {
            const key = ['id', 'aria-controls', 'data-xmu-attempts', 'href'].find(attr => focus.hasAttribute(attr));
            const scope = focus.closest('.mobile-scoreboard') ? '.mobile-scoreboard ' : '';
            const next = focus.isConnected ? focus : key &&
                target.querySelector(scope + '[' + key + '="' + CSS.escape(focus.getAttribute(key)) + '"]');
            next?.focus({preventScroll: true});
        }
        filter = focus = null;
    };
}

// DOMjudge 只在轮询成功时安排下一次刷新。请求中断后沿用原计时器和局部更新，避免重复绑定滚动事件。
function xmuWatchContestRefresh(url, seconds) {
    const target = document.querySelector('[data-ajax-refresh-target]');
    const jury = document.querySelector('.xjury-page');
    if (!target || (!jury && !document.querySelector('.xmu-dj-header'))) return;
    if (target.querySelector('.desktop-scoreboard')) xmuKeepBoardState(target);
    const delay = seconds * 1000;
    const indicator = $('.loading-indicator');
    const toggle = $('#refresh-navitem');
    function resume() {
        if (!refreshEnabled) return;
        const timer = refreshHandler;
        indicator.addClass('ajax-loader');
        $.ajax({url, cache: false}).done((html, status, xhr) => {
            indicator.removeClass('ajax-loader');
            if (!refreshEnabled || timer !== refreshHandler) return;
            processAjaxResponse(xhr, html);
            refreshHandler = setTimeout(resume, delay);
        });
    }
    $.ajaxPrefilter((options, original, request) => {
        if (options.type !== 'GET' || original.url !== url || original.cache !== false) return;
        if (indicator.length && !indicator.hasClass('ajax-loader')) return;
        // 停刷时取消尚未返回的请求，防止原生成功回调再次安排定时器。
        if (!refreshEnabled) {
            indicator.removeClass('ajax-loader');
            request.abort();
            return;
        }
        const cancel = () => request.abort();
        toggle.one('click', cancel);
        request.always(() => toggle.off('click', cancel));
        const timer = refreshHandler;
        options.timeout = 45000;
        request.fail((xhr, reason) => {
            indicator.removeClass('ajax-loader');
            if (!refreshEnabled || timer !== refreshHandler || xhr.getResponseHeader('X-Login-Page')) return;
            if ((xhr.status === 0 && (reason === 'error' || reason === 'timeout')) || xhr.status >= 500) {
                refreshHandler = setTimeout(resume, delay);
            }
        });
    });
}

// 旧训练赛只在题号与原默认色都匹配时换用新色阶，不改办赛表单和导出数据。
const xmuLegacyBalloons = {
    'A:#e85d57': 'red-11', 'B:#3589dc': 'blue-11', 'C:#e8b72f': 'amber-9',
    'D:#43b988': 'green-11', 'E:#9464cc': 'violet-11', 'F:#ed872f': 'orange-8',
    'G:#44bbcf': 'cyan-8', 'H:#e270a0': 'pink-11', 'I:#7ca737': 'lime-8', 'J:#4258a6': 'indigo-10',
};

// 气球也可以使用自选颜色。按最终背景的相对亮度选择题号文字。
function xmuBadgeContrast(root) {
    if (document.documentElement.hasAttribute('data-xmu-contest')) return;
    for (const badge of root.querySelectorAll('.problem-badge[style]')) {
        const text = badge.firstElementChild;
        if (!text || text.style.color === 'silver') continue;
        const hex = badge.getAttribute('style').match(/background-color:\s*(#[a-f\d]{6})\b/i)?.[1];
        const swatch = hex && xmuLegacyBalloons[text.textContent.trim() + ':' + hex.toLowerCase()];
        if (swatch) badge.style.backgroundColor = 'var(--' + swatch + ')';
        const rgb = getComputedStyle(badge).backgroundColor.match(/^rgb\((\d+), (\d+), (\d+)\)$/);
        if (!rgb) continue;
        const [r, g, b] = rgb.slice(1).map(value => {
            const v = value / 255;
            return v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4;
        });
        const luminance = .2126 * r + .7152 * g + .0722 * b;
        text.style.color = luminance > .25 ? 'var(--slate-12)' : luminance > .183 ? 'var(--black-a12)' : 'var(--xmu-white)';
    }
}
document.addEventListener('DOMContentLoaded', () => xmuBadgeContrast(document));
document.addEventListener('show.bs.modal', event => xmuBadgeContrast(event.target));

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
        if (copyBtn._copyLabel) copyBtn.querySelector('span').textContent = copyBtn._copyLabel;
    }
});

document.addEventListener('click', async event => {
    const button = event.target.closest('[data-copy-source], button[data-xmu-copy-target]');
    if (!button) return;
    const content = button.dataset.xmuCopyTarget
        ? document.getElementById(button.dataset.xmuCopyTarget)
        : button.closest('.xmu-source').querySelector('pre:not([hidden]) code');
    if (!content) return;
    const label = button.querySelector('span');
    button._copyLabel ??= label.textContent;
    return copyXmuText(button, content, label);
});

async function copyXmuText(button, content, label) {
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
    if (content.textContent !== text) return;
    clearTimeout(button._copyTimer);
    button.classList.toggle('is-copied', copied);
    label.textContent = copied ? '已复制' : '已选中，请复制';
    button._copyTimer = window.setTimeout(() => {
        button.classList.remove('is-copied');
        label.textContent = button._copyLabel;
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
        // 较远的阶段切换时间可能超出单次 setTimeout 的上限。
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
function xmuResetSubmission(send) {
    send.disabled = false;
    delete send.dataset.xmuSending;
    send.classList.remove('loading');
}

// 等待回执期间仍可编辑。收到回执后，只有新草稿才能再次发送。
function xmuSubmissionEdited(send) {
    if (!send?.dataset.xmuSending) return;
    if (send.dataset.xmuSending === 'accepted') xmuResetSubmission(send);
    else send.dataset.xmuSending = 'edited';
}

// 服务器确认入队后才离开当前页面。网络错误时不自动重试，避免重复提交。
async function xmuPostSubmission(form, send, message) {
    if (send.disabled) return;
    message('');
    send.disabled = true;
    send.dataset.xmuSending = 'pending';
    send.classList.add('loading');
    const result = form.querySelector('[data-xmu-submit-result]');
    result.hidden = true;
    // DOMjudge 关闭补题弹窗时会移除整个表单。关闭后仍在题单或题面显示本次请求的进度和结果。
    const modal = form.closest('.modal');
    let waiting;
    function showOnPage() {
        waiting = document.createElement('div');
        waiting.className = 'mx-3';
        waiting.tabIndex = -1;
        const text = document.createElement('div');
        text.className = 'alert alert-info mt-2 mb-0';
        text.dataset.xmuSubmitWaiting = '';
        text.setAttribute('role', 'status');
        text.textContent = '正在等待提交回执…';
        waiting.append(text);
        document.querySelector('.xmu-dj-header').after(waiting);
        // 等弹窗关闭并还原页面滚动后再定位，矮屏上原来的提交按钮可能在下一屏。
        modal.addEventListener('hidden.bs.modal', () => {
            if (document.querySelector('.modal.show')) return;
            waiting.focus({preventScroll: true});
            waiting.scrollIntoView({block: 'center'});
        }, {once: true});
    }
    modal?.addEventListener('hide.bs.modal', showOnPage, {once: true});
    const timeout = new AbortController();
    const timer = setTimeout(() => timeout.abort(), 45000);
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
            // 保留详情入口，覆盖用户中止跳转、等待时改稿和关闭弹窗的情况。
            result.querySelector('a').href = detailUrl;
            result.hidden = false;
            if (send.dataset.xmuSending !== 'pending' || !form.isConnected ||
                form.closest('.modal:not(.show)')) return;
            send.dataset.xmuSending = 'accepted';
            send.classList.remove('loading');
            location.assign(detailUrl);
        } else {
            message(data.error || '提交未成功，请检查登录状态和提交设置。');
        }
    } catch {
        message('未能确认提交结果。请在新标签页查看提交记录，确认后再重试。');
    } finally {
        clearTimeout(timer);
        modal?.removeEventListener('hide.bs.modal', showOnPage);
        if (waiting) {
            const notice = result.hidden ? form.querySelector('[data-xmu-submit-error]') : result;
            waiting.replaceChildren(notice);
        }
        if (send.dataset.xmuSending !== 'accepted') xmuResetSubmission(send);
    }
}

window.addEventListener('pageshow', event => {
    if (!event.persisted) return;
    for (const send of document.querySelectorAll('[data-xmu-sending]')) {
        xmuResetSubmission(send);
    }
});

// DOMjudge 从同一个文件控件读取源码并生成提交确认。切换到粘贴时暂存原文件。
const practiceDrafts = new WeakMap();
function syncPracticeSource(event) {
    const input = event.target;
    const form = input.form;
    const paste = form?.querySelector('[data-xmu-paste]');
    if (!paste) return;
    xmuSubmissionEdited(form.querySelector('button[type=submit]'));
    if (form.querySelector('[data-xmu-submit-error]:not([hidden])')) practiceMessage(form, '');
    if (event.type === 'input' && input !== paste) return;
    if (event.type === 'change' && !input.matches('#submit_problem_language, .xmu-source-methods input')) return;
    const file = form.querySelector('#submit_problem_code');
    const language = form.querySelector('#submit_problem_language');
    if (input.name === 'source_mode') {
        const editing = input.value === 'paste';
        const entry = form.querySelector('#submit_problem_entry_point');
        const previous = editing ? file : paste;
        const next = editing ? paste : file;
        practiceDrafts.set(previous, {
            files: editing ? file.files : null, language: language.value,
            entry: entry.value, detected: entry.dataset.detected ?? ''
        });
        const saved = practiceDrafts.get(next);
        form.querySelector('#xmu-upload').hidden = editing;
        paste.hidden = paste.disabled = !editing;
        file.required = !editing;
        if (!editing && saved) file.files = saved.files;
        // 粘贴用 Main 文件，不能沿用上传文件的入口。切回时恢复各自手填的值。
        entry.value = '';
        if (saved) language.value = saved.language;
        language.dispatchEvent(new Event('change', { bubbles: true }));
        if (saved) {
            entry.value = saved.entry;
            entry.dataset.detected = saved.detected;
        }
        return;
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
