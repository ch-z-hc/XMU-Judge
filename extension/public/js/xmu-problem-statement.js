window.xmuRenderMath = el => {
    if (!el) return;
    if (window.katex?.render) {
        el.querySelectorAll('math').forEach(math => {
            if (math.closest('.katex, pre, code')) return;
            const tex = math.querySelector('annotation[encoding="application/x-tex"]')?.textContent;
            if (!tex) return;
            const displayMode = math.getAttribute('display') === 'block';
            const host = document.createElement(displayMode ? 'div' : 'span');
            window.katex.render(tex.trim(), host, {displayMode, throwOnError: false});
            math.replaceWith(host);
        });
    }
    window.renderMathInElement?.(el, {
        delimiters: [
            {left: '$$', right: '$$', display: true},
            {left: '$', right: '$', display: false},
            {left: '\\(', right: '\\)', display: false},
            {left: '\\[', right: '\\]', display: true},
        ],
        ignoredClasses: ['katex'],
        throwOnError: false,
    });
};

// 题面解析完成就排版，避免先绘制未拆分的样例表格和公式。
window.xmuPrepareStatement = root => {
    // 站内生成的样例每张表只有一行。普通表格或多行表格必须完整保留。
    function sampleColumns(table) {
        if (table.tHead?.rows.length !== 1 || table.tBodies.length !== 1 ||
            table.tBodies[0].rows.length !== 1 || table.tFoot || table.caption) return [];
        const headers = [...table.tHead.rows[0].cells];
        const cells = [...table.tBodies[0].rows[0].cells];
        if (headers.length !== cells.length ||
            !cells.every(td => td.children.length === 1 && td.firstElementChild.matches('pre') &&
                td.textContent.trim() === td.firstElementChild.textContent.trim())) return [];
        return headers.map((heading, idx) => ({heading, pre: cells[idx].firstElementChild}));
    }

    function addCopyButton(heading, pre) {
        pre.querySelectorAll('br').forEach(br => br.replaceWith('\n'));
        const source = pre.textContent;
        const inner = document.createElement('div');
        inner.className = 'xmu-sample-th-inner';
        const title = document.createElement('span');
        title.textContent = heading.textContent.trim();
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'xmu-sample-copy-btn';
        const label = '复制' + title.textContent;
        btn.textContent = '复制';
        btn.setAttribute('aria-label', label);
        btn.setAttribute('aria-live', 'polite');
        btn.addEventListener('click', async () => {
            let copied = false;
            try {
                await navigator.clipboard.writeText(source);
                copied = true;
            } catch {
                window.getSelection().selectAllChildren(pre);
                try { copied = document.execCommand('copy'); } catch { /* 保留选区供手动复制。 */ }
                if (copied) window.getSelection().removeAllRanges();
            }
            btn.classList.toggle('is-copied', copied);
            btn.textContent = copied ? '已复制' : '已选中，请复制';
            btn.setAttribute('aria-label', title.textContent + '，' + btn.textContent);
            clearTimeout(btn._copyTimer);
            btn._copyTimer = window.setTimeout(() => {
                btn.classList.remove('is-copied');
                btn.setAttribute('aria-label', label);
                btn.textContent = '复制';
            }, 1600);
        });
        inner.append(title, btn);
        heading.replaceChildren(inner);
    }

    // 题库按顶层 h2 分节，每个样例的输入和输出作为节内的 h3。
    const splitContainer = root.querySelector('[data-xmu-ybtoj-split]');
    const hostRow = splitContainer?.closest('[data-xmu-ybtoj-section-host]');
    if (splitContainer && hostRow && hostRow.parentNode) {
        const single = splitContainer.dataset.sampleCount === '1'
            && [...splitContainer.querySelectorAll('thead th')].filter(th => /样例|sample/i.test(th.textContent)).length === 2;
        const convertYbtOjBlocks = root => {
            root.querySelectorAll('table').forEach(table => {
                const columns = sampleColumns(table);
                if (columns.some(({heading}) => /样例|sample/i.test(heading.textContent))) {
                    const frag = document.createDocumentFragment();
                    const unnumbered = single && columns.length === 2
                        && /^样例输入\s*0?1$/.test(columns[0].heading.textContent.trim())
                        && /^样例输出\s*0?1$/.test(columns[1].heading.textContent.trim());
                    columns.forEach(({heading, pre}) => {
                        const h3 = document.createElement('h3');
                        h3.className = 'xmu-sample-title';
                        h3.textContent = heading.textContent.trim();
                        if (unnumbered) h3.textContent = h3.textContent.replace(/\s*0?1$/, '');
                        const seg = document.createElement('div');
                        seg.className = 'ui existing segment';
                        seg.appendChild(pre);
                        addCopyButton(h3, pre);
                        frag.append(h3, seg);
                    });
                    table.replaceWith(frag);
                } else {
                    // 窄屏也保留表格的行列对应关系，只有宽表自身可以横向滚动。
                    table.classList.add('ui', 'structured', 'celled', 'unstackable', 'table');
                    const scroll = document.createElement('div');
                    scroll.className = 'table-responsive';
                    scroll.tabIndex = 0;
                    table.replaceWith(scroll);
                    scroll.append(table);
                }
            });
            // 其余独立 <pre> 也按 ybtoj utility.js 套上 ui existing segment
            root.querySelectorAll('pre').forEach(pre => {
                if (pre.closest('.ui.existing.segment')) return;
                const seg = document.createElement('div');
                seg.className = 'ui existing segment';
                pre.style.marginTop = '0';
                pre.style.marginBottom = '0';
                pre.parentNode.insertBefore(seg, pre);
                seg.appendChild(pre);
            });
            root.querySelectorAll('blockquote').forEach(bq => {
                const msg = document.createElement('div');
                msg.className = 'ui message';
                while (bq.firstChild) msg.appendChild(bq.firstChild);
                bq.replaceWith(msg);
            });
        };

        let source = splitContainer;
        if (source.children.length === 1 && ['MAIN', 'ARTICLE', 'SECTION', 'DIV'].includes(source.firstElementChild.tagName)) {
            source = source.firstElementChild;
        }
        const directChildren = [...source.childNodes];
        const hasH2 = directChildren.some(n => n.nodeType === 1 && n.tagName === 'H2');
        if (hasH2) {
            const sections = [];
            let current = { title: '题目描述', nodes: [] };
            directChildren.forEach(node => {
                if (node.nodeType === 1 && node.tagName === 'H2') {
                    if (current.nodes.some(n => n.nodeType === 1 || (n.textContent && n.textContent.trim()))) {
                        sections.push(current);
                    }
                    current = { title: node.textContent.trim(), nodes: [] };
                } else {
                    current.nodes.push(node);
                }
            });
            if (current.nodes.some(n => n.nodeType === 1 || (n.textContent && n.textContent.trim()))) {
                sections.push(current);
            }
            if (sections.length > 0) {
                const frag = document.createDocumentFragment();
                sections.forEach(sec => {
                    const row = document.createElement('div');
                    row.className = 'row';
                    const col = document.createElement('div');
                    col.className = 'column';
                    const h2 = document.createElement('h2');
                    h2.className = 'ui small top attached block header';
                    h2.textContent = sec.title;
                    const seg = document.createElement('div');
                    seg.className = 'ui bottom attached segment font-content';
                    const body = document.createElement('div');
                    body.className = 'xmu-statement-body';
                    sec.nodes.forEach(n => body.appendChild(n));
                    convertYbtOjBlocks(body);
                    seg.appendChild(body);
                    col.append(h2, seg);
                    row.appendChild(col);
                    frag.appendChild(row);
                });
                hostRow.replaceWith(frag);
            }
        } else {
            convertYbtOjBlocks(source);
        }
    }

    // 在排版公式前保留样例原文，行末换行与空白均属于样例。
    root.querySelectorAll('[data-xmu-statement] table').forEach(table => {
        sampleColumns(table).forEach(({heading, pre}) => addCopyButton(heading, pre));
    });
    root.querySelectorAll('.xmu-statement-body').forEach(window.xmuRenderMath);
};
