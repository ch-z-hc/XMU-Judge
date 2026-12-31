// Monaco 的语法规则需要不带 # 的十六进制值，编辑器界面直接使用站内色阶。
(() => {
    const palette = getComputedStyle(document.documentElement);
    const color = name => palette.getPropertyValue('--' + name).trim();
    const hex = name => color(name).slice(1);
    const syntax = {
        'slate-11': [
            'comment', 'keyword.operator.class', 'constant.other', 'source.php.embedded.line',
        ],
        'red-11': [
            'variable', 'support.other.variable', 'string.other.link', 'string.regexp',
            'entity.name.tag', 'entity.other.attribute-name', 'meta.tag', 'declaration.tag', 'regexp',
            'tag',
        ],
        'orange-11': [
            'constant.numeric', 'constant.language', 'support.constant', 'constant.character',
            'variable.parameter', 'punctuation.section.embedded', 'keyword.other.unit', 'number',
            'number.float', 'number.hex', 'number.binary', 'number.octal',
        ],
        'amber-11': [
            'entity.name.class', 'entity.name.type.class', 'support.type', 'support.class', 'type',
            'type.identifier',
        ],
        'lime-11': [
            'string', 'constant.other.symbol', 'entity.other.inherited-class', 'markup.heading',
        ],
        'teal-11': [
            'keyword.operator', 'constant.other.color', 'operator', 'delimiter',
        ],
        'blue-11': [
            'entity.name.function', 'meta.function-call', 'support.function',
            'keyword.other.special-method', 'meta.block-level', 'function',
        ],
        'purple-11': [
            'keyword', 'storage', 'storage.type', 'predefined',
        ],
    };
    const rules = [
        {token: '', foreground: hex('slate-12'), background: hex('xmu-white')},
        {token: 'meta.separator', foreground: hex('xmu-white'), background: hex('xmu-primary')},
        {token: 'invalid', foreground: hex('xmu-white'), background: hex('red-11')},
    ];
    for (const [name, tokens] of Object.entries(syntax)) {
        const foreground = hex(name);
        for (const token of tokens) rules.push({token, foreground});
    }
    monaco.editor.defineTheme('tomorrow', {
        base: 'vs',
        inherit: false,
        rules,
        colors: {
            'editor.foreground': color('slate-12'),
            'editor.background': color('xmu-white'),
            'editor.selectionBackground': color('blue-5'),
            'editor.inactiveSelectionBackground': color('slate-4'),
            'editor.selectionHighlightBackground': color('blue-3'),
            'editor.lineHighlightBackground': color('slate-2'),
            'editor.lineHighlightBorder': color('slate-2'),
            'editorCursor.foreground': color('slate-12'),
            'editorWhitespace.foreground': color('slate-7'),
            'editorLineNumber.foreground': color('slate-11'),
            'editorLineNumber.activeForeground': color('slate-12'),
            'editorIndentGuide.background': color('slate-5'),
            'editorIndentGuide.activeBackground': color('slate-8'),
            'editorWidget.background': color('xmu-white'),
            'editorWidget.border': color('slate-7'),
            'editorSuggestWidget.selectedBackground': color('blue-4'),
            'editorSuggestWidget.highlightForeground': color('blue-11'),
            'editorBracketMatch.background': color('blue-4'),
            'editorBracketMatch.border': color('blue-7'),
            'editor.findMatchBackground': color('amber-5'),
            'editor.findMatchHighlightBackground': color('amber-3'),
            'editorError.foreground': color('red-11'),
            'editorWarning.foreground': color('amber-11'),
        },
    });
})();
