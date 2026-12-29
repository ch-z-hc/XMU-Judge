/* XMU Judge 的比赛筛选、题库搜索、题面编辑和文件选择。 */
(() => {
    // 只更新验题标识。浏览器恢复快照或切换标签页时，保留代码、题单和未保存的表单。
    const buildBadge = '[data-build-pid]';
    const waiting = buildBadge + ':is([data-state="queued"], [data-state="running"])';
    let buildTimer, buildRequest;
    function pauseBuilds() {
        clearTimeout(buildTimer);
        buildRequest?.abort();
    }
    function watchBuilds() {
        clearTimeout(buildTimer);
        if (!document.hidden && document.querySelector(waiting)) {
            buildTimer = setTimeout(() => refreshBuilds(waiting), 3000);
        }
    }
    async function refreshBuilds(selector, delay = 3000) {
        pauseBuilds();
        if (document.hidden) return;
        const badges = [...document.querySelectorAll(selector)];
        if (!badges.length) return;
        for (const el of badges) {
            if (el.dataset.state === 'verified' || el.dataset.state === 'applied') el.hidden = true;
        }
        const url = new URL(badges[0].dataset.buildUrl, location.href);
        if (url.origin !== location.origin) return;
        buildRequest = new AbortController();
        const {signal} = buildRequest;
        try {
            for (let i = 0; i < badges.length; i += 50) {
                const group = badges.slice(i, i + 50);
                url.searchParams.set('ids', group.map(el => el.dataset.buildPid).join(','));
                const response = await fetch(url, {signal, cache: 'no-store', redirect: 'manual'});
                // 登录失效或已失去访问权限时停刷，避免反复请求登录页。
                if (response.type === 'opaqueredirect' || [401, 403, 404].includes(response.status)) {
                    for (const el of badges) el.hidden = true;
                    return;
                }
                if (!response.ok) throw new Error();
                const states = await response.json();
                if (signal.aborted) return;
                for (const el of group) {
                    const [state, label, title] = states[el.dataset.buildPid] ?? ['', '', ''];
                    el.dataset.state = state;
                    if (el.hasAttribute('data-build-check')) {
                        el.hidden = state !== 'verified' && state !== 'applied';
                    } else {
                        el.hidden = !state;
                        el.textContent = label;
                        el.title = title;
                    }
                }
            }
        } catch {
            if (signal.aborted) return;
            // 无法核对版本时不继续展示已通过的旧标识。
            for (const el of badges) el.hidden = true;
            // 分批更新时，前几批可能已脱离等待状态。恢复后重新核对全部可见题目。
            buildTimer = setTimeout(() => refreshBuilds(buildBadge, Math.min(60000, delay * 2)), delay);
            return;
        }
        watchBuilds();
    }
    window.addEventListener('pageshow', event => {
        if (event.persisted) refreshBuilds(buildBadge);
        else watchBuilds();
    });
    window.addEventListener('pagehide', pauseBuilds);
    document.addEventListener('visibilitychange', () => document.hidden ? pauseBuilds() : refreshBuilds(buildBadge));

    function loadScript(url) {
        return new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = url;
            script.onload = resolve;
            script.onerror = reject;
            document.head.append(script);
        });
    }

    // 代码提交和题面编辑按需加载同一套本地资源，加载期间可以直接使用文本框。
    window.xmuLoadEditor = async form => {
        window.pathLib = form.dataset.lib;
        window.pathSelfLib = window.pathLib + 'self/';
        if (window.createCodeEditor) return;
        if (!window.require?.config) await loadScript(form.dataset.loader);
        await loadScript(form.dataset.editor);
        if (form.dataset.basicLanguages) {
            window.require.config({paths: {'vs/basic-languages': form.dataset.basicLanguages.split('?')[0]}});
        }
        try {
            await new Promise(window.onEditorLoaded);
        } catch (error) {
            // AMD 会缓存加载失败的模块，清空后下次切回在线编辑时才能重新请求。
            window.require.reset();
            throw error;
        }
    };

    function setupPanelTabs(root) {
        const tabs = [...root.querySelectorAll('[data-xmu-panel-tab]')];
        tabs.forEach((tab, index) => {
            tab.addEventListener('click', () => {
                tabs.forEach(btn => {
                    const active = btn === tab;
                    btn.tabIndex = active ? 0 : -1;
                    btn.classList.toggle('active', active);
                    btn.setAttribute('aria-selected', String(active));
                    const panel = document.getElementById(btn.getAttribute('aria-controls'));
                    panel.hidden = !active;
                    panel.classList.toggle('active', active);
                });
            });
            tab.addEventListener('keydown', event => {
                const dest = {ArrowLeft: index - 1, ArrowRight: index + 1, Home: 0, End: tabs.length - 1}[event.key];
                if (dest === undefined) return;
                event.preventDefault();
                const next = tabs[(dest + tabs.length) % tabs.length];
                next.click();
                next.focus();
            });
        });
    }

    function setupZipLimit(root) {
        root.querySelectorAll('input[type=file]').forEach(input => {
            input.addEventListener('change', () => {
                input.setCustomValidity(input.files[0]?.size > 8 * 1024 * 1024 ? '请选择不超过 8 MB 的 ZIP 文件。' : '');
                if (!input.validity.valid && input.files.length) input.reportValidity();
            });
        });
    }

    document.addEventListener('xmu:jury-content', () => {
        document.querySelectorAll('.xjury-cases form').forEach(setupTestcases);
    });

    function setupTestcases(form) {
        const add = form.querySelector('[data-new-case]');
        if (!add) return;
        // 收起时保留尚未提交的文件和原始多行说明，展开后再初始化文件框。
        form.querySelectorAll('[data-case-edit]').forEach(button => {
            button.hidden = false;
            document.getElementById(button.getAttribute('aria-controls')).hidden = true;
        });

        function changed(scope) {
            return [...scope.querySelectorAll('input, textarea')].some(input =>
                input.type === 'checkbox' ? input.checked !== input.defaultChecked : input.value !== input.defaultValue
            );
        }
        function markChanges(target) {
            const row = target.closest('tbody');
            if (row) {
                const dirty = changed(row);
                row.querySelector('[data-case-status]').hidden = !dirty;
                row.querySelector('[data-case-undo]').hidden = !dirty;
            } else if (add.contains(target)) {
                const creating = changed(add);
                add.querySelector('#add_input').required = creating;
                add.querySelector('#add_output').required = creating;
                add.classList.toggle('has-changes', creating);
            }
        }
        form.addEventListener('change', event => markChanges(event.target));
        form.addEventListener('input', event => markChanges(event.target));
        window.addEventListener('pageshow', () => requestAnimationFrame(() => {
            form.querySelectorAll('tbody').forEach(markChanges);
            markChanges(add);
        }));
        add.addEventListener('invalid', () => add.open = true, true);
        form.addEventListener('click', event => {
            const target = event.target;
            const row = target.closest('tbody');
            if (!row) return;
            const toggle = row.querySelector('[data-case-edit]');
            const fields = row.querySelector('.xjury-case-fields');
            if (target === toggle) {
                fields.hidden = !fields.hidden;
                toggle.setAttribute('aria-expanded', String(!fields.hidden));
                toggle.textContent = fields.hidden ? '编辑' : '收起';
                toggle.setAttribute('aria-label', toggle.textContent + '测试点 #' + row.querySelector('.testrank').textContent);
                if (!fields.hidden) {
                    fields.querySelectorAll('div > input[type=file]').forEach(setupFileChoice);
                }
            } else if (target.matches('[data-case-undo]')) {
                row.querySelectorAll('input, textarea').forEach(input => {
                    if (input.type === 'checkbox') input.checked = input.defaultChecked;
                    else input.value = input.defaultValue;
                    input.dispatchEvent(new Event('change', {bubbles: true}));
                });
                toggle.focus();
            } else if (target.matches('[data-xmu-delete-testcase], [data-case-move]')) {
                const dirty = form.querySelector('[data-case-status]:not([hidden]), .has-changes');
                const loss = dirty ? '本页尚未保存的修改将丢失。' : '';
                if (target.hasAttribute('data-xmu-delete-testcase')) {
                    if (window.confirm(loss + '确认' + target.getAttribute('aria-label') + '？')) {
                        window.location.assign(target.dataset.xmuDeleteTestcase);
                    }
                } else if (dirty && !window.confirm(loss + '确认移动测试点？')) {
                    event.preventDefault();
                }
            }
        });
    }

    // 保留原生文件输入，点击、键盘、拖放及表单校验仍交给浏览器。
    function setupFileChoice(input) {
        const choice = document.createElement('span');
        choice.className = 'xmu-file-choice';
        choice.classList.toggle('is-invalid', input.classList.contains('is-invalid'));
        const source = input.id === 'answer';
        const trigger = document.createElement('span');
        trigger.className = 'xmu-file-trigger';
        trigger.setAttribute('aria-hidden', 'true');
        trigger.textContent = source ? '选择源文件' : '选择文件';
        const name = document.createElement('bdi');
        name.setAttribute('aria-hidden', 'true');
        const clear = document.createElement('button');
        clear.type = 'button';
        clear.textContent = '清空';
        clear.setAttribute('aria-label', '清空选择，' + (input.labels[0]?.textContent.trim() || '文件'));
        input.before(choice);
        choice.append(input, trigger, name, clear);

        const sync = () => {
            const files = [...input.files];
            const names = files.map(file => file.name).join('、');
            name.textContent = files.length > 4 || (files.length > 1 && names.length > 84)
                ? `已选择 ${files.length} 个文件` : names || '未选择文件';
            clear.hidden = !files.length;
        };
        clear.addEventListener('click', () => {
            input.value = '';
            input.dispatchEvent(new Event('change', {bubbles: true}));
            input.focus();
        });
        input.addEventListener('change', sync);
        input.form?.addEventListener('reset', () => requestAnimationFrame(sync));
        window.addEventListener('pageshow', () => requestAnimationFrame(sync));
        sync();
    }

    // 原生 details 的 toggle 异步派发，首次展开后可能已经移焦或点到了菜单外。
    function closeOtherMenus(event) {
        for (const menu of document.querySelectorAll('details.xmu-action-menu[open]')) {
            if (!menu.contains(event.target)) menu.open = false;
        }
    }
    document.addEventListener('click', closeOtherMenus, true);
    document.addEventListener('focusin', closeOtherMenus);

    // 展开菜单仍使用原生 Tab 顺序。横屏或页面滚动后，避开固定导航再决定展开方向。
    function setupActionMenu(root) {
        const trigger = root.querySelector('summary');
        const panel = root.querySelector('.menu');
        const header = document.getElementById('menuDefault');
        const position = () => {
            const rect = root.getBoundingClientRect();
            const top = header && !header.contains(root) ? header.getBoundingClientRect().bottom : 0;
            if (rect.bottom <= top || rect.top >= innerHeight) {
                root.open = false;
                return;
            }
            const above = rect.top - top;
            const below = innerHeight - rect.bottom;
            const upward = above > below && below < panel.scrollHeight + 8;
            root.classList.toggle('upward', upward);
            panel.style.setProperty('--menu-space', Math.max(0, (upward ? above : below) - 8) + 'px');
        };
        const align = () => {
            position();
            if (!root.open) return;
            // 切换器可能随导航换行。保留触发位置，只有越界才移动菜单。
            panel.style.translate = '';
            // 滚动条预留的空隙可能计入根元素的 clientWidth，却不能用于点击菜单。
            const width = Math.min(document.documentElement.clientWidth, document.body.clientWidth);
            const {left, right} = panel.getBoundingClientRect();
            const shift = Math.max(8 - left, Math.min(0, width - 8 - right));
            if (shift) panel.style.translate = shift + 'px';
        };
        const close = () => {
            root.open = false;
            trigger.focus({preventScroll: true});
        };

        let listeners;
        const sync = () => {
            listeners?.abort();
            if (!root.open) return;
            if (!panel.contains(document.activeElement)) panel.scrollTop = 0;
            align();
            if (!root.open) return;
            listeners = new AbortController();
            const {signal} = listeners;
            window.addEventListener('resize', align, {signal});
            window.addEventListener('scroll', position, {passive: true, signal});
            document.body.addEventListener('scroll', position, {passive: true, signal});
        };
        root.addEventListener('toggle', sync);
        if (root.open) sync();
        panel.addEventListener('click', event => {
            if (event.target.closest('.item')) close();
        });
        root.addEventListener('keydown', event => {
            if (event.key === 'Escape' && root.open) {
                event.preventDefault();
                close();
                return;
            }
            if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
            event.preventDefault();
            if (!root.open) {
                root.open = true;
                align();
            }
            const items = [...panel.querySelectorAll('a[href], button:enabled')].filter(el => el.offsetHeight);
            const index = items.indexOf(document.activeElement);
            const next = event.key === 'ArrowDown' ? items[index + 1] || items[0] : items[index - 1] || items.at(-1);
            next?.focus();
        });
    }

    // Bootstrap 弹窗在菜单收起前触发，异步弹窗在收起后触发。关闭后统一回到可见的菜单按钮。
    document.addEventListener('show.bs.modal', event => {
        const menu = event.relatedTarget?.closest('.xmu-action-menu') || document.activeElement?.closest('.xmu-action-menu');
        const trigger = menu?.querySelector(':scope > summary');
        if (trigger) event.target.addEventListener('hidden.bs.modal', () => trigger.focus(), {once: true});
    });

    // 文档解析完即接管菜单，避免等待题目编辑器等延迟脚本时无法按 Esc 或重新定位。
    const setupMenus = () => document.querySelectorAll('details.xmu-action-menu').forEach(setupActionMenu);
    if (document.readyState === 'loading') document.addEventListener('readystatechange', setupMenus, {once: true});
    else setupMenus();

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-xmu-tabs-root]').forEach(setupPanelTabs);
        document.querySelectorAll('[data-xmu-tabs-root], .xmu-problem-import').forEach(setupZipLimit);
        document.querySelectorAll(
            '.ui.main :is(#xmu-file-panel, .ui.form .field, .xjury-form, .xjury-import, .xjury-transfer, form[name=problem_attachment]) ' +
            'input[type=file]:not([multiple], [hidden], .visually-hidden, .d-none), .xmu-data-upload input[type=file][multiple]'
        ).forEach(setupFileChoice);
        // 初始化 YbtOJ 原版 Semantic UI 下拉组件（恢复被 Bootstrap 5 在 DOMContentLoaded 覆盖的 $.fn.dropdown）。
        if (window.jQuery && typeof window.__suiDropdown === 'function') {
            window.jQuery.fn.dropdown = window.__suiDropdown;
            window.jQuery('.xjury-shell .ui.dropdown:not(.xmu-action-menu)').dropdown({action: 'hide'});
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        const contestRoot = document.querySelector('.xmu-contests');
        if (contestRoot) {
            let opening;
            contestRoot.addEventListener('click', event => {
                const trigger = event.target.closest('.xmu-virtual-open');
                if (trigger) {
                    opening = {x: event.clientX, y: event.clientY, time: event.timeStamp};
                    if (!('commandForElement' in trigger)) {
                        document.getElementById(trigger.getAttribute('commandfor')).showModal();
                    }
                } else if (event.target.matches('.xmu-virtual-start') && opening && event.detail > 0 &&
                    event.timeStamp - opening.time < 400 &&
                    Math.hypot(event.clientX - opening.x, event.clientY - opening.y) < 20) {
                    // 矮屏上「开始」可能正好盖住入口，连点同一位置不能视为确认。
                    event.preventDefault();
                } else if (event.target.matches('dialog.xmu-virtual-confirm') && !('closedBy' in event.target)) {
                    // 旧浏览器不支持点击遮罩关闭，弹窗内部全部由表单覆盖。
                    event.target.close();
                }
            });
        }
        const divisions = contestRoot?.querySelectorAll('[data-xmu-filter]');
        if (divisions?.length) {
            const label = contestRoot.querySelector('[data-xmu-filter-label]');
            const rows = contestRoot.querySelectorAll('[data-xmu-contest-row]');
            const table = contestRoot.querySelector('.xmu-contest-table');
            const empty = contestRoot.querySelector('[data-xmu-empty]');

            function selectDivision(value) {
                const selected = Array.from(divisions).find(button => button.dataset.xmuFilter === value) || divisions[0];
                const group = selected.dataset.xmuFilter;
                label.textContent = selected.dataset.xmuFilterText;
                for (const button of divisions) {
                    button.classList.toggle('active', button === selected);
                    button.setAttribute('aria-pressed', String(button === selected));
                }
                let count = 0;
                for (const row of rows) {
                    row.hidden = group !== 'all' && row.dataset.xmuDivision !== group;
                    if (!row.hidden) count++;
                }
                table.hidden = !count;
                empty.hidden = !!count;
                history.replaceState({...history.state, contestDivision: group}, '');
            }

            for (const button of divisions) {
                button.addEventListener('click', () => selectDivision(button.dataset.xmuFilter));
            }
            empty.querySelector('button').addEventListener('click', () => {
                selectDivision('all');
                contestRoot.querySelector('#select_category summary').focus();
            });
            window.addEventListener('pageshow', () => selectDivision(history.state?.contestDivision));
        }

        // 办赛添加题目时可直接打开「导入题包」标签页。
        if (window.location.hash === '#zip') {
            const zipTab = document.querySelector('[data-xmu-panel-tab="zip"]');
            if (zipTab) zipTab.click();
        }

        // 搜索和翻页共用服务端生成的题目、页码和空状态。
        const probRoot = document.querySelector('.xmu-problemset-page');
        const search = probRoot?.querySelector('[data-xmu-prob-search]');
        if (!search) return;
        const mine = probRoot.querySelector('[data-xmu-prob-filter="mine"]');
        let results = probRoot.querySelector('[data-xmu-prob-results]');
        let rendered = {page: Number(results.dataset.page), query: search.defaultValue, mine: !!mine?.defaultChecked};
        let timer, request;

        const urlFor = filter => {
            const url = new URL(probRoot.dataset.baseUrl, location.origin);
            if (filter.query.trim()) url.searchParams.set('q', filter.query.trim());
            if (filter.mine) url.searchParams.set('mine', '1');
            if (filter.page > 1) url.searchParams.set('page', filter.page);
            return url.pathname + url.search;
        };
        const save = (filter, push = false) => {
            const state = {...history.state, problemFilter: filter};
            if (push) history.pushState(state, '', urlFor(filter));
            else history.replaceState(state, '', urlFor(filter));
        };
        const syncTableSlot = () => {
            const table = results.querySelector('table');
            if (innerWidth >= 768 && table?.tBodies[0].rows.length === Number(probRoot.dataset.pageSize)) {
                probRoot.style.setProperty('--xmu-table-slot', table.offsetHeight + 'px');
            }
        };
        const cancel = () => {
            clearTimeout(timer);
            request?.abort();
            results.removeAttribute('aria-busy');
        };

        const load = ({page = 1, delay = 0, push = false, restore = false, keyboard = false} = {}) => {
            // 输入时立即作废旧请求，避免旧结果在等待下一次搜索期间覆盖列表。
            cancel();
            const filter = {page, query: search.value, mine: !!mine?.checked};
            const url = urlFor(filter);
            if (!push && !restore) save(filter);
            if (url === urlFor(rendered)) return;
            results.setAttribute('aria-busy', 'true');
            request = new AbortController();
            const {signal} = request;
            timer = setTimeout(async () => {
                try {
                    const response = await fetch(url, {signal, headers: {'X-Requested-With': 'XMLHttpRequest'}});
                    const template = document.createElement('template');
                    template.innerHTML = await response.text();
                    if (signal.aborted) return;
                    const next = template.content.firstElementChild;
                    if (!response.ok || !next?.matches('[data-xmu-prob-results]')) throw new Error();

                    const focused = document.activeElement?.closest('[data-xmu-prob-pager] a');
                    const newPage = Number(next.dataset.page);
                    const direction = Math.sign(newPage - rendered.page);
                    results.replaceWith(next);
                    results = next;
                    watchBuilds();
                    probRoot.dataset.page = next.dataset.page;
                    rendered = {...filter, page: newPage};
                    if (push || newPage !== page) save(rendered, push);
                    syncTableSlot();
                    if ((push || restore) && direction && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
                        results.querySelector('tbody')?.animate?.([
                            {opacity: .35, transform: `translateX(${direction * 8}px)`},
                            {opacity: 1, transform: 'translateX(0)'},
                        ], {duration: 115, easing: 'cubic-bezier(0.16, 1, 0.3, 1)'});
                    }
                    if (focused) {
                        const link = focused.rel && results.querySelector(`a[rel="${focused.rel}"]`);
                        const target = link || results.querySelector('[aria-current="page"]');
                        target?.focus({preventScroll: true});
                        // 浏览器可能只让页码部分露出，键盘翻页时确保整个控件可见。
                        if (keyboard) target?.scrollIntoView({block: 'nearest', behavior: 'instant'});
                    }
                    if (push && !keyboard && probRoot.getBoundingClientRect().top <
                        (document.getElementById('menuDefault')?.getBoundingClientRect().bottom || 0)) {
                        document.body.scrollTop = 0;
                        window.scrollTo({top: 0, behavior: 'instant'});
                    }
                } catch {
                    // 会话失效或片段不可用时走普通页面入口。
                    if (!signal.aborted) {
                        if (push) location.assign(url);
                        else location.replace(url);
                    }
                }
            }, delay);
        };

        search.addEventListener('input', event => {
            if (event.isComposing) cancel();
            else load({delay: 150});
        });
        search.addEventListener('compositionend', () => load({delay: 150}));
        mine?.addEventListener('change', () => load());
        mine?.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.repeat) mine.click();
        });
        probRoot.addEventListener('click', event => {
            if (event.target.closest('[data-xmu-clear-problems]')) {
                search.value = '';
                if (mine) mine.checked = false;
                load();
                search.focus();
                return;
            }
            const link = event.target.closest('a[data-xmu-page]');
            if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;
            event.preventDefault();
            if (search.value.trim() !== rendered.query.trim() || !!mine?.checked !== rendered.mine) return;
            load({page: Number(link.dataset.xmuPage), push: true, keyboard: event.detail === 0});
        });
        document.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey) {
                if (document.activeElement?.matches('input, textarea, select') || document.activeElement?.isContentEditable) return;
                event.preventDefault();
                search.focus();
                search.select();
            } else if (event.key === 'Escape' && document.activeElement === search) {
                event.preventDefault();
                search.value = '';
                load();
                search.blur();
            }
        });

        // 浏览器可能在 pageshow 或 popstate 之后才回填表单。首屏已有匹配结果时不重复请求。
        if (!history.state?.problemFilter) history.replaceState({...history.state, problemFilter: rendered}, '');
        const restore = () => {
            cancel();
            requestAnimationFrame(() => {
                const saved = history.state?.problemFilter || rendered;
                search.value = saved.query;
                if (mine) mine.checked = saved.mine;
                load({page: saved.page, restore: true});
            });
        };
        window.addEventListener('pagehide', cancel);
        window.addEventListener('pageshow', restore);
        window.addEventListener('popstate', restore);
        window.addEventListener('resize', () => {
            probRoot.style.removeProperty('--xmu-table-slot');
            syncTableSlot();
        });
        syncTableSlot();
    });
})();
