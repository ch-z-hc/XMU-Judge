// 历史记录用语言名称，站内提交用语言 ID。只加载站内已有的词法规则。
const languages = {
    c: 'c_cpp', cpp: 'c_cpp', 'c++': 'c_cpp', 'g++': 'c_cpp', java: 'java',
    py: 'python', python: 'python', pypy: 'python',
    cs: 'csharp', csharp: 'csharp', 'c#': 'csharp', js: 'javascript', javascript: 'javascript',
    pas: 'pascal', pascal: 'pascal', hs: 'haskell', haskell: 'haskell', rb: 'ruby', ruby: 'ruby',
};

export async function highlight(code) {
    // 兼容 GNU C++23、cpp23、Python 3、py2 和 PyPy3 等显示名与标识符。
    const language = code.dataset.highlight.trim().toLowerCase().replace(/^gnu\s*/, '')
        .split(/\s+/, 1)[0].replace(/\d+(?:\.\d+)*$/, '');
    if (!Object.hasOwn(languages, language)) return;
    const syntax = languages[language];
    await import('./loj/self/vendor/tokenizer/monaco-tokenizer.js');
    await import(`./loj/self/vendor/tokenizer/definitions/${syntax}.js`);
    if (!code.isConnected) return;
    const ace = window.MonacoAceTokenizer;
    const Definition = ace?.[syntax + 'Definition']?.default;
    if (!Definition) return;
    const tokenizer = new ace.Tokenizer(new Definition().getRules());
    const source = code.textContent;
    const output = document.createDocumentFragment();
    let state = 'start';
    for (const [index, line] of source.split('\n').entries()) {
        if (index) output.append('\n');
        const parsed = tokenizer.getLineTokens(line, state);
        state = parsed.state;
        for (const token of parsed.tokens) {
            if (token.type === 'text' || token.type === 'identifier') {
                output.append(token.value);
                continue;
            }
            const span = document.createElement('span');
            span.className = token.type.split('.').map(part => 'hl-' + part).join(' ');
            span.textContent = token.value;
            output.append(span);
        }
    }
    if (output.textContent === source) code.replaceChildren(output);
}
