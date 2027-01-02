function initContestForm(editor) {
    if (!editor || editor.dataset.xmuInit === '1') return;
    editor.dataset.xmuInit = '1';
    const start = editor.querySelector('#contest_starttimeString');
    const date = editor.querySelector('#contest-date');
    const time = editor.querySelector('#contest-time');
    const toggle = editor.querySelector('.contest-date button');
    const calendar = editor.querySelector('#contest-calendar');
    const days = editor.querySelector('#contest-days');
    if (!start || !date || !time || !toggle || !calendar || !days) return;
    const [previous, next] = calendar.querySelectorAll('button');

    // 日期只做日历运算，提交的时分始终为北京时间。
    const iso = day => day.toISOString().slice(0, 10);
    const parse = value => new Date(value + 'T00:00:00Z');
    const today = () => iso(new Date(Date.now() + 8 * 3600000));
    const formatDate = value => value.replace(/^(\d{4})(\d{2})(\d{2})$/, '$1-$2-$3');
    const formatTime = value => value.replace(/^(\d{1,2}):?(\d{2})$/, (_, h, m) => h.padStart(2, '0') + ':' + m);

    function sync() {
        const d = formatDate(date.value);
        const t = formatTime(time.value);
        const day = parse(d);
        const validDate = !isNaN(day) && iso(day) === d && day.getUTCFullYear() <= 2100;
        const validTime = /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(t);
        date.setCustomValidity(day.getUTCFullYear() > 2100 ? '开赛日期不能晚于 2100 年。'
            : d && !validDate ? '请按 YYYY-MM-DD 格式填写日期。' : '');
        time.setCustomValidity(t && !validTime ? '请填写 00:00 至 23:59 之间的时间。' : '');
        start.value = validDate && validTime ? d + 'T' + t : '';
    }

    function close() {
        calendar.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
    }

    function show(day, focus = true) {
        if (day.getUTCFullYear() < 0 || day.getUTCFullYear() > 2100) return;
        const current = today();
        const cursor = new Date(day);
        cursor.setUTCDate(1);
        const month = cursor.getUTCMonth();
        calendar.querySelector('strong').textContent = cursor.getUTCFullYear() + ' 年 ' + (month + 1) + ' 月';
        days.replaceChildren();
        for (; cursor.getUTCMonth() === month; cursor.setUTCDate(cursor.getUTCDate() + 1)) {
            const value = iso(cursor);
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = cursor.getUTCDate();
            button.dataset.date = value;
            button.setAttribute('aria-label', value);
            button.setAttribute('aria-pressed', String(value === date.value));
            if (value === current) button.setAttribute('aria-current', 'date');
            if (cursor.getUTCDate() === 1) button.style.gridColumnStart = (cursor.getUTCDay() + 6) % 7 + 1;
            button.tabIndex = cursor.getUTCDate() === day.getUTCDate() ? 0 : -1;
            days.append(button);
        }
        calendar.hidden = false;
        toggle.setAttribute('aria-expanded', 'true');
        if (focus) days.querySelector('[tabindex="0"]').focus();
    }

    function stepMonth(delta, focus) {
        // 换月时保留当前日，目标月份较短时落在月末。
        const day = parse(days.querySelector('[tabindex="0"]').dataset.date);
        const current = day.getUTCDate();
        day.setUTCMonth(day.getUTCMonth() + delta + 1, 0);
        day.setUTCDate(Math.min(current, day.getUTCDate()));
        show(day, focus);
    }

    toggle.addEventListener('click', () => {
        if (!calendar.hidden) return close();
        show(parse(date.validity.valid ? formatDate(date.value) : today()));
    });
    previous.addEventListener('click', () => stepMonth(-1, false));
    next.addEventListener('click', () => stepMonth(1, false));
    days.addEventListener('click', event => {
        if (!event.target.dataset.date) return;
        date.value = event.target.dataset.date;
        sync();
        start.dispatchEvent(new Event('change', {bubbles: true}));
        close();
        time.focus();
        time.select();
    });
    editor.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !calendar.hidden) {
            event.stopPropagation();
            event.preventDefault();
            close();
            toggle.focus();
            return;
        }
        if (!event.target.dataset.date) return;
        const step = {ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7}[event.key];
        if (!step && !['PageUp', 'PageDown'].includes(event.key)) return;
        event.preventDefault();
        if (!step) return stepMonth(event.key === 'PageUp' ? -1 : 1, true);
        const day = parse(event.target.dataset.date);
        day.setUTCDate(day.getUTCDate() + step);
        show(day);
    }, true);

    [date.value, time.value = ''] = start.value.split('T');
    if (start.labels && start.labels[0]) start.labels[0].htmlFor = date.id;
    start.type = 'hidden';
    date.parentElement.hidden = time.hidden = false;
    date.required = time.required = true;
    for (const input of [date, time]) {
        input.addEventListener('input', sync);
        input.addEventListener('change', () => {
            input.value = input === date ? formatDate(input.value) : formatTime(input.value);
            sync();
        });
        input.addEventListener('focus', close);
    }
    editor.addEventListener('click', event => {
        if (!calendar.hidden && !calendar.contains(event.target) && !toggle.contains(event.target)) close();
    });
    if (start.form) start.form.addEventListener('submit', sync);
    sync();

    initDraftActions(editor, start.form);
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('#search_problems').forEach(initProblemOrder);
    document.querySelectorAll('.xmu-contest-form-inline').forEach(initContestForm);
});

function initDraftActions(editor, form) {
    const get = id => editor.querySelector('#' + id);
    const saved = !!form.elements.namedItem('draft_version');
    const snapshot = () => JSON.stringify([...new FormData(form)]);
    const initial = snapshot();
    const dirty = () => editor.dataset.unsaved === '1' || initial !== snapshot();
    const submit = get('submit_button');
    const publish = get('review-publish');
    const recheck = get('recheck-draft');
    const schedule = get('draft-schedule');
    const toggle = get('toggle-schedule');
    const picker = editor.querySelector('.xmu-problem-picker');
    const list = picker.querySelector('ol');
    const order = get('toggle-order');
    const filter = get('draft-filter');
    const only = get('xmu-only-problem');
    const conflict = editor.dataset.conflict === '1';
    let posting = false;
    let showTodo = !!filter && list.children.length > 4 && !location.hash;
    let sorting = !saved;

    function expand(open) {
        schedule.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        toggle.textContent = open ? '收起赛程' : '编辑赛程';
    }
    if (toggle) {
        toggle.hidden = false;
        expand(dirty() || conflict);
        toggle.onclick = () => expand(schedule.hidden);
        form.addEventListener('invalid', () => expand(true), true);
    }

    // 题号、题序和状态来自同一行。筛选只改变显示，不会改变表单里的题单。
    function update() {
        const changed = dirty();
        const checking = saved && !changed;
        if (submit) submit.hidden = checking;
        if (publish) publish.hidden = !checking;
        if (recheck) recheck.hidden = !checking;
        if (only) {
            for (const row of list.children) row.hidden = !only.checked;
            picker.classList.toggle('single', true);
        }
        if (order) {
            order.hidden = !list.children.length;
            order.setAttribute('aria-pressed', String(sorting));
            order.textContent = sorting ? '完成调整' : '调整题序';
            picker.classList.toggle('sorting', sorting);
        }
        picker.classList.toggle('has-items', only ? only.checked && list.children.length > 0 : !!list.children.length);
        picker.classList.toggle('changed', changed);
        get('draft-dirty').hidden = !changed || !saved || conflict;
        if (get('draft-check-summary')) get('draft-check-summary').hidden = !checking;
        if (filter) {
            filter.hidden = sorting || !checking;
            for (const button of filter.querySelectorAll('button')) {
                button.setAttribute('aria-pressed', String((button.dataset.filter === 'todo') === showTodo));
            }
            for (const row of list.children) {
                row.hidden = !filter.hidden && showTodo && row.dataset.state === 'passed';
            }
        }
        const locate = editor.querySelector('[data-locate]');
        if (locate) locate.hidden = list.querySelectorAll('li:not([hidden])').length < 4;
    }
    if (order) order.onclick = () => {
        sorting = !sorting;
        update();
    };
    if (filter) filter.onclick = event => {
        const button = event.target.closest('[data-filter]');
        if (!button) return;
        showTodo = button.dataset.filter === 'todo';
        update();
    };
    form.addEventListener('change', update);
    form.addEventListener('input', event => {
        if (event.target.id !== 'xmu-pick-query') update();
    });
    update();

    function locate() {
        if (!/^#problem-\d+$/.test(location.hash)) return;
        const row = get(location.hash.slice(1));
        if (!row) return;
        if (row.hidden && !only) {
            showTodo = false;
            update();
        }
        const messages = document.getElementById('draft-messages');
        if (messages?.childElementCount && !messages.closest('li')) {
            messages.setAttribute('role', 'cell');
            row.append(messages);
        }
        row.focus({preventScroll: true});
        row.scrollIntoView({block: 'center'});
    }
    window.addEventListener('hashchange', locate);
    editor.querySelector('[data-locate]')?.addEventListener('click', event => {
        if (event.currentTarget.hash === location.hash) locate();
    });
    window.addEventListener('pageshow', () => {
        posting = false;
        update();
        locate();
    });

    // 无论从题单、检查项、导航还是后退离开，都保留用户选择取消的机会。
    window.addEventListener('beforeunload', event => {
        if (!posting && dirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    for (const target of editor.querySelectorAll('form:not([method=dialog])')) {
        target.addEventListener('submit', event => {
            if (posting) return event.preventDefault();
            if (!event.defaultPrevented) posting = true;
        });
    }
    for (const btn of editor.querySelectorAll('[data-dismiss]')) {
        btn.onclick = () => btn.closest('dialog').close();
    }
    if (!saved || conflict) return;

    const next = get('continue-draft');
    const after = get('save-and-open');
    editor.addEventListener('click', event => {
        const link = event.target.closest('a[data-next]');
        if (!link || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || !dirty()) return;
        event.preventDefault();
        after.value = link.dataset.next;
        next.returnValue = '';
        next.showModal();
    });
    next.onclose = () => {
        if (next.returnValue === 'save') form.requestSubmit(after);
    };
    const remove = get('delete-draft');
    remove.hidden = false;
    remove.onclick = () => {
        editor.querySelector('[data-dirty-warning]').hidden = !dirty();
        get('discard-draft').showModal();
    };
    if (publish) {
        const confirmation = get('publish-draft');
        const risk = confirmation.querySelector('[name=reviewed]');
        const confirm = confirmation.querySelector('[name=is_public]');
        if (risk) risk.onchange = () => { confirm.disabled = !risk.checked; };
        publish.onclick = () => {
            if (dirty()) return update();
            if (risk) {
                risk.checked = false;
                confirm.disabled = true;
            }
            confirmation.showModal();
        };
    }
    list.addEventListener('click', event => {
        const btn = event.target.closest('[data-help]');
        if (!btn) return;
        const row = btn.closest('li');
        const help = get('jury-handoff');
        help.querySelector('[data-problem]').textContent = row.querySelector('.xmu-slot-name').innerText.replace(/\s+/g, ' ');
        help.querySelector('[data-verdict]').textContent = row.querySelector('.xmu-slot-state').innerText;
        help.querySelector('h2').textContent = btn.textContent;
        for (const note of help.querySelectorAll('[data-handoff]')) note.hidden = note.dataset.handoff !== btn.dataset.help;
        help.showModal();
    });
}

// 原生多选框按选项的 DOM 顺序提交，调整位置时同步移动选项。
function initProblemOrder(select) {
    const picker = select.closest('.xmu-problem-picker');
    const count = select.form.querySelector('.xmu-picked-count');
    const field = picker.querySelector('.xmu-pick-search');
    const search = picker.querySelector('[role=combobox]');
    const results = picker.querySelector('[role=listbox]');
    const empty = picker.querySelector('[role=status]');
    const list = picker.querySelector('ol');
    const template = picker.querySelector('template');
    const slots = new Map(Array.from(list.children, row => [row.dataset.value, row]));
    const options = Array.from(select.options, item => ({item, text: ('#' + item.value + ' ' + item.value + ' ' + item.text).toLowerCase()}));
    const indexed = new Map(options.map(({item}) => [item.value, item]));
    const saved = select.form.elements.namedItem('saved_problems')?.value.split(',').filter(Boolean) ?? [];
    const batch = 40;
    let matches = [], first = 0, active = -1, handlers;

    function close() {
        handlers?.abort();
        handlers = null;
        results.hidden = empty.hidden = true;
        search.setAttribute('aria-expanded', 'false');
        search.removeAttribute('aria-activedescendant');
        active = -1;
    }

    function rows(from, to) {
        return matches.slice(from, to).map(({item}, offset) => {
            const row = document.createElement('div');
            row.id = 'xmu-pick-' + item.value;
            row.dataset.value = item.value;
            row.setAttribute('role', 'option');
            row.setAttribute('aria-posinset', String(from + offset + 1));
            row.setAttribute('aria-setsize', String(matches.length));
            row.textContent = item.text;
            return row;
        });
    }

    // first 和 active 都是完整匹配集中的位置。向前补一批时保持当前可见题目不动。
    function ensureRow(index) {
        const end = first + results.childElementCount;
        if (index === end) {
            results.append(...rows(end, end + batch));
        } else if (index === first - 1) {
            const start = Math.max(0, first - batch);
            const below = results.scrollHeight - results.scrollTop;
            results.prepend(...rows(start, first));
            results.scrollTop = results.scrollHeight - below;
            first = start;
        } else if (index < first || index >= end) {
            // 方向键从首项跳到末项或反向跳转时，跳过中间未浏览的批次。
            first = index === 0 ? 0 : Math.max(0, matches.length - batch);
            results.replaceChildren(...rows(first, first + batch));
        }
    }

    function showMatches() {
        close();
        const query = search.value.toLowerCase().trim();
        matches = options.filter(({item, text}) => !item.selected && text.includes(query));
        first = 0;
        results.replaceChildren(...rows(0, batch));
        results.scrollTop = 0;
        results.hidden = !matches.length;
        empty.hidden = !!matches.length;

        search.setAttribute('aria-expanded', String(!!matches.length));
        handlers = new AbortController();
        xmuPositionPicker(search, matches.length ? results : empty, close, handlers.signal);
    }

    // 与 XmuContestDraft::defaults 一致。追加时顺延 Q1、Q2 等手工题号，换序时恢复按位置编号。
    function nextLabel(previous) {
        const part = previous.match(/[0-9]+$|[A-Za-z]+$/)?.[0];
        if (!previous) return 'A';
        if (!part) return previous + '1';
        const prefix = previous.slice(0, -part.length);
        if (/^\d/.test(part)) return prefix + String(BigInt(part) + 1n).padStart(part.length, '0');
        let ending = '';
        for (let i = part.length - 1; i >= 0; --i) {
            if (part[i] !== 'Z' && part[i] !== 'z') {
                return prefix + part.slice(0, i) + String.fromCharCode(part.charCodeAt(i) + 1) + ending;
            }
            ending = (part[i] === 'Z' ? 'A' : 'a') + ending;
        }
        return prefix + ending[0] + ending;
    }

    let animateOrder = false;
    function render() {
        const mutate = () => {
            const selected = Array.from(select.selectedOptions);
            const append = saved.length && saved.every((id, i) => selected[i]?.value === id);
            let label = '';
            list.replaceChildren(...selected.map((item, index) => {
                const row = slots.get(item.value) || template.content.firstElementChild.cloneNode(true);
                row.dataset.value = item.value;
                label = append && item.dataset.label ? item.dataset.label : nextLabel(label);
                row.dataset.label = label;
                row.querySelector('[data-letter]').textContent = label;
                if (row.dataset.state === 'new') {
                    row.querySelector('[data-title]').textContent = item.dataset.name || item.text;
                }
                for (const button of row.querySelectorAll('button[data-dir]')) {
                    button.setAttribute('aria-label', button.title + ' ' + label + ' 题');
                    button.disabled = (button.dataset.dir === '-1' && index === 0) ||
                        (button.dataset.dir === '1' && index === selected.length - 1);
                }
                return row;
            }));
            field.hidden = selected.length === options.length;
            if (count) count.textContent = selected.length ? '（' + selected.length + '）' : '';
        };
        if (animateOrder && window.xmuMotion?.flipList) {
            animateOrder = false;
            window.xmuMotion.flipList(list, ':scope > li', row => row.dataset.value, mutate, {duration: 220});
        } else {
            animateOrder = false;
            mutate();
        }
    }

    function add(row) {
        const item = indexed.get(row.dataset.value);
        if (item.selected) return;
        item.selected = true;
        select.append(item);
        search.value = '';
        search.focus();
        close();
        select.dispatchEvent(new Event('change', {bubbles: true}));
        if (field.hidden) list.lastElementChild.focus();
    }

    function open() {
        // 首次点击会先触发 focus。Esc 收起后，仍可在不失焦的情况下点击展开。
        if (results.hidden && empty.hidden) showMatches();
    }

    search.addEventListener('input', showMatches);
    search.addEventListener('focus', open);
    search.addEventListener('click', open);
    search.addEventListener('blur', close);
    results.addEventListener('scroll', () => {
        if (results.hidden) return;
        const end = first + results.childElementCount;
        if (first && results.scrollTop < results.clientHeight) ensureRow(first - 1);
        else if (end < matches.length && results.scrollHeight - results.scrollTop < 2 * results.clientHeight) ensureRow(end);
    });
    results.addEventListener('mousedown', event => event.preventDefault());
    results.addEventListener('click', event => {
        const row = event.target.closest('[role=option]');
        if (row) add(row);
    });
    search.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'Escape') return close();
        if (event.key === 'Enter') {
            event.preventDefault();
            if (!results.hidden && (active >= 0 || matches.length === 1)) {
                add(results.children[Math.max(active, 0) - first]);
            }
            return;
        }
        if (!['ArrowUp', 'ArrowDown'].includes(event.key)) return;
        event.preventDefault();
        open();
        if (!matches.length) return;
        results.children[active - first]?.removeAttribute('aria-selected');
        const step = event.key === 'ArrowDown' ? 1 : -1;
        active = active < 0 ? (step > 0 ? 0 : matches.length - 1) : (active + step + matches.length) % matches.length;
        ensureRow(active);
        const row = results.children[active - first];
        row.setAttribute('aria-selected', 'true');
        search.setAttribute('aria-activedescendant', row.id);
        row.scrollIntoView({block: 'nearest'});
    });

    list.addEventListener('click', event => {
        const button = event.target.closest('button[data-dir]');
        if (!button || button.disabled) return;
        const row = button.closest('li');
        const item = indexed.get(row.dataset.value);
        const index = Array.from(list.children).indexOf(row);
        const step = Number(button.dataset.dir);
        if (step) {
            const neighbor = select.selectedOptions[index + step];
            if (step < 0) neighbor.before(item);
            else neighbor.after(item);
        } else {
            if (Number(row.dataset.trials) && !confirm('移除此题也会移除本场的 ' + row.dataset.trials + ' 份验题提交。保留题库题目和私人验题草稿。确认移除？')) return;
            item.selected = false;
        }
        animateOrder = true;
        select.dispatchEvent(new Event('change', {bubbles: true}));
        const target = list.children[index + step] || list.lastElementChild;
        if (!target) return search.focus();
        const next = target.querySelector('button[data-dir="' + step + '"]');
        (next.disabled ? target.querySelector('button[data-dir]:not(:disabled)') : next).focus();
    });

    select.addEventListener('change', render);
    window.addEventListener('pageshow', render);
    if (select.labels.length) select.labels[0].htmlFor = search.id;
    select.hidden = true;
    picker.hidden = false;
    render();
}
