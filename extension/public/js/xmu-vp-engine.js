// 共享榜单回放与 CCPC26 匿名题揭晓计算核心（兼容 RankLand SRK 与校内赛回放数据）。
const UNITS = { ms: 0.001, s: 1, min: 60, h: 3600, d: 86400 };
const SIMULTANEOUS = { FB: 1, AC: 2, '?': 3 };
const DEFAULT_EXEMPT = ['AC', 'FB', '?', 'NOUT', 'CE', 'UKE', null];
const DEFAULT_CCPC_REVEAL = {
  count: 50,
  ratio: 0.2,
  rounding: 'floor',
  denominator: 'all',
  includeOfficialOnly: false,
};

const toSeconds = ([value, unit]) => value * (UNITS[unit] ?? 1);
const compareRawRuns = (a, b) =>
  a.time - b.time || (SIMULTANEOUS[a.result] ?? 0) - (SIMULTANEOUS[b.result] ?? 0);
const localText = (value) =>
  typeof value === 'string' ? value : (value?.fallback ?? '');

export const ccpcThreshold = (raw) =>
  raw.sorter?.config?.extendedAlgorithms?.find(
    (item) => item.algorithm === 'CCPC26',
  )?.config?.problemRevealAcceptedThreshold ?? null;

export function parseSrkContest(raw, id, referenceReveal = DEFAULT_CCPC_REVEAL) {
  if (raw.sorter?.algorithm !== 'ICPC') {
    throw new Error('仅支持 ICPC 排序器。');
  }
  const cfg = raw.sorter.config ?? {};
  const duration = toSeconds(raw.contest.duration);
  const eventTimes = new Set();
  const teams = raw.rows.map(({ user, statuses }, sourceIndex) => {
    const runs = raw.problems.map((_, index) => {
      const solutions = statuses[index]?.solutions ?? [];
      return solutions
        .map((s) => {
          const time = toSeconds(s.time);
          if (!Number.isFinite(time) || time < 0) return null;
          eventTimes.add(time);
          return { time, result: s.result };
        })
        .filter(Boolean)
        .sort(compareRawRuns);
    });
    return {
      id: String(user.id ?? sourceIndex),
      name: localText(user.name),
      school: localText(user.organization),
      official: user.official !== false,
      own: false,
      runs,
      sourceIndex,
    };
  });
  return {
    id,
    title: localText(raw.contest.title),
    startAt: raw.contest.startAt ?? '',
    duration,
    freezeAt: Math.max(0, duration - 3600),
    solo: false,
    scoreInSeconds: false,
    problems: raw.problems.map((p, i) => ({
      alias: p.alias ?? String.fromCharCode(65 + i),
      title: localText(p.title),
      color: p.style?.backgroundColor ?? '',
    })),
    teams,
    times: [...eventTimes].sort((a, b) => a - b),
    rule: {
      penalty: toSeconds(cfg.penalty ?? [20, 'min']),
      exempt: new Set(cfg.noPenaltyResults ?? DEFAULT_EXEMPT),
      timeUnit: UNITS[cfg.timePrecision ?? 'ms'] ?? 0.001,
      timeRound: Math[cfg.timeRounding ?? 'floor'] ?? Math.floor,
      rankUnit: UNITS[cfg.rankingTimePrecision ?? 'ms'] ?? 0.001,
      rankRound: Math[cfg.rankingTimeRounding ?? 'floor'] ?? Math.floor,
    },
    reveal: ccpcThreshold(raw),
    referenceReveal: referenceReveal ?? DEFAULT_CCPC_REVEAL,
  };
}

export function parseSchoolReplay(payload) {
  const duration = Math.max(1, Number(payload.duration) || 1);
  const freezeAt = Math.max(0, Math.min(duration, Number(payload.freezeAt ?? duration)));
  const probCount = (payload.problems || []).length;
  const teamRuns = (payload.teams || []).map(() =>
    Array.from({ length: probCount }, () => []),
  );
  const eventTimes = new Set();
  for (const [ti, pi, time, result] of payload.events || []) {
    if (!teamRuns[ti] || !teamRuns[ti][pi]) continue;
    const t = Math.max(0, Number(time));
    eventTimes.add(t);
    teamRuns[ti][pi].push({ time: t, result });
  }
  for (const runs of teamRuns) {
    for (const list of runs) list.sort(compareRawRuns);
  }
  const exempt = new Set(payload.compilePenalty ? ['AC', 'FB', '?'] : DEFAULT_EXEMPT);
  const unit = payload.scoreInSeconds ? 1 : 60;
  return {
    id: 'school',
    title: payload.title || '',
    duration,
    freezeAt,
    solo: Boolean(payload.solo),
    scoreInSeconds: Boolean(payload.scoreInSeconds),
    problems: (payload.problems || []).map((p, i) => ({
      alias: p.alias ?? String.fromCharCode(65 + i),
      title: p.title ?? '',
      color: p.color ?? '#ffffff',
    })),
    teams: (payload.teams || []).map((t, sourceIndex) => ({
      id: String(t.id ?? sourceIndex),
      name: t.name ?? '',
      school: t.school ?? '',
      official: t.official !== false,
      own: Boolean(t.own),
      runs: teamRuns[sourceIndex],
      sourceIndex,
    })),
    times: [...eventTimes].sort((a, b) => a - b),
    rule: {
      penalty: Number(payload.penalty) || 1200,
      exempt,
      timeUnit: unit,
      timeRound: Math.floor,
      rankUnit: unit,
      rankRound: Math.floor,
    },
    reveal: null,
    referenceReveal: DEFAULT_CCPC_REVEAL,
  };
}

export function isFrozenAt(contest, t) {
  return contest.freezeAt < contest.duration && t >= contest.freezeAt && t < contest.duration;
}

function scoreProblem(sortedRuns, t, contest, own) {
  const maskedFrom = !own && isFrozenAt(contest, t) ? contest.freezeAt : Infinity;
  let attempts = 0;
  let pending = 0;
  let wrong = 0;
  let last = null;
  let result = null;
  for (const run of sortedRuns) {
    if (run.time > t) break;
    attempts++;
    if (run.time >= maskedFrom) {
      pending++;
      continue;
    }
    last = run.time;
    result = run.result;
    if (result === 'AC' || result === 'FB') {
      const { rule } = contest;
      const credit = rule.timeRound(last / rule.timeUnit) * rule.timeUnit;
      return {
        accepted: last,
        last,
        attempts,
        pending,
        wrong,
        result: 'AC',
        penalty: credit + wrong * rule.penalty,
        first: false,
      };
    }
    if (!contest.rule.exempt.has(result)) wrong++;
  }
  return { accepted: null, last, attempts, pending, wrong, result, penalty: 0, first: false };
}

export function computeScoreboard(contest, t) {
  const firstSolve = new Array(contest.problems.length).fill(Infinity);
  const rows = contest.teams.map(({ runs, ...team }) => {
    const cells = runs.map((run, pi) => {
      const cell = scoreProblem(run, t, contest, team.own);
      if (team.official && cell.accepted !== null && cell.accepted < firstSolve[pi]) {
        firstSolve[pi] = cell.accepted;
      }
      return cell;
    });
    const solved = cells.filter((c) => c.accepted !== null).length;
    const penalty = cells.reduce((sum, c) => sum + c.penalty, 0);
    const rankTime = contest.rule.rankRound(penalty / contest.rule.rankUnit);
    return { ...team, cells, solved, penalty, rankTime };
  });

  // 标记首解（仅正式队可获首解）。
  for (const row of rows) {
    if (!row.official) continue;
    row.cells.forEach((cell, pi) => {
      if (cell.accepted !== null && cell.accepted === firstSolve[pi]) {
        cell.first = true;
      }
    });
  }

  const compare = (a, b) => b.solved - a.solved || a.rankTime - b.rankTime;
  rows.sort(
    (a, b) =>
      compare(a, b) ||
      (t >= contest.duration
        ? a.sourceIndex - b.sourceIndex
        : a.name.localeCompare(b.name, 'zh-CN')),
  );

  let officialAhead = 0;
  let officialPlace = 1;
  let prevKey = null;
  let officialCount = 0;
  let prevOfficial = null;
  const hasOfficial = rows.some((r) => r.official);
  for (const [i, row] of rows.entries()) {
    const key = `${row.solved}:${row.rankTime}`;
    row.overall = i && compare(row, rows[i - 1]) === 0 ? rows[i - 1].overall : i + 1;
    if (key !== prevKey) {
      officialPlace = officialAhead + 1;
      prevKey = key;
    }
    if (row.official) {
      officialCount++;
      row.rank =
        prevOfficial && compare(row, prevOfficial) === 0
          ? prevOfficial.rank
          : officialCount;
      prevOfficial = row;
      officialAhead++;
    } else {
      row.rank = hasOfficial ? officialPlace : row.overall;
    }
  }
  return rows;
}

export function computeRevealLayout(contest, rows, t, mode) {
  const threshold = mode === 'ccpc' ? (contest.reveal ?? contest.referenceReveal) : null;
  if (!threshold || t >= contest.freezeAt) {
    return { visible: contest.problems.map((_, i) => i), hidden: [] };
  }
  const eligible = threshold.includeOfficialOnly ? rows.filter((r) => r.official) : rows;
  const denominator = eligible.filter((r) => {
    if (threshold.denominator === 'submitted') return r.cells.some((c) => c.attempts);
    if (threshold.denominator === 'scored') return r.solved > 0;
    return true;
  }).length;
  const roundFn = Math[threshold.rounding ?? 'floor'] ?? Math.floor;
  let ratioCount = roundFn(denominator * (threshold.ratio ?? 0.2));
  if (denominator > 0 && ratioCount < 1 && contest.id === 'school') {
    ratioCount = 1;
  }
  const visible = [];
  const hidden = [];
  contest.problems.forEach((_, i) => {
    const accepted = eligible.reduce((n, r) => n + Number(r.cells[i].accepted !== null), 0);
    if (accepted >= threshold.count || accepted >= ratioCount) visible.push(i);
    else hidden.push(i);
  });
  return { visible, hidden };
}

export function rowOrder(layout, cells) {
  const group = (c) => (c.accepted !== null ? 0 : c.attempts ? 1 : 2);
  return [
    ...layout.visible,
    ...[...layout.hidden].sort((a, b) => {
      const x = cells[a];
      const y = cells[b];
      return group(x) - group(y) || (x.last ?? 0) - (y.last ?? 0) || a - b;
    }),
  ];
}

export function eventIndex(times, t) {
  let lo = 0;
  let hi = times.length;
  while (lo < hi) {
    const mid = (lo + hi) >>> 1;
    if (times[mid] <= t) lo = mid + 1;
    else hi = mid;
  }
  return lo;
}

export function formatClock(seconds) {
  const n = Math.max(0, Math.floor(seconds));
  const h = Math.floor(n / 3600);
  const m = Math.floor(n / 60) % 60;
  const s = n % 60;
  return [h, m, s].map((v) => String(v).padStart(2, '0')).join(':');
}

export function formatScoreTime(seconds, inSeconds = false) {
  const n = Math.max(0, Math.floor(seconds));
  if (!inSeconds) return String(Math.floor(n / 60));
  const h = Math.floor(n / 3600);
  const m = Math.floor(n / 60) % 60;
  const s = n % 60;
  return `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
}
