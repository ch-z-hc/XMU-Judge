function initContestForm(editor) {
    if (!editor || editor.dataset.xmuInit === '1') return;
    editor.dataset.xmuInit = '1';
    const opener = document.activeElement;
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
    const monthTitle = new Intl.DateTimeFormat('zh-CN', { year: 'numeric', month: 'long', timeZone: 'UTC' });
    const formatDate = value => value.replace(/^(\d{4})(\d{2})(\d{2})$/, '$1-$2-$3');
    const formatTime = value => value.replace(/^(\d{1,2}):?(\d{2})$/, (_, h, m) => h.padStart(2, '0') + ':' + m);

    function sync() {
        const d = formatDate(date.value);
        const t = formatTime(time.value);
        const day = parse(d);
        const validDate = !isNaN(day) && iso(day) === d;
        const validTime = /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(t);
        date.setCustomValidity(d && !validDate ? '请按 YYYY-MM-DD 格式填写日期。' : '');
        time.setCustomValidity(t && !validTime ? '请填写 00:00 至 23:59 之间的时间。' : '');
        start.value = validDate && validTime ? d + 'T' + t : '';
    }

    function close() {
        calendar.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
    }

    function show(day, focus = true) {
        const current = today();
        const cursor = new Date(day);
        cursor.setUTCDate(1);
        const month = cursor.getUTCMonth();
        calendar.querySelector('strong').textContent = monthTitle.format(cursor);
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
        const day = parse(days.firstElementChild.dataset.date);
        day.setUTCMonth(day.getUTCMonth() + delta);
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
    if (editor.classList.contains('modal')) {
        editor.addEventListener('hidden.bs.modal', () => opener?.focus?.({preventScroll: true}), {once: true});
    }
    sync();
}

document.addEventListener('show.bs.modal', event => {
    if (event.target.matches('.xmu-contest-form')) initContestForm(event.target);
});

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.xmu-contest-form-inline').forEach(initContestForm);
    document.querySelectorAll('#search_problems').forEach(initProblemOrder);
});

const contestEditor = document.querySelector('.xmu-contest-form.contest-direct');
if (contestEditor) {
    const back = contestEditor.querySelector('.contest-actions a').href;
    contestEditor.addEventListener('hidden.bs.modal', () => location.replace(back), {once: true});
    contestEditor.classList.remove('contest-direct');
    new bootstrap.Modal(contestEditor).show();
}

// 原生多选框按选项的 DOM 顺序提交，调整位置时同步移动选项。
function initProblemOrder(select) {
    const picker = select.parentNode.querySelector('.xmu-problem-picker');
    const count = select.parentNode.querySelector('.xmu-picked-count');
    const field = picker.querySelector('.xmu-pick-search');
    const search = picker.querySelector('[role=combobox]');
    const results = picker.querySelector('[role=listbox]');
    const empty = picker.querySelector('[role=status]');
    const list = picker.querySelector('ol');
    const template = picker.querySelector('template');
    const options = Array.from(select.options);
    const indexed = new Map(options.map(option => [option.value, option]));
    let active = -1;

    function close() {
        results.hidden = empty.hidden = true;
        search.setAttribute('aria-expanded', 'false');
        search.removeAttribute('aria-activedescendant');
        active = -1;
    }

    function showMatches() {
        close();
        const query = search.value.toLowerCase().trim();
        const matches = options.filter(item => !item.selected && item.text.toLowerCase().includes(query));
        results.replaceChildren(...matches.map(item => {
            const row = document.createElement('div');
            row.id = 'xmu-pick-' + item.value;
            row.dataset.value = item.value;
            row.setAttribute('role', 'option');
            row.textContent = item.text;
            return row;
        }));
        results.scrollTop = 0;
        results.hidden = !matches.length;
        empty.hidden = !!matches.length;

        search.setAttribute('aria-expanded', String(!!matches.length));
    }

    function render() {
        const selected = Array.from(select.selectedOptions);
        list.replaceChildren(...selected.map((item, index) => {
            const row = template.content.firstElementChild.cloneNode(true);
            row.dataset.value = item.value;
            row.querySelector('span').textContent = item.text;
            for (const button of row.querySelectorAll('button')) {
                button.setAttribute('aria-label', button.title + ' #' + item.value);
                button.disabled = (button.dataset.dir === '-1' && index === 0) ||
                    (button.dataset.dir === '1' && index === selected.length - 1);
            }
            return row;
        }));
        field.hidden = selected.length === options.length;
        count.textContent = selected.length ? '（' + selected.length + '）' : '';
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
        list.scrollTop = list.scrollHeight;
        if (field.hidden) list.lastElementChild.querySelector('button:not(:disabled)').focus();
    }

    search.addEventListener('input', showMatches);
    search.addEventListener('focus', showMatches);
    search.addEventListener('click', showMatches);
    search.addEventListener('blur', close);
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
            if (!results.hidden && (active >= 0 || results.childElementCount === 1)) {
                add(results.children[Math.max(active, 0)]);
            }
            return;
        }
        if (!['ArrowUp', 'ArrowDown'].includes(event.key)) return;
        event.preventDefault();
        if (results.hidden) showMatches();
        const rows = results.children;
        if (!rows.length) return;
        rows[active]?.removeAttribute('aria-selected');
        const step = event.key === 'ArrowDown' ? 1 : -1;
        active = active < 0 ? (step > 0 ? 0 : rows.length - 1) : (active + step + rows.length) % rows.length;
        rows[active].setAttribute('aria-selected', 'true');
        search.setAttribute('aria-activedescendant', rows[active].id);
        rows[active].scrollIntoView({block: 'nearest'});
    });

    list.addEventListener('click', event => {
        const button = event.target.closest('button');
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
            item.selected = false;
        }
        select.dispatchEvent(new Event('change', {bubbles: true}));
        const target = list.children[index + step] || list.lastElementChild;
        if (!target) return search.focus();
        const next = target.querySelector('button[data-dir="' + step + '"]');
        (next.disabled ? target.querySelector('button:not(:disabled)') : next).focus();
    });

    select.addEventListener('change', render);
    window.addEventListener('pageshow', render);
    select.labels[0].htmlFor = search.id;
    select.hidden = true;
    picker.hidden = false;
    render();
}
