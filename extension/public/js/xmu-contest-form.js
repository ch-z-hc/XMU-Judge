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
    sync();

    // 建题和导入会离开设置页，避免丢失尚未保存的赛程或题单。
    const add = editor.querySelector('[data-contest-add]');
    if (add) {
        const values = () => JSON.stringify([...new FormData(start.form)].filter(([name]) => name !== 'reviewed'));
        const saved = values();
        add.addEventListener('click', event => {
            if (event.target.closest('a') && !event.ctrlKey && !event.metaKey && !event.shiftKey
                && values() !== saved && !confirm('离开后会丢失尚未保存的比赛设置，确认继续？')) {
                event.preventDefault();
            }
        });
    }
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.xmu-contest-form-inline').forEach(initContestForm);
    document.querySelectorAll('#search_problems').forEach(initProblemOrder);
});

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
    const options = Array.from(select.options, item => ({item, text: item.text.toLowerCase()}));
    const indexed = new Map(options.map(({item}) => [item.value, item]));
    const saved = select.form.elements.namedItem('saved_problems')?.value.split(',').filter(Boolean) ?? [];
    const batch = 40;
    let matches = [], first = 0, active = -1;

    function close() {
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
    }

    // 与 XmuContestDraft::defaults 一致。追加时顺延 Q1、Q2 等手工题号，换序时恢复按位置编号。
    function nextLabel(previous) {
        const part = previous.match(/[0-9]+$|[A-Za-z]+$/)?.[0];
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

    function render() {
        const selected = Array.from(select.selectedOptions);
        const append = saved.length && saved.every((id, i) => selected[i]?.value === id);
        let label = '';
        list.replaceChildren(...selected.map((item, index) => {
            const row = template.content.firstElementChild.cloneNode(true);
            row.dataset.value = item.value;
            if (append) {
                label = item.dataset.label || nextLabel(label);
                row.dataset.label = label;
            }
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
