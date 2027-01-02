(() => {
    'use strict';
    const $ = selector => document.querySelector(selector);
    const form = $('form');
    const text = $('textarea');
    const picker = $('input[type=file]');
    const send = $('.send');
    const viewer = $('#viewer');
    const stream = $('#stream');
    const replies = stream?.getElementsByClassName('theirs');
    const covered = () => viewer.open || document.body.classList.contains('show-list');
    const state = document.body.dataset;
    const ajax = {'X-Requested-With': 'XMLHttpRequest'};
    const files = [];
    let busy = false, composing = false, polling = false, requested = false, lastRead = 0;
    const error = message => $('#feedback-error').textContent = message;
    let following = true;
    const bottom = () => {
        following = true;
        if (stream) stream.scrollTop = stream.scrollHeight;
    };
    stream?.addEventListener('load', () => {
        if (following) bottom();
        markRead();
    }, true);

    const listButton = $('.list-toggle');
    const narrow = window.matchMedia('(max-width: 760px)');
    const historyAside = $('#history');
    const shadeEl = $('.shade');
    function drawer(open) {
        if (!listButton) return;
        document.body.classList.remove('dragging-drawer');
        if (historyAside) historyAside.style.transform = '';
        if (shadeEl) shadeEl.style.opacity = '';
        document.body.classList.toggle('show-list', open);
        listButton.setAttribute('aria-expanded', String(open));
        historyAside.inert = narrow.matches && !open;
        $('.top').inert = open;
        $('main').inert = open;
        if (open) $('.close').focus();
        else requestAnimationFrame(markRead);
    }
    if (listButton) {
        drawer(false);
        narrow.addEventListener('change', () => drawer(false));
        listButton.onclick = () => drawer(true);
        $('.close').onclick = shadeEl.onclick = () => {
            drawer(false);
            listButton.focus();
        };
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && document.body.classList.contains('show-list')) $('.close').click();
        });
        // 窄屏展开侧栏时支持左滑跟手关闭，避免误触垂直列表滚动。
        let drag = null;
        historyAside.addEventListener('pointerdown', e => {
            if (!narrow.matches || !document.body.classList.contains('show-list') || e.pointerType === 'mouse') return;
            drag = {id: e.pointerId, x0: e.clientX, y0: e.clientY, dx: 0, locked: false};
        });
        historyAside.addEventListener('pointermove', e => {
            if (!drag || e.pointerId !== drag.id) return;
            const dx = e.clientX - drag.x0;
            const dy = e.clientY - drag.y0;
            if (!drag.locked) {
                if (Math.hypot(dx, dy) < 8) return;
                if (dx < 0 && Math.abs(dx) > Math.abs(dy) * 1.25) {
                    drag.locked = true;
                    document.body.classList.add('dragging-drawer');
                    historyAside.setPointerCapture(e.pointerId);
                } else {
                    drag = null;
                    return;
                }
            }
            drag.dx = Math.min(0, dx);
            const width = historyAside.offsetWidth || 300;
            const ratio = Math.max(0, 1 + drag.dx / width);
            historyAside.style.transform = `translate3d(${drag.dx}px, 0, 0)`;
            shadeEl.style.opacity = String(ratio);
        });
        const finishDrag = e => {
            if (!drag || e.pointerId !== drag.id) return;
            const {locked, dx} = drag;
            drag = null;
            if (!locked) return;
            const width = historyAside.offsetWidth || 300;
            document.body.classList.remove('dragging-drawer');
            historyAside.style.transform = '';
            shadeEl.style.opacity = '';
            if (-dx > Math.min(100, width * 0.3)) {
                drawer(false);
                listButton.focus();
            }
        };
        historyAside.addEventListener('pointerup', finishDrag);
        historyAside.addEventListener('pointercancel', finishDrag);
    }

    function zoom(full) {
        viewer.classList.toggle('full', full);
        viewer.querySelector('.zoom').setAttribute('aria-pressed', String(full));
    }
    function view(src) {
        const image = viewer.querySelector('img');
        image.src = src;
        zoom(false);
        viewer.showModal();
    }
    viewer.addEventListener('click', e => {
        if (e.target.closest('.zoom')) zoom(!viewer.classList.contains('full'));
        else viewer.close();
    });
    viewer.addEventListener('close', () => {
        viewer.querySelector('img').removeAttribute('src');
        markRead();
    });
    stream?.addEventListener('click', e => {
        const link = e.target.closest('.attachments a');
        if (!link || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        view(link.href);
    });

    function protectDraft(event) {
        event.preventDefault();
        event.returnValue = true;
    }
    function update() {
        const empty = !text.value.trim() && !files.length;
        if (empty) window.removeEventListener('beforeunload', protectDraft);
        else window.addEventListener('beforeunload', protectDraft);
        send.disabled = busy || empty;
        picker.disabled = busy;
        text.readOnly = busy;
        text.style.height = 'auto';
        text.style.height = text.scrollHeight + 'px';
        if (following) bottom();
    }
    function addFiles(items) {
        if (busy || !items.length) return;
        error('');
        for (const file of items) {
            if (files.length >= Number(form.dataset.limit)) {
                error('每次最多发送 ' + form.dataset.limit + ' 张图片。');
                break;
            }
            if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
                error('请选择 PNG、JPG 或 WebP 图片。');
                continue;
            }
            if (file.size > Number(form.dataset.bytes)) {
                error('每张图片不能超过 ' + Math.floor(form.dataset.bytes / 1048576) + ' MB。');
                continue;
            }
            const item = {file};
            const box = document.createElement('div');
            const preview = document.createElement('button');
            preview.type = 'button';
            preview.setAttribute('aria-label', '预览图片');
            const img = new Image();
            img.alt = '';
            preview.append(img);
            preview.onclick = () => { if (img.src) view(img.src); };
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'remove';
            remove.setAttribute('aria-label', '移除图片');
            remove.textContent = '×';
            remove.onclick = () => {
                if (busy) return;
                files.splice(files.indexOf(item), 1);
                box.remove();
                error('');
                update();
                text.focus();
            };
            box.append(preview, remove);
            $('#previews').append(box);
            files.push(item);
            const reader = new FileReader();
            reader.onload = () => img.src = reader.result;
            reader.onerror = img.onerror = () => {
                if (box.isConnected) error('图片无法预览，请移除后重新选择。');
            };
            reader.readAsDataURL(file);
        }
        update();
        text.focus();
    }

    async function markRead() {
        if (!stream || state.inbox === '1' || state.unread !== '1' || lastRead === state.last) return;
        if (document.hidden || covered()) return;
        // 最后一条消息可能是自己补充的内容。确认最新管理员回复的正文或图片确实可见。
        const reply = replies[replies.length - 1];
        if (!reply || (!reply.querySelector('.text') && !reply.querySelector('img')?.naturalWidth)) return;
        const panel = stream.getBoundingClientRect();
        const content = reply.lastElementChild.getBoundingClientRect();
        const viewport = window.visualViewport;
        const top = Math.max(panel.top, viewport?.offsetTop ?? 0);
        const end = Math.min(panel.bottom, viewport ? viewport.offsetTop + viewport.height : window.innerHeight);
        if (!content.height || content.bottom <= top || content.bottom > end + 1) return;
        const last = state.last;
        lastRead = last;
        const data = new FormData();
        data.set('_token', form.elements._token.value);
        data.set('read', last);
        try {
            const result = await fetch(form.action, {method: 'POST', headers: ajax, body: data});
            if (result.status !== 204) throw new Error();
            if (state.last === last) state.unread = '0';
        } catch {
            if (lastRead === last) lastRead = 0;
        }
    }

    async function refresh(force = false) {
        if (polling) {
            if (force) requested = true;
            return;
        }
        if (document.hidden || (busy && !force)) return;
        polling = true;
        try {
            const url = new URL(location.href);
            url.searchParams.set('since', state.last);
            const response = await fetch(url, {headers: ajax, cache: 'no-store'});
            if (response.redirected && state.inbox === '1' && !stream && response.url.includes('/jury/feedback/')) {
                location.replace(response.url);
                return;
            }
            if (!response.ok || response.redirected) throw new Error();
            const data = await response.json();
            if (Number(state.id) !== data.id) return;
            const threads = $('#threads');
            if (threads && threads.innerHTML !== data.list && !threads.contains(document.activeElement)) {
                threads.innerHTML = data.list;
            }
            if (stream && Number(data.last) > Number(state.last)) {
                const follow = force || following;
                $('#messages').insertAdjacentHTML('beforeend', data.messages);
                state.last = data.last;
                if (follow) bottom();
            }
            state.unread = data.unread ? '1' : '0';
            markRead();
        } catch {
            // 上一条消息的加载结果不应覆盖下一条草稿或其错误提示。
            if (force && !busy && !requested && !text.value && !files.length && !$('#feedback-error').textContent) {
                error('已发送，暂时无法加载新消息，请刷新查看。');
            }
        } finally {
            polling = false;
            if (requested) {
                requested = false;
                refresh(true);
            }
        }
    }

    if (form) {
        window.addEventListener('resize', update);
        // 延迟脚本执行前已经选好的图片也要移入预览队列，发送时才不会漏掉。
        const pick = () => {
            addFiles(Array.from(picker.files));
            picker.value = '';
        };
        picker.addEventListener('change', pick);
        if (picker.files.length) pick();
        document.addEventListener('paste', e => {
            if (covered() || !e.clipboardData?.files.length) return;
            e.preventDefault();
            addFiles(Array.from(e.clipboardData.files));
        });
        for (const name of ['dragover', 'drop']) document.addEventListener(name, e => {
            if (!e.dataTransfer.types.includes('Files')) return;
            e.preventDefault();
            if (covered()) {
                form.classList.remove('dragging');
                return;
            }
            form.classList.toggle('dragging', name === 'dragover');
            if (name === 'drop') addFiles(Array.from(e.dataTransfer.files));
        });
        document.addEventListener('dragleave', e => {
            if (!e.relatedTarget) form.classList.remove('dragging');
        });
        text.addEventListener('input', () => { error(''); update(); });
        text.addEventListener('compositionstart', () => composing = true);
        text.addEventListener('compositionend', () => composing = false);
        text.addEventListener('keydown', e => {
            if (e.key !== 'Enter' || e.shiftKey || e.isComposing || composing || e.keyCode === 229) return;
            if (narrow.matches || window.matchMedia('(pointer: coarse)').matches) return;
            e.preventDefault();
            if (!e.repeat && !send.disabled) form.requestSubmit();
        });
        form.addEventListener('submit', async e => {
            e.preventDefault();
            if (busy || send.disabled || composing) return;
            const data = new FormData(form);
            data.delete('images[]');
            files.forEach(({file}) => data.append('images[]', file, file.name || 'screenshot.png'));
            busy = true;
            form.setAttribute('aria-busy', 'true');
            update();
            error('');
            let opening = false;
            try {
                const result = await fetch(form.action, {method: 'POST', body: data, headers: ajax});
                if (result.redirected || result.status === 403) {
                    error('登录状态已变化，请重新登录后再发送。');
                    return;
                }
                if ([422, 429].includes(result.status)) {
                    error(await result.text());
                    return;
                }
                if (!result.ok) throw new Error();
                const sent = await result.json();
                if (!sent?.key || (!stream && !sent.url)) throw new Error();
                // 等服务端确认后再清空，跳转新对话或加载回复时无需提示放弃草稿。
                form.elements.key.value = sent.key;
                text.value = '';
                files.length = 0;
                $('#previews').replaceChildren();
                update();
                if (!stream) {
                    // 详情加载途中按停止，仍能从这里打开已经发出的反馈。
                    const link = document.createElement('a');
                    link.href = sent.url;
                    link.textContent = '反馈已发送，查看对话';
                    const heading = document.createElement('h2');
                    heading.append(link);
                    form.before(heading);
                    form.hidden = true;
                    opening = true;
                    link.focus();
                    location.assign(link.href);
                    return;
                }
                // 对话内发送已经确认，拉取新消息不应锁住下一条输入。
                refresh(true);
            } catch {
                error('发送失败，内容已保留，请稍后重试。');
            } finally {
                // 跳转已经开始，此时重新解锁输入框会让新输入的内容随着页面切换丢失。
                if (!opening) {
                    busy = false;
                    form.removeAttribute('aria-busy');
                    update();
                    // 发送按钮禁用时可能失焦。等待期间已移到其他控件就保留用户选择。
                    if (document.activeElement === document.body || document.activeElement === send) {
                        text.focus({preventScroll: true});
                    }
                }
            }
        });
        update();
        if (!narrow.matches) text.focus({preventScroll: true});
    }
    bottom();
    document.fonts.ready.then(bottom);
    stream?.addEventListener('scroll', () => {
        following = stream.scrollHeight - stream.scrollTop - stream.clientHeight < 80;
        markRead();
    }, {passive: true});
    window.visualViewport?.addEventListener('resize', markRead);
    markRead();
    window.setInterval(refresh, 12000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
    window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });
})();
