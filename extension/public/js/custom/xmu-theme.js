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

        // 我的题目与实时搜索。
        const probRoot = document.querySelector('.xmu-problemset-page');
        if (probRoot) {
            const mine = probRoot.querySelector('[data-xmu-prob-filter="mine"]');
            const search = probRoot.querySelector('[data-xmu-prob-search]');
            const rows = [...probRoot.querySelectorAll('[data-xmu-prob-row]')];
            const empty = probRoot.querySelector('[data-xmu-prob-empty]');
            const pager = probRoot.querySelector('[data-xmu-prob-pager]');
            const table = rows[0]?.closest('table');
            const tbody = table?.tBodies[0] || null;
            const tableWrap = table?.closest('.xmu-problem-table-wrap') || null;
            const pageSize = Math.max(1, Number(probRoot.dataset.pageSize) || 15);
            const baseUrl = probRoot.dataset.baseUrl || location.pathname;
            const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
            let mode = mine?.checked ? 'mine' : 'all';
            let currentPage = Math.max(1, Number(probRoot.dataset.page) || 1);
            let pageAnim = null;

            const pageItems = (page, pageCount) => {
                if (pageCount <= 1) return [];
                if (pageCount <= 7) return Array.from({length: pageCount}, (_, i) => i + 1);
                if (page <= 4) return [1, 2, 3, 4, 5, null, pageCount];
                if (page >= pageCount - 3) return [1, null, pageCount - 4, pageCount - 3, pageCount - 2, pageCount - 1, pageCount];
                return [1, null, page - 1, page, page + 1, null, pageCount];
            };

            const buildUrl = page => {
                const url = new URL(baseUrl, location.origin);
                const q = (search?.value || '').trim();
                if (q) url.searchParams.set('q', q);
                if (mode === 'mine') url.searchParams.set('mine', '1');
                if (page > 1) url.searchParams.set('page', String(page));
                return url.pathname + url.search;
            };

            const syncPageLink = (el, label, targetPage, {active = false, disabled = false, rel = '', ariaLabel = '', icon = ''} = {}) => {
                el.className = (icon ? 'icon item' : 'item') + (active ? ' active' : '') + (disabled ? ' disabled' : '');
                if (ariaLabel) el.setAttribute('aria-label', ariaLabel);
                else el.removeAttribute('aria-label');
                if (disabled) {
                    el.removeAttribute('href');
                    el.removeAttribute('rel');
                    el.removeAttribute('aria-current');
                    delete el.dataset.xmuPage;
                    el.setAttribute('aria-disabled', 'true');
                } else {
                    el.removeAttribute('aria-disabled');
                    el.href = buildUrl(targetPage);
                    el.dataset.xmuPage = String(targetPage);
                    if (rel) el.rel = rel;
                    else el.removeAttribute('rel');
                    if (active) el.setAttribute('aria-current', 'page');
                    else el.removeAttribute('aria-current');
                }
                if (icon) {
                    if (!el.firstElementChild) {
                        const i = document.createElement('i');
                        i.className = icon + ' chevron icon';
                        i.setAttribute('aria-hidden', 'true');
                        el.append(i);
                    }
                } else if (el.textContent !== label) {
                    el.textContent = label;
                }
                return el;
            };

            const makePageLink = (label, targetPage, opts) =>
                syncPageLink(document.createElement('a'), label, targetPage, opts);

            const renderPager = pageCount => {
                if (!pager) return;
                if (pageCount <= 1) {
                    pager.hidden = true;
                    pager.replaceChildren();
                    return;
                }
                const items = pageItems(currentPage, pageCount);
                const slotKeys = ['prev', ...items.map(n => (n === null ? 'dots' : String(n))), 'next'].join(',');
                const existingMenu = pager.querySelector('.ui.pagination.menu');
                if (existingMenu && existingMenu.children.length === items.length + 2) {
                    const existingKeys = existingMenu.dataset.slots || [...existingMenu.children].map((el, idx, arr) => {
                        if (idx === 0) return 'prev';
                        if (idx === arr.length - 1) return 'next';
                        return el.tagName === 'SPAN' ? 'dots' : el.textContent.trim();
                    }).join(',');
                    if (existingKeys === slotKeys) {
                        existingMenu.dataset.slots = slotKeys;
                        const kids = existingMenu.children;
                        syncPageLink(kids[0], '', currentPage - 1, {
                            disabled: currentPage <= 1,
                            rel: 'prev',
                            ariaLabel: '上一页',
                            icon: 'left',
                        });
                        items.forEach((item, idx) => {
                            if (item !== null) {
                                syncPageLink(kids[idx + 1], String(item), item, {active: item === currentPage});
                            }
                        });
                        syncPageLink(kids[kids.length - 1], '', currentPage + 1, {
                            disabled: currentPage >= pageCount,
                            rel: 'next',
                            ariaLabel: '下一页',
                            icon: 'right',
                        });
                        pager.hidden = false;
                        return;
                    }
                }
                const menu = document.createElement('div');
                menu.className = 'ui pagination menu';
                menu.dataset.slots = slotKeys;
                menu.append(makePageLink('', currentPage - 1, {
                    disabled: currentPage <= 1,
                    rel: 'prev',
                    ariaLabel: '上一页',
                    icon: 'left',
                }));
                for (const item of items) {
                    if (item === null) {
                        const dots = document.createElement('span');
                        dots.className = 'disabled item';
                        dots.setAttribute('aria-hidden', 'true');
                        dots.textContent = '…';
                        menu.append(dots);
                    } else {
                        menu.append(makePageLink(String(item), item, {active: item === currentPage}));
                    }
                }
                menu.append(makePageLink('', currentPage + 1, {
                    disabled: currentPage >= pageCount,
                    rel: 'next',
                    ariaLabel: '下一页',
                    icon: 'right',
                }));
                pager.replaceChildren(menu);
                pager.hidden = false;
            };

            const animatePageTurn = direction => {
                if (!direction || !tbody || typeof tbody.animate !== 'function' || reducedMotion.matches) return;
                pageAnim?.cancel();
                pageAnim = tbody.animate(
                    [
                        {opacity: 0.35, transform: `translate3d(${direction * 8}px, 0, 0)`},
                        {opacity: 1, transform: 'translate3d(0, 0, 0)'},
                    ],
                    {duration: 115, easing: 'cubic-bezier(0.16, 1, 0.3, 1)'}
                );
            };

            const syncTableSlot = visibleCount => {
                if (!tableWrap || !table) return;
                if (window.innerWidth >= 768 && visibleCount === pageSize && !table.hidden) {
                    const height = Math.round(table.getBoundingClientRect().height);
                    if (height > 0) tableWrap.style.setProperty('--xmu-table-slot', `${height}px`);
                }
            };

            const apply = ({syncUrl = true, pushUrl = false, animateDir = 0} = {}) => {
                const q = (search?.value || '').trim().toLowerCase();
                const id = /^#\s*0*(\d+)$/.exec(q)?.[1];
                const matched = [];
                for (const row of rows) {
                    const mineOk = mode !== 'mine' || row.dataset.xmuMine === '1';
                    const textOk = id ? row.dataset.xmuProbRow === id :
                        !q || row.dataset.xmuSearchText.toLowerCase().includes(q);
                    if (mineOk && textOk) matched.push(row);
                }
                const pageCount = Math.max(1, Math.ceil(matched.length / pageSize));
                currentPage = Math.max(1, Math.min(pageCount, currentPage));
                const start = (currentPage - 1) * pageSize;
                const visible = new Set(matched.slice(start, start + pageSize));
                for (const row of rows) {
                    row.hidden = !visible.has(row);
                }
                if (table) table.hidden = matched.length === 0;
                if (empty) empty.hidden = matched.length > 0 || !table;
                probRoot.dataset.page = String(currentPage);
                renderPager(matched.length ? pageCount : 0);
                syncTableSlot(visible.size);
                if (animateDir && matched.length > 0) animatePageTurn(animateDir);

                if (syncUrl || pushUrl) {
                    const nextUrl = buildUrl(currentPage);
                    const nextState = {...history.state, problemFilter: {mode, query: search?.value ?? '', page: currentPage}};
                    if (pushUrl && nextUrl !== location.pathname + location.search) {
                        history.pushState(nextState, '', nextUrl);
                    } else {
                        history.replaceState(nextState, '', nextUrl);
                    }
                }
            };

            const selectMode = value => {
                mode = mine && value === 'mine' ? 'mine' : 'all';
                if (mine) mine.checked = mode === 'mine';
            };
            mine?.addEventListener('change', () => {
                selectMode(mine.checked ? 'mine' : 'all');
                currentPage = 1;
                apply();
            });
            mine?.addEventListener('keydown', event => {
                if (event.key === 'Enter' && !event.repeat) mine.click();
            });

            pager?.addEventListener('click', event => {
                const link = event.target.closest('a[data-xmu-page]');
                if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;
                event.preventDefault();
                const target = Math.max(1, Number(link.dataset.xmuPage) || 1);
                if (target === currentPage) return;
                const dir = target > currentPage ? 1 : -1;
                const wasFocused = pager.contains(document.activeElement);
                currentPage = target;
                apply({pushUrl: true, animateDir: dir});
                if (wasFocused && (!pager.contains(document.activeElement) || document.activeElement?.classList.contains('disabled'))) {
                    pager.querySelector('[aria-current="page"]')?.focus({preventScroll: true});
                }
                const top = probRoot.getBoundingClientRect().top;
                const navBottom = document.getElementById('menuDefault')?.getBoundingClientRect().bottom || 0;
                if (top < navBottom) {
                    window.scrollTo({top: 0, behavior: 'auto'});
                }
            });

            probRoot.querySelector('[data-xmu-clear-problems]')?.addEventListener('click', () => {
                selectMode('all');
                if (search) search.value = '';
                currentPage = 1;
                apply();
                search?.focus();
            });

            if (tableWrap) {
                let resizeTimer;
                window.addEventListener('resize', () => {
                    clearTimeout(resizeTimer);
                    resizeTimer = setTimeout(() => {
                        tableWrap.style.removeProperty('--xmu-table-slot');
                        syncTableSlot(rows.filter(r => !r.hidden).length);
                    }, 150);
                });
            }

            // 仅在本条历史记录里保存筛选与页码，浏览器可能在 pageshow 之后才回填搜索框。
            window.addEventListener('pagehide', () => {
                history.replaceState({...history.state, problemFilter: {mode, query: search?.value ?? '', page: currentPage}}, '');
            });
            window.addEventListener('pageshow', () => requestAnimationFrame(() => {
                const saved = history.state?.problemFilter;
                if (saved) {
                    selectMode(saved.mode);
                    if (search) search.value = saved.query ?? '';
                    currentPage = Math.max(1, Number(saved.page) || 1);
                }
                apply({syncUrl: false});
            }));
            window.addEventListener('popstate', () => {
                const prevPage = currentPage;
                const prevMode = mode;
                const prevQuery = search?.value ?? '';
                const saved = history.state?.problemFilter;
                if (saved) {
                    selectMode(saved.mode);
                    if (search) search.value = saved.query ?? '';
                    currentPage = Math.max(1, Number(saved.page) || 1);
                } else {
                    const params = new URLSearchParams(location.search);
                    const mineParam = (params.get('mine') || '').toLowerCase();
                    selectMode(['1', 'true', 'yes', 'on'].includes(mineParam) ? 'mine' : 'all');
                    if (search) search.value = params.get('q') ?? '';
                    currentPage = Math.max(1, parseInt(params.get('page') || '1', 10) || 1);
                }
                const sameFilter = mode === prevMode && (search?.value ?? '') === prevQuery;
                const dir = sameFilter && currentPage !== prevPage ? (currentPage > prevPage ? 1 : -1) : 0;
                apply({syncUrl: false, animateDir: dir});
            });

            if (search) {
                search.addEventListener('input', () => {
                    currentPage = 1;
                    apply();
                });
                document.addEventListener('keydown', e => {
                    if (e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey) {
                        const tag = document.activeElement?.tagName;
                        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || document.activeElement?.isContentEditable) return;
                        e.preventDefault();
                        search.focus();
                        search.select();
                    } else if (e.key === 'Escape' && document.activeElement === search) {
                        search.value = '';
                        currentPage = 1;
                        apply();
                        search.blur();
                    }
                });
            }
        }
    });
})();
