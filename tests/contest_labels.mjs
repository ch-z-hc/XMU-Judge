import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const source = fs.readFileSync(path.join(root, 'extension/public/js/xmu-contest-form.js'), 'utf8');
const match = source.match(/function nextLabel\(previous\)\s*\{[\s\S]*?\n    \}/);
assert.ok(match, 'xmu-contest-form.js 中未找到 nextLabel()');

const nextLabel = vm.runInNewContext(`(${match[0]})`);

test('nextLabel 与 XmuContestDraft::defaults 编号规则一致', () => {
    const cases = [
        ['', 'A'],
        ['A', 'B'],
        ['Z', 'AA'],
        ['AZ', 'BA'],
        ['ZZ', 'AAA'],
        ['a', 'b'],
        ['z', 'aa'],
        ['Q1', 'Q2'],
        ['Q9', 'Q10'],
        ['Q09', 'Q10'],
        ['Q99', 'Q100'],
        ['P-', 'P-1'],
        ['P_1', 'P_2'],
    ];
    for (const [input, expected] of cases) {
        assert.equal(nextLabel(input), expected, `nextLabel(${JSON.stringify(input)})`);
    }
});
