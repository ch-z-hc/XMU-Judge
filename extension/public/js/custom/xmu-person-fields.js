(() => {
    'use strict';
    // 保留原生 datalist 作为无脚本回退，增强后仍只提交输入框的值。
    function enhance(input) {
        const source = input.list;
        if (!source) return;
        const pane = input.closest('.modal-body');
        const options = Array.from(source.options, item => item.value);
        const years = input.name === 'grade';
        const list = document.createElement('div');
        list.id = source.id;
        list.hidden = true;
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', input.labels[0].textContent);
        input.removeAttribute('list');
        source.replaceWith(list);
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-controls', list.id);
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');

        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.tabIndex = -1;
        toggle.setAttribute('aria-label', '展开' + input.labels[0].textContent + '选项');
        toggle.setAttribute('aria-controls', list.id);
        input.after(toggle);

        let active = -1, handlers;
        function close() {
            handlers?.abort();
            handlers = null;
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        }
        function position() {
            if (list.hidden) return;
            const box = input.getBoundingClientRect();
            const view = window.visualViewport;
            const top = view?.offsetTop || 0;
            const bounds = pane?.getBoundingClientRect();
            const header = bounds?.top ?? document.querySelector('.xmu-navigation')?.getBoundingClientRect().bottom ?? 0;
            const above = box.top - Math.max(top, header) - 8;
            const below = Math.min(top + (view?.height || innerHeight), bounds?.bottom ?? Infinity) - box.bottom - 8;
            if (above <= -box.height || below <= -box.height) return close();
            const flip = below < 240 && above > below;
            list.classList.toggle('above', flip);
            list.style.maxHeight = 'min(17rem, ' + Math.max(0, flip ? above : below) + 'px)';
        }
        function show(query = '') {
            close();
            const matches = options.filter(text => years ? text.startsWith(query) : text.includes(query));
            list.replaceChildren(...matches.map((text, index) => {
                const row = document.createElement('div');
                row.id = list.id + '-' + index;
                row.setAttribute('role', 'option');
                row.textContent = text;
                return row;
            }));
            if (!matches.length) return;
            list.hidden = false;
            list.scrollTop = 0;
            input.setAttribute('aria-expanded', 'true');
            handlers = new AbortController();
            const config = {signal: handlers.signal};
            for (const view of [window, window.visualViewport]) {
                view?.addEventListener('resize', position, config);
                view?.addEventListener('scroll', position, config);
            }
            pane?.addEventListener('scroll', position, config);
            input.closest('.modal')?.addEventListener('hide.bs.modal', close, config);
            position();
        }
        function choose(row) {
            if (row && input.value !== row.textContent) {
                input.value = row.textContent;
                input.dispatchEvent(new Event('change', {bubbles: true}));
            }
            close();
        }
        function complete() {
            if (!list.hidden && list.childElementCount === 1 && input.value.trim().length > 1) {
                choose(list.firstElementChild);
            } else close();
        }
        function filter() {
            if (document.activeElement === input) show(input.value.trim());
        }
        input.addEventListener('click', () => { if (list.hidden) show(); });
        input.addEventListener('input', event => event.isComposing ? close() : filter());
        input.addEventListener('compositionend', filter);
        input.addEventListener('blur', complete);
        toggle.addEventListener('mousedown', event => event.preventDefault());
        toggle.addEventListener('click', () => {
            input.focus();
            if (list.hidden || list.childElementCount < options.length) show();
            else close();
        });
        list.addEventListener('mousedown', event => event.preventDefault());
        list.addEventListener('click', event => {
            const row = event.target.closest('[role=option]');
            if (row) choose(row);
        });
        input.addEventListener('keydown', event => {
            if (event.isComposing || event.keyCode === 229) return;
            if (event.key === 'Escape' && !list.hidden) {
                event.preventDefault();
                event.stopPropagation();
                return close();
            }
            if (event.key === 'Tab' && active >= 0) return choose(list.children[active]);
            if (event.key === 'Enter' && !list.hidden) {
                event.preventDefault();
                return active >= 0 ? choose(list.children[active]) : complete();
            }
            if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
            event.preventDefault();
            if (list.hidden) show();
            const rows = list.children;
            if (!rows.length) return;
            rows[active]?.removeAttribute('aria-selected');
            const step = event.key === 'ArrowDown' ? 1 : -1;
            active = active < 0 ? (step > 0 ? 0 : rows.length - 1) : (active + step + rows.length) % rows.length;
            rows[active].setAttribute('aria-selected', 'true');
            input.setAttribute('aria-activedescendant', rows[active].id);
            rows[active].scrollIntoView({block: 'nearest'});
        });
    }

    function init(root) {
        root.querySelectorAll(':is(.xmu-registration, #xmu-person-form) .xmu-pick-search input[list]').forEach(enhance);
    }
    document.addEventListener('DOMContentLoaded', () => init(document));
    document.addEventListener('show.bs.modal', event => init(event.target));
})();
