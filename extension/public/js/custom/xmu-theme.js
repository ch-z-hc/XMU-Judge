/* XMU Judge 的比赛筛选、题库搜索、题面编辑和文件选择。 */
(() => {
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

    function setupAuthor(form) {
        const split = form.querySelector('[data-loj-stmt-split]');
        const raw = form.querySelector('textarea[name="statement"]');
        const fields = [...split.querySelectorAll('[data-loj-part]')];
        const headings = {input: '输入格式', output: '输出格式', hint: '数据范围与提示'};
        const compose = () => fields.map(field => {
            const text = field.value;
            const heading = headings[field.dataset.lojPart];
            return text && heading ? '## ' + heading + '\n\n' + text : text;
        }).filter(Boolean).join('\n\n');

        // 仅拆分能无损还原的标准小节。其他 Markdown 原样放入描述，避免丢失或调换段落。
        function distribute(text) {
            const sections = text.split(/\n\n## (输入格式|输出格式|数据范围与提示)\n\n/);
            const contents = new Map([['description', sections[0]]]);
            for (let i = 1; i < sections.length; i += 2) {
                contents.set(sections[i], sections[i + 1]);
            }
            fields.forEach(field => {
                const key = field.dataset.lojPart;
                field.value = contents.get(headings[key] || key) || '';
            });
            if (compose() !== text || sections.some(s => /^ {0,3}(?:\x60{3}|~{3})/m.test(s))) {
                fields.forEach((field, i) => { field.value = i ? '' : text; });
            }
        }

        let invalidField;
        function clearError() {
            invalidField?.setCustomValidity('');
            invalidField = null;
        }
        form.addEventListener('input', clearError);
        form.addEventListener('change', clearError);
        const modes = form.querySelectorAll('[data-loj-stmt-mode]');
        modes.forEach(button => button.addEventListener('click', () => {
            const mode = button.dataset.lojStmtMode;
            if (form.dataset.stmtMode === mode) return;
            clearError();
            const isRaw = mode === 'raw';
            if (isRaw) raw.value = compose();
            else if (raw.value !== compose()) distribute(raw.value);
            form.dataset.stmtMode = mode;
            modes.forEach(btn => btn.setAttribute('aria-pressed', String(btn === button)));
            split.hidden = isRaw;
            form.querySelector('[data-loj-stmt-raw]').hidden = !isRaw;
            raw.required = isRaw;
            fields[0].required = !isRaw;
        }));

        // 缺少测试点时保留整份表单。只有输入或只有输出的测试点也合法。
        const dataFile = form.querySelector('#xmu-p-testdata');
        form.addEventListener('submit', event => {
            const editingRaw = form.dataset.stmtMode === 'raw';
            if (!editingRaw) raw.value = compose();
            const cases = [...form.querySelectorAll('[data-xmu-case-row] textarea')];
            const title = form.elements.namedItem('name');
            function invalid(field, message) {
                event.preventDefault();
                invalidField = field;
                field.setCustomValidity(message);
                field.reportValidity();
            }
            if (!title.value.trim() || /[<>]/.test(title.value)) {
                invalid(title, '请填写题目名称，不能包含尖括号。');
            } else if (!raw.value.trim() || new Blob([raw.value]).size > 2 * 1024 * 1024) {
                invalid(editingRaw ? raw : fields[0], '请填写题面正文，最大 2 MB。');
            } else if (!dataFile.files.length && !cases.some(field => field.value.trim())) {
                invalid(cases[0], '请填写至少一组测试数据，或上传测试数据 ZIP。');
            }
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

    // 在线出题：动态增删测试点行，并同步 Sample 复选框下标。
    const reindexCases = list => {
        const rows = [...list.querySelectorAll('[data-xmu-case-row]')];
        rows.forEach((row, idx) => {
            row.setAttribute('aria-label', '测试点 #' + (idx + 1));
            const label = row.querySelector('.xmu-case-index');
            if (label) label.textContent = `#${idx + 1}`;
            const cb = row.querySelector('input[name="case_sample[]"]');
            if (cb) {
                cb.value = String(idx);
                cb.id = `xmu-sample-${idx}`;
                cb.nextElementSibling.htmlFor = cb.id;
            }
            const del = row.querySelector('[data-xmu-remove-case]');
            del.hidden = rows.length <= 1;
            del.setAttribute('aria-label', '删除测试点 #' + (idx + 1));
        });
    };

    document.addEventListener('click', event => {
        const addBtn = event.target.closest('[data-xmu-add-case]');
        if (addBtn) {
            const form = addBtn.closest('form');
            const list = form?.querySelector('[data-xmu-cases-list]');
            const first = list?.querySelector('[data-xmu-case-row]');
            if (!list || !first) return;
            const clone = first.cloneNode(true);
            clone.querySelectorAll('textarea').forEach(t => { t.value = ''; });
            const cb = clone.querySelector('input[name="case_sample[]"]');
            if (cb) cb.checked = false;
            list.append(clone);
            reindexCases(list);
            clone.querySelector('textarea')?.focus();
            return;
        }
        const rmBtn = event.target.closest('[data-xmu-remove-case]');
        if (rmBtn) {
            const row = rmBtn.closest('[data-xmu-case-row]');
            const list = row?.closest('[data-xmu-cases-list]');
            if (!row || !list) return;
            if (list.querySelectorAll('[data-xmu-case-row]').length > 1) {
                const next = row.nextElementSibling || row.previousElementSibling;
                row.remove();
                reindexCases(list);
                next.querySelector('textarea').focus();
            }
        }
    });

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
            const file = input.files[0];
            name.textContent = file ? file.name : '未选择文件';
            clear.hidden = !file;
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
            const {left, right} = panel.getBoundingClientRect();
            const shift = Math.max(8 - left, Math.min(0, document.documentElement.clientWidth - 8 - right));
            if (shift) panel.style.translate = shift + 'px';
        };
        const close = () => {
            root.open = false;
            trigger.focus({preventScroll: true});
        };
        const closeOutside = event => {
            if (!root.contains(event.target)) root.open = false;
        };

        let listeners;
        root.addEventListener('toggle', () => {
            listeners?.abort();
            if (!root.open) return;
            if (!panel.contains(document.activeElement)) panel.scrollTop = 0;
            align();
            listeners = new AbortController();
            const {signal} = listeners;
            document.addEventListener('click', closeOutside, {capture: true, signal});
            document.addEventListener('focusin', closeOutside, {signal});
            window.addEventListener('resize', align, {signal});
            window.addEventListener('scroll', position, {passive: true, signal});
            document.body.addEventListener('scroll', position, {passive: true, signal});
        });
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

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-xmu-tabs-root]').forEach(setupPanelTabs);
        document.querySelectorAll('[data-loj-problem-form]').forEach(setupAuthor);
        document.querySelectorAll('[data-xmu-tabs-root], .xmu-problem-import, .xmu-testdata-page').forEach(setupZipLimit);
        document.querySelectorAll('details.xmu-action-menu').forEach(setupActionMenu);
        document.querySelectorAll(
            '.ui.main :is(#xmu-file-panel, .ui.form .field, .xjury-form, .xjury-import, .xjury-transfer, form[name=problem_attachment]) ' +
            'input[type=file]:not([multiple], [hidden], .visually-hidden, .d-none)'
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
