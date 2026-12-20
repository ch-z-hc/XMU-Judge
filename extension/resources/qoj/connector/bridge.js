importScripts('key.js');

chrome.runtime.onMessage.addListener((data, sender, reply) => {
    if (sender.id !== chrome.runtime.id || sender.frameId !== 0 ||
        !/^https:\/\/qoj\.ac\/(?:\?[^#]*)?(?:#.*)?$/.test(sender.url)) return;
    const path = data.id ? 'reply' : 'poll';
    fetch('http://127.0.0.1:3128/' + path, {
        method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error',
        headers: {'Content-Type': 'application/json', 'X-Reader': readerKey},
        body: JSON.stringify(data), signal: AbortSignal.timeout(18000)
    }).then(r => r.json()).then(reply, () => reply(null));
    return true;
});
