import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const dir = path.dirname(fileURLToPath(import.meta.url));
const root = path.dirname(dir);
const engineSrc = fs.readFileSync(path.join(root, 'extension/public/js/xmu-vp-engine.js'), 'utf8');
const mod = await import('data:text/javascript;base64,' + Buffer.from(engineSrc).toString('base64'));

test('CCPC 2026 厦门站按 CCPC26 门槛揭晓、封榜全显并在终榜解冻', () => {
  const raw = JSON.parse(
    fs.readFileSync(path.join(root, 'extension/public/data/vp/ccpc2026xiamen.srk.json'), 'utf8'),
  );
  const contest = mod.parseSrkContest(raw, 'ccpc2026xiamen');
  assert.equal(contest.duration, 18000);
  assert.equal(contest.freezeAt, 14400);
  assert.equal(contest.problems.length, 13);

  // 第 18 分钟：尚无题目达到 50 队通过，CCPC 模式下全部匿名；ICPC 模式下全部显示。
  const early = mod.computeScoreboard(contest, 1080);
  const earlyCcpc = mod.computeRevealLayout(contest, early, 1080, 'ccpc');
  const earlyIcpc = mod.computeRevealLayout(contest, early, 1080, 'icpc');
  assert.equal(earlyCcpc.visible.length, 0);
  assert.equal(earlyCcpc.hidden.length, 13);
  assert.equal(earlyIcpc.visible.length, 13);

  // 第 3 小时（10800s）：部分简单题已揭晓，难题仍匿名。
  const mid = mod.computeScoreboard(contest, 10800);
  const midCcpc = mod.computeRevealLayout(contest, mid, 10800, 'ccpc');
  assert.ok(midCcpc.visible.length > 0 && midCcpc.hidden.length > 0);

  // 封榜时刻（14400s）：CCPC 模式下全部揭晓，且存在待定提交。
  const frozenRows = mod.computeScoreboard(contest, 15000);
  const frozenCcpc = mod.computeRevealLayout(contest, frozenRows, 15000, 'ccpc');
  assert.equal(frozenCcpc.hidden.length, 0);
  assert.ok(frozenRows.some((r) => r.cells.some((c) => c.pending > 0)));

  // 终榜（18000s）：无 pending。
  const finalRows = mod.computeScoreboard(contest, 18000);
  assert.ok(finalRows.every((r) => r.cells.every((c) => c.pending === 0)));
});

test('校内赛回放数据按分钟显示且正确计算首解与封榜', () => {
  const contest = mod.parseSchoolReplay({
    title: 'Demo',
    duration: 18000,
    freezeAt: 14400,
    format: 'ccpc',
    penalty: 1200,
    compilePenalty: false,
    scoreInSeconds: false,
    solo: true,
    problems: [{ alias: 'A', title: 'P1', color: '#e85d57' }, { alias: 'B', title: 'P2', color: '#3589dc' }],
    teams: [
      { id: '1', name: 'Alice', school: '', official: true, own: false },
      { id: '2', name: 'Bob', school: '', official: true, own: false },
    ],
    events: [
      [0, 0, 600, 'WA'],
      [0, 0, 1200, 'AC'],
      [1, 1, 15000, 'AC'],
    ],
  });
  assert.equal(mod.formatScoreTime(1200, contest.scoreInSeconds), '20');
  const mid = mod.computeScoreboard(contest, 1200);
  assert.equal(mid[0].name, 'Alice');
  assert.equal(mid[0].cells[0].first, true);
  assert.equal(Math.floor(mid[0].penalty / 60), 40);

  const frozen = mod.computeScoreboard(contest, 15000);
  const bob = frozen.find((r) => r.name === 'Bob');
  assert.equal(bob.cells[1].pending, 1);
  assert.equal(bob.solved, 0);
});
