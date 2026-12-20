// 仅在两个顶层标签页之间转发。会话存储中只记录最近打开的 QOJ 首页标签编号。
chrome.runtime.onMessage.addListener((msg, sender, reply) => {
    if (sender.id !== chrome.runtime.id || !sender.tab || sender.frameId !== 0) return;
    const url = new URL(sender.url);
    const key = sender.tab.incognito ? 'privateHome' : 'home';
    if (url.origin === 'https://qoj.ac' && url.pathname === '/' && msg.type === 'home') {
        chrome.storage.session.set({[key]: sender.tab.id}).then(() => reply(true));
        return true;
    }
    if (!['https://xmuxcpc.cn', 'http://127.0.0.1:3188', 'http://localhost:3188'].includes(url.origin)
        || url.pathname !== '/p/qoj' || !['status', 'verify', 'read'].includes(msg.type)) return;
    if (msg.type === 'read' && !/^(problem|contest)\/[1-9]\d{0,7}$/.test(msg.source)) return;
    chrome.storage.session.get(key).then(data => {
        if (data[key] == null) return {status: 'closed'};
        return chrome.tabs.sendMessage(data[key], {type: msg.type, source: msg.source, page: msg.page}, {frameId: 0});
    }).then(reply, () => reply({status: 'closed'}));
    return true;
});
