import {
  parseSrkContest,
  parseSchoolReplay,
  computeScoreboard,
  computeRevealLayout,
  rowOrder,
  isFrozenAt,
  eventIndex,
  formatClock,
  formatScoreTime,
} from './xmu-vp-engine.js';

const PAGE_SIZE = 100;
const REPLAY_SPEED = 1; // 按 1x 实时一秒一秒推进。
const BALLOON_PALETTE = [
  '#e85d57', '#3589dc', '#e8b72f', '#43b988', '#9464cc', '#ed872f',
  '#44bbcf', '#e270a0', '#7ca737', '#4258a6', '#846348', '#d4507a',
  '#2a9d8f', '#6c757d', '#c75c5c', '#4f86c6',
];

function esc(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function badgeContrast(hex) {
  const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim());
  if (!m) return '#212529';
  const n = parseInt(m[1], 16);
  const r = (n >> 16) & 255;
  const g = (n >> 8) & 255;
  const b = n & 255;
  return (r * 299 + g * 587 + b * 114) / 1000 >= 155 ? '#212529' : '#ffffff';
}

function problemBadgeHtml(problem, index) {
  const bg = problem.color || BALLOON_PALETTE[index % BALLOON_PALETTE.length];
  const fg = badgeContrast(bg);
  return `<span class="badge problem-badge" style="background-color:${esc(bg)};min-width:28px;border:1px solid rgba(0,0,0,.15);"><span style="color:${fg};">${esc(problem.alias)}</span></span>`;
}

function renderCellContent(cell, contest) {
  if (!cell.attempts) return '';
  let cls = 'score_incorrect';
  let top = '&nbsp;';
  let sub = '';
  if (cell.accepted !== null) {
    cls = cell.first ? 'score_correct score_first' : 'score_correct';
    top = esc(formatScoreTime(cell.accepted, contest.scoreInSeconds));
    sub = `${cell.attempts} ${cell.attempts === 1 ? 'try' : 'tries'}`;
  } else if (cell.pending > 0) {
    cls = 'score_pending';
    const known = cell.attempts - cell.pending;
    top = esc(known > 0 ? `${known} + ${cell.pending}` : `${cell.pending}`);
    sub = 'pending';
  } else {
    sub = `${cell.attempts} ${cell.attempts === 1 ? 'try' : 'tries'}`;
  }
  return `<a><div class="${cls}">${top}<span>${esc(sub)}</span></div></a>`;
}

function renderMobileCell(cell, label, anon, contest) {
  let cls = 'score_neutral';
  let title = `${anon ? '未揭晓题目' : 'Problem ' + label}, Untried`;
  if (cell.accepted !== null) {
    cls = cell.first ? 'score_correct score_first' : 'score_correct';
    const t = contest.scoreInSeconds
      ? formatScoreTime(cell.accepted, true)
      : `${Math.floor(cell.accepted / 60)} min`;
    title = `${anon ? '未揭晓题目' : 'Problem ' + label}, ${cell.first ? 'First solve' : 'Solved'} at ${t}`;
  } else if (cell.pending > 0) {
    cls = 'score_pending';
    title = `${anon ? '未揭晓题目' : 'Problem ' + label}, ${cell.pending} pending`;
  } else if (cell.attempts > 0) {
    cls = 'score_incorrect';
    title = `${anon ? '未揭晓题目' : 'Problem ' + label}, Rejected`;
  }
  return `<span class="${cls}" title="${esc(title)}">${esc(label)}</span>`;
}

function renderDomjudgeBoard(contest, allRows, displayRows, layout, options = {}) {
  const showSchools = Boolean(options.showSchools);
  const avatars = options.avatars || null;
  const hasAvatarCol = Boolean(avatars && avatars.size > 0);
  const nameLabel = contest.solo ? 'name' : 'team';
  const visibleCount = layout.visible.length;
  const hiddenCount = layout.hidden.length;
  const totalCols = contest.problems.length;
  const isDesktop = window.matchMedia('(min-width: 768px)').matches;

  if (!isDesktop) {
    let mobileRows = '';
    let mPrevRank = null;
    for (const row of displayRows) {
      const rankText = row.official
        ? (row.rank === mPrevRank ? '' : String(row.rank))
        : `*${row.rank}`;
      if (row.official) mPrevRank = row.rank;
      const order = rowOrder(layout, row.cells);
      let tiles = '';
      order.forEach((pi, colIdx) => {
        const anon = colIdx >= visibleCount;
        const label = anon
          ? (colIdx === visibleCount ? '?' : `?${colIdx - visibleCount + 1}`)
          : contest.problems[pi].alias;
        tiles += renderMobileCell(row.cells[pi], label, anon, contest);
      });
      const penaltyText = contest.scoreInSeconds
        ? formatScoreTime(row.penalty, true)
        : String(Math.floor(row.penalty / 60));
      const univHtml = showSchools && row.school
        ? `<span class="univ forceWidth">${esc(row.school)}</span>`
        : '';
      mobileRows += `<tr class="${row.own ? 'scorethisisme' : ''}">
        <td class="scorepl rank" rowspan="2">${esc(rankText)}</td>
        <td class="scoretn"><a><span class="forceWidth">${esc(row.name)}</span>${univHtml}</a></td>
        <td class="scorenc">${row.solved}</td>
        <td class="scorett">${esc(penaltyText)}</td>
      </tr>
      <tr class="xmu-mobile-results" style="height:32px;">
        <td colspan="3"><span class="xmu-grid" style="--problem-count:${totalCols}">${tiles}</span></td>
      </tr>`;
    }
    return `<table class="scoreboard mobile-scoreboard center xmu-board">
      <colgroup><col id="scorerankmobile"/><col id="scoreteamnamemobile"/></colgroup>
      <colgroup><col id="scoresolvmobile"/><col id="scoretotalmobile"/></colgroup>
      <thead><tr class="scoreheader">
        <th scope="col">rank</th>
        <th class="xmu-name-col" scope="col">${nameLabel}</th>
        <th scope="col" colspan="2">score</th>
      </tr></thead>
      <tbody>${mobileRows}</tbody>
    </table>`;
  }

  const stats = contest.problems.map(() => ({ ac: 0, wa: 0, pending: 0, firstMin: null }));
  let totalSolved = 0;
  for (const row of allRows) {
    totalSolved += row.solved;
    row.cells.forEach((cell, pi) => {
      if (cell.accepted !== null) {
        stats[pi].ac += 1;
        stats[pi].wa += cell.wrong;
        const m = Math.floor(cell.accepted / 60);
        if (stats[pi].firstMin === null || m < stats[pi].firstMin) stats[pi].firstMin = m;
      } else {
        stats[pi].wa += cell.attempts - cell.pending;
        stats[pi].pending += cell.pending;
      }
    });
  }

  let headProblems = '';
  for (const pi of layout.visible) {
    const p = contest.problems[pi];
    headProblems += `<th scope="col" title="${esc(p.title || p.alias)}"><a>${problemBadgeHtml(p, pi)}</a></th>`;
  }
  for (let hi = 0; hi < hiddenCount; hi++) {
    const divCls = hi === 0 && visibleCount > 0 ? ' xmu-ccpc-divider' : '';
    const label = hi === 0 ? '?' : `?${hi + 1}`;
    headProblems += `<th scope="col" class="xmu-ccpc-anon${divCls}" title="未揭晓题目"><span class="badge problem-badge xmu-ccpc-badge">${label}</span></th>`;
  }

  let bodyRows = '';
  let prevRank = null;
  for (const row of displayRows) {
    const rankText = row.official
      ? (row.rank === prevRank ? '' : String(row.rank))
      : `*${row.rank}`;
    if (row.official) prevRank = row.rank;
    const rowCls = row.own ? 'scorethisisme' : '';
    const order = rowOrder(layout, row.cells);
    let cellsHtml = '';
    order.forEach((pi, colIdx) => {
      const anon = colIdx >= visibleCount;
      const divCls = anon && colIdx === visibleCount && visibleCount > 0 ? ' xmu-ccpc-divider' : '';
      const anonCls = anon ? ' xmu-ccpc-anon' : '';
      cellsHtml += `<td class="score_cell${anonCls}${divCls}">${renderCellContent(row.cells[pi], contest)}</td>`;
    });
    const penaltyText = contest.scoreInSeconds
      ? formatScoreTime(row.penalty, true)
      : String(Math.floor(row.penalty / 60));
    const univHtml = showSchools && row.school
      ? `<span class="univ forceWidth">${esc(row.school)}</span>`
      : '';
    const avatarTd = hasAvatarCol
      ? `<td class="scoreaf">${avatars.get(String(row.id)) || ''}</td>`
      : '';
    bodyRows += `<tr class="${rowCls}">
      <td class="scorepl rank">${esc(rankText)}</td>
      ${avatarTd}
      <td class="scoretn"><a><span class="forceWidth">${esc(row.name)}</span>${univHtml}</a></td>
      <td class="scorenc">${row.solved}</td>
      <td class="scorett">${esc(penaltyText)}</td>
      ${cellsHtml}
    </tr>`;
  }

  let summaryProblems = '';
  for (const pi of layout.visible) {
    const s = stats[pi];
    const firstStr = s.firstMin !== null ? `${s.firstMin}min` : 'n/a';
    summaryProblems += `<td style="text-align:left;"><a>
      <i class="fas fa-thumbs-up fa-fw" aria-hidden="true"></i><span class="submcorrect">${s.ac}</span><br/>
      <i class="fas fa-thumbs-down fa-fw" aria-hidden="true"></i><span class="submreject">${s.wa}</span><br/>
      <i class="fas fa-question-circle fa-fw" aria-hidden="true"></i><span class="submpend">${s.pending}</span><br/>
      <i class="fas fa-clock fa-fw" aria-hidden="true"></i><span>${firstStr}</span>
    </a></td>`;
  }
  for (let hi = 0; hi < hiddenCount; hi++) {
    const divCls = hi === 0 && visibleCount > 0 ? ' xmu-ccpc-divider' : '';
    summaryProblems += `<td class="xmu-ccpc-anon${divCls}"></td>`;
  }

  const teamColspan = hasAvatarCol ? 2 : 1;
  const summaryColspan = hasAvatarCol ? 3 : 2;
  const avatarCol = hasAvatarCol ? '<col id="scoreflags"/>' : '';

  return `<div class="table-responsive-xl"><table class="scoreboard desktop-scoreboard center xmu-board">
    <colgroup><col id="scorerank"/>${avatarCol}<col id="scoreteamname"/></colgroup>
    <colgroup><col id="scoresolv"/><col id="scoretotal"/></colgroup>
    <colgroup>${'<col class="scoreprob"/>'.repeat(totalCols)}</colgroup>
    <thead><tr class="scoreheader">
      <th scope="col">rank</th>
      <th class="xmu-name-col" scope="col" colspan="${teamColspan}">${nameLabel}</th>
      <th scope="col" colspan="2" title="# solved / penalty time">score</th>
      ${headProblems}
    </tr></thead>
    <tbody>
      ${bodyRows}
      <tr class="scoresummary">
        <td class="scoresummary" title="Summary" colspan="${summaryColspan}">Summary</td>
        <td class="scorenc" title="total solved">${totalSolved}</td>
        <td></td>
        ${summaryProblems}
      </tr>
    </tbody>
  </table></div>`;
}

// 在 DOMjudge 原生时钟旁插入极简播放/暂停图标按钮。
function mountPlayButton(initialPlaying, onToggle) {
  const clockWrap = document.getElementById('timeleft')?.closest('.navbar-text');
  if (!clockWrap) return null;
  let btn = clockWrap.querySelector('#xmu-replay-toggle');
  if (!btn) {
    btn = document.createElement('button');
    btn.type = 'button';
    btn.id = 'xmu-replay-toggle';
    btn.className = 'xmu-replay-toggle';
    clockWrap.prepend(btn);
  }
  const render = (playing) => {
    btn.innerHTML = playing
      ? '<i class="fas fa-pause" aria-hidden="true"></i>'
      : '<i class="fas fa-play" aria-hidden="true"></i>';
    btn.title = playing ? '暂停回放' : '自动回放';
    btn.setAttribute('aria-label', btn.title);
    btn.setAttribute('aria-pressed', playing ? 'true' : 'false');
  };
  render(initialPlaying);
  btn.addEventListener('click', () => onToggle());
  return { setPlaying: render };
}

function attachScrubber(barEl, duration, freezeAt, initialTime, { onPreview, onCommit }) {
  barEl.setAttribute('role', 'slider');
  barEl.setAttribute('tabindex', '0');
  barEl.setAttribute('aria-label', '拖动进度条回放榜单');
  barEl.setAttribute('aria-valuemin', '0');
  barEl.setAttribute('aria-valuemax', String(duration));

  const fill = barEl.querySelector('.progress-bar');
  let freezeBand = barEl.querySelector('.xmu-scrub-freeze');
  if (!freezeBand && freezeAt < duration) {
    freezeBand = document.createElement('div');
    freezeBand.className = 'xmu-scrub-freeze';
    freezeBand.style.width = `${(100 * (duration - freezeAt)) / duration}%`;
    barEl.appendChild(freezeBand);
  }
  let thumb = barEl.querySelector('.xmu-scrub-thumb');
  if (!thumb) {
    thumb = document.createElement('div');
    thumb.className = 'xmu-scrub-thumb';
    barEl.appendChild(thumb);
  }

  let current = Math.max(0, Math.min(duration, initialTime));
  let dragging = false;
  let rafId = 0;
  let lastRenderAt = 0;

  function renderPos(sec) {
    current = Math.max(0, Math.min(duration, Math.round(sec)));
    const pct = duration > 0 ? (100 * current) / duration : 100;
    if (fill) {
      fill.style.width = `${pct.toFixed(3)}%`;
      fill.setAttribute('aria-valuenow', pct.toFixed(1));
    }
    thumb.style.left = `${pct.toFixed(3)}%`;
    const frozen = freezeAt < duration && current >= freezeAt && current < duration;
    const text = frozen ? `${formatClock(current)} (frozen)` : formatClock(current);
    barEl.setAttribute('aria-valuenow', String(current));
    barEl.setAttribute('aria-valuetext', text);
    barEl.title = text;
  }

  function timeFromClientX(clientX) {
    const rect = barEl.getBoundingClientRect();
    if (rect.width <= 0) return current;
    const ratio = Math.max(0, Math.min(1, (clientX - rect.left) / rect.width));
    return Math.round(ratio * duration);
  }

  function scheduleBoardUpdate(immediate = false) {
    if (immediate) {
      if (rafId) { cancelAnimationFrame(rafId); rafId = 0; }
      lastRenderAt = performance.now();
      onCommit(current);
      return;
    }
    if (rafId) return;
    rafId = requestAnimationFrame((now) => {
      rafId = 0;
      if (now - lastRenderAt >= 75) {
        lastRenderAt = now;
        onCommit(current);
      } else {
        rafId = requestAnimationFrame(() => {
          rafId = 0;
          lastRenderAt = performance.now();
          onCommit(current);
        });
      }
    });
  }

  barEl.addEventListener('pointerdown', (e) => {
    if (e.button !== 0 && e.pointerType === 'mouse') return;
    dragging = true;
    barEl.classList.add('is-dragging');
    barEl.setPointerCapture?.(e.pointerId);
    const next = timeFromClientX(e.clientX);
    renderPos(next);
    onPreview?.(current);
    scheduleBoardUpdate(false);
  });
  barEl.addEventListener('pointermove', (e) => {
    if (!dragging) return;
    const next = timeFromClientX(e.clientX);
    if (next === current) return;
    renderPos(next);
    onPreview?.(current);
    scheduleBoardUpdate(false);
  });
  const endDrag = () => {
    if (!dragging) return;
    dragging = false;
    barEl.classList.remove('is-dragging');
    scheduleBoardUpdate(true);
  };
  barEl.addEventListener('pointerup', endDrag);
  barEl.addEventListener('pointercancel', endDrag);
  barEl.addEventListener('keydown', (e) => {
    const step = e.shiftKey ? 600 : 60;
    let next = null;
    if (e.key === 'ArrowLeft') next = current - step;
    else if (e.key === 'ArrowRight') next = current + step;
    else if (e.key === 'Home') next = 0;
    else if (e.key === 'End') next = duration;
    if (next === null) return;
    e.preventDefault();
    renderPos(next);
    onPreview?.(current);
    scheduleBoardUpdate(true);
  });

  renderPos(current);
  return {
    setTime(sec) { renderPos(sec); },
    getTime() { return current; },
  };
}

// 1. 校内已结束比赛：顶部进度条拖动回放 + 播放/暂停自动滚榜。
function initSchoolReplay(barEl) {
  const replayUrl = barEl.dataset.replayUrl;
  const duration = Math.max(1, Number(barEl.dataset.duration) || 18000);
  const freezeAt = Math.max(0, Math.min(duration, Number(barEl.dataset.freezeAt ?? duration)));
  const boardContainer = document.querySelector('[data-ajax-refresh-target]');
  if (!replayUrl || !boardContainer) return;

  const originalHtml = boardContainer._xmuFinalHtml || boardContainer.innerHTML;
  const avatars = new Map();
  for (const tr of boardContainer.querySelectorAll('table.desktop-scoreboard tbody tr[data-team-id]')) {
    const td = tr.querySelector('td.scoreaf');
    if (td && td.innerHTML.trim()) {
      avatars.set(tr.getAttribute('data-team-id'), td.innerHTML);
    }
  }
  const origCard = boardContainer.querySelector('.card')?.cloneNode(true) || null;
  const timerEl = document.getElementById('timeleft');
  const originalTimerText = timerEl?.textContent ?? '';
  const origUpdateClock = window.updateClock;
  let pendingTime = duration;
  if (typeof origUpdateClock === 'function') {
    window.updateClock = function (...args) {
      if (pendingTime < duration) return;
      return origUpdateClock.apply(this, args);
    };
  }
  let contest = null;
  let format = barEl.dataset.format || 'icpc';
  let loading = null;
  let lastKey = 'final';
  let playing = false;
  let playTimer = 0;
  let playAnchorMs = 0;
  let playAnchorSec = duration;

  async function ensureData() {
    if (contest) return contest;
    if (!loading) {
      loading = fetch(replayUrl, { credentials: 'same-origin' })
        .then((r) => {
          if (!r.ok) throw new Error(`HTTP ${r.status}`);
          return r.json();
        })
        .then((payload) => {
          contest = parseSchoolReplay(payload);
          format = payload.format || format;
          return contest;
        });
    }
    return loading;
  }

  function updateClockText(t) {
    if (timerEl) {
      timerEl.textContent = t >= duration ? originalTimerText : formatClock(t);
    }
    const ct = boardContainer.querySelector('#contesttimer');
    if (ct && t < duration) {
      const frozen = freezeAt < duration && t >= freezeAt;
      ct.textContent = frozen ? `${formatClock(t)} · frozen` : formatClock(t);
    }
  }

  function renderAt(t, force = false) {
    pendingTime = Math.max(0, Math.min(duration, Math.round(t)));
    if (pendingTime < duration && typeof boardContainer._xmuFinishResolve === 'function') {
      boardContainer._xmuFinishResolve();
    }
    updateClockText(pendingTime);
    if (pendingTime >= duration) {
      if (lastKey !== 'final') {
        boardContainer.innerHTML = originalHtml;
        if (timerEl) timerEl.textContent = originalTimerText;
        lastKey = 'final';
      }
      return;
    }
    ensureData()
      .then((c) => {
        const target = pendingTime;
        if (target >= duration) return;
        const frozen = isFrozenAt(c, target);
        const vpKey = window.matchMedia('(min-width: 768px)').matches ? 'd' : 'm';
        const key = `${eventIndex(c.times, target)}/${frozen}/${format}/${vpKey}`;
        if (!force && key === lastKey) return;
        lastKey = key;
        const rows = computeScoreboard(c, target);
        const layout = computeRevealLayout(c, rows, target, format);
        const headerClone = origCard ? origCard.cloneNode(true) : null;
        if (headerClone) {
          const ct = headerClone.querySelector('#contesttimer');
          if (ct) ct.textContent = frozen ? `${formatClock(target)} · frozen` : formatClock(target);
        }
        const tablesHtml = renderDomjudgeBoard(c, rows, rows, layout, {
          showSchools: rows.some((r) => r.school),
          avatars,
        });
        const freezeMins = Math.max(1, Math.round((c.duration - c.freezeAt) / 60));
        const freezeBanner = frozen
          ? `<div class="alert alert-warning mt-2" role="alert" style="font-size:80%;">The scoreboard was frozen with ${freezeMins} minutes remaining - solutions submitted in the last ${freezeMins} minutes of the contest are still shown as pending.</div>`
          : '<br/>';
        boardContainer.innerHTML = (headerClone ? headerClone.outerHTML : '') + freezeBanner + tablesHtml;
      })
      .catch(() => {
        loading = null;
        if (!boardContainer.querySelector('.xmu-replay-error')) {
          const alert = document.createElement('div');
          alert.className = 'alert alert-warning mt-2 xmu-replay-error';
          alert.setAttribute('role', 'alert');
          alert.textContent = '载入榜单回放数据失败，请稍后重试。';
          boardContainer.prepend(alert);
        }
      });
  }

  const scrubber = attachScrubber(barEl, duration, freezeAt, duration, {
    onPreview: (t) => {
      if (playing) {
        playAnchorSec = t;
        playAnchorMs = Date.now();
      }
      updateClockText(t);
    },
    onCommit: (t) => {
      if (playing) {
        playAnchorSec = t;
        playAnchorMs = Date.now();
      }
      renderAt(t);
    },
  });

  const playBtn = mountPlayButton(false, () => {
    if (playing) {
      playing = false;
      clearInterval(playTimer);
      playTimer = 0;
      playBtn?.setPlaying(false);
      return;
    }
    ensureData().then(() => {
      const startFrom = scrubber.getTime() >= duration ? 0 : scrubber.getTime();
      playing = true;
      playAnchorSec = startFrom;
      playAnchorMs = Date.now();
      playBtn?.setPlaying(true);
      scrubber.setTime(startFrom);
      renderAt(startFrom, true);
      playTimer = setInterval(() => {
        if (!playing) return;
        const next = Math.min(duration, playAnchorSec + ((Date.now() - playAnchorMs) / 1000) * REPLAY_SPEED);
        scrubber.setTime(next);
        renderAt(next);
        if (next >= duration) {
          playing = false;
          clearInterval(playTimer);
          playTimer = 0;
          playBtn?.setPlaying(false);
        }
      }, 250);
    }).catch(() => {});
  });

  let wasDesktop = window.matchMedia('(min-width: 768px)').matches;
  window.addEventListener('resize', () => {
    const nowDesktop = window.matchMedia('(min-width: 768px)').matches;
    if (nowDesktop !== wasDesktop) {
      wasDesktop = nowDesktop;
      if (pendingTime < duration) renderAt(pendingTime, true);
    }
  });
}

// 2. 区域赛（SRK）：点进即从 00:00:00 按 1x 开始虚拟参赛，支持暂停/继续与顶部进度条顺滑拖动。
function initSrkVp(rootEl) {
  const dataUrl = rootEl.dataset.srkUrl;
  const slug = rootEl.dataset.slug;
  let format = rootEl.dataset.format || 'icpc';
  let referenceReveal = null;
  try {
    referenceReveal = JSON.parse(rootEl.dataset.referenceReveal || 'null');
  } catch {
    referenceReveal = null;
  }

  const barEl = document.querySelector('[data-progress-bar]');
  const timeLeftEl = document.getElementById('timeleft');
  const timerStatusEl = document.getElementById('contesttimer');
  const freezeNoticeEl = document.getElementById('xmu-vp-freeze-notice');
  const boardMount = document.getElementById('xmu-vp-board');
  const pagerEl = document.getElementById('xmu-vp-pager');
  const filterForm = document.getElementById('xmu-vp-filter-form');
  const affilSelect = document.getElementById('scoreboard-filter-affil');
  const affilSearch = document.getElementById('xmu-vp-affil-search');
  const catSelect = document.getElementById('scoreboard-filter-category');
  const filterText = document.getElementById('xmu-vp-filter-text');
  const clearBtn = document.getElementById('xmu-vp-clear');
  const resetBtn = document.getElementById('xmu-vp-reset');
  const storageKey = `xmu.vp.state.${slug}`;
  const formatButtons = [...document.querySelectorAll('[data-vp-format]')];
  const formatBadge = document.getElementById('xmu-vp-format-badge');
  const formatLabel = document.getElementById('xmu-vp-format-label');

  let contest = null;
  let currentT = 0;
  let page = 0;
  let lastKey = null;
  let allRows = [];
  let layout = null;
  let scrubber = null;
  let selectedSchools = new Set();
  let selectedCats = new Set();
  let playing = false;
  let playTimer = 0;
  let playAnchorMs = 0;
  let playAnchorSec = 0;

  function filteredRows() {
    if (!selectedSchools.size && !selectedCats.size) return allRows;
    return allRows.filter((r) => {
      if (selectedSchools.size && !selectedSchools.has(r.school)) return false;
      if (selectedCats.size) {
        const cat = r.official ? 'official' : 'guest';
        if (!selectedCats.has(cat)) return false;
      }
      return true;
    });
  }

  function renderView() {
    if (!contest || !layout) return;
    const matched = filteredRows();
    const totalPages = Math.max(1, Math.ceil(matched.length / PAGE_SIZE));
    if (page >= totalPages) page = totalPages - 1;
    if (page < 0) page = 0;
    const start = page * PAGE_SIZE;
    const slice = matched.slice(start, start + PAGE_SIZE);

    boardMount.innerHTML = slice.length
      ? renderDomjudgeBoard(contest, allRows, slice, layout, { showSchools: true })
      : '<p class="nodata">No teams match the current filter.</p>';

    if (pagerEl) {
      if (totalPages <= 1) {
        pagerEl.hidden = true;
      } else {
        pagerEl.hidden = false;
        pagerEl.querySelector('[data-vp-range]').textContent =
          `${start + 1}–${Math.min(matched.length, start + PAGE_SIZE)} / ${matched.length}`;
        pagerEl.querySelector('[data-vp-page]').textContent = `${page + 1} / ${totalPages}`;
        pagerEl.querySelector('[data-vp-prev]').disabled = page <= 0;
        pagerEl.querySelector('[data-vp-next]').disabled = page >= totalPages - 1;
      }
    }
  }

  function updateClockUi(t) {
    if (!contest) return;
    const sec = Math.max(0, Math.min(contest.duration, Math.floor(t)));
    const frozen = isFrozenAt(contest, sec);
    const done = sec >= contest.duration;
    if (timeLeftEl) {
      timeLeftEl.textContent = done ? 'contest over' : formatClock(sec);
    }
    if (timerStatusEl) {
      timerStatusEl.textContent = done
        ? 'final standings'
        : frozen
          ? `${formatClock(sec)} · frozen`
          : formatClock(sec);
    }
    if (freezeNoticeEl) freezeNoticeEl.hidden = !frozen;
  }

  function renderAt(t, force = false) {
    if (!contest) return;
    currentT = Math.max(0, Math.min(contest.duration, Math.floor(t)));
    updateClockUi(currentT);
    const frozen = isFrozenAt(contest, currentT);
    const done = currentT >= contest.duration;
    const vpKey = window.matchMedia('(min-width: 768px)').matches ? 'd' : 'm';
    const key = `${eventIndex(contest.times, currentT)}/${frozen}/${done}/${format}/${vpKey}`;
    if (force || key !== lastKey) {
      lastKey = key;
      allRows = computeScoreboard(contest, currentT);
      layout = computeRevealLayout(contest, allRows, currentT, format);
      renderView();
    }
  }

  function syncFormatUi() {
    for (const btn of formatButtons) {
      const active = btn.dataset.vpFormat === format;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    }
    if (formatLabel) formatLabel.textContent = format.toUpperCase();
    if (formatBadge) {
      formatBadge.textContent = format.toUpperCase();
      formatBadge.hidden = format !== 'ccpc';
    }
  }

  function saveState() {
    if (!contest) return;
    try {
      localStorage.setItem(storageKey, JSON.stringify({
        t: currentT,
        playing,
        savedAt: Date.now(),
        format,
        schools: [...selectedSchools],
        cats: [...selectedCats],
      }));
    } catch { /* 存储不可用时仅在内存中保留 */ }
  }

  function loadState() {
    try {
      const raw = localStorage.getItem(storageKey);
      if (!raw) return null;
      const parsed = JSON.parse(raw);
      return parsed && typeof parsed === 'object' ? parsed : null;
    } catch {
      return null;
    }
  }

  function applyFilters() {
    selectedSchools = new Set([...(affilSelect?.selectedOptions || [])].map((o) => o.value));
    selectedCats = new Set([...(catSelect?.selectedOptions || [])].map((o) => o.value));
    const active = [];
    if (selectedSchools.size) active.push('affiliations');
    if (selectedCats.size) active.push('categories');
    if (filterText) {
      filterText.textContent = active.length ? `Filtered (${active.join(', ')})` : 'Filter';
    }
    page = 0;
    saveState();
    renderView();
  }

  function stopPlayback() {
    playing = false;
    clearInterval(playTimer);
    playTimer = 0;
    playBtn?.setPlaying(false);
    saveState();
  }

  function startPlayback(fromSec) {
    if (!contest) return;
    const startFrom = fromSec >= contest.duration ? 0 : fromSec;
    playing = true;
    playAnchorSec = startFrom;
    playAnchorMs = Date.now();
    playBtn?.setPlaying(true);
    scrubber?.setTime(startFrom);
    renderAt(startFrom, true);
    saveState();
    clearInterval(playTimer);
    playTimer = setInterval(() => {
      if (!playing || !contest) return;
      const next = Math.min(contest.duration, playAnchorSec + ((Date.now() - playAnchorMs) / 1000) * REPLAY_SPEED);
      scrubber?.setTime(next);
      renderAt(next);
      if (next >= contest.duration) stopPlayback();
    }, 250);
  }

  for (const btn of formatButtons) {
    btn.addEventListener('click', () => {
      const next = btn.dataset.vpFormat === 'ccpc' ? 'ccpc' : 'icpc';
      if (next === format) return;
      format = next;
      syncFormatUi();
      try {
        const url = new URL(location.href);
        url.searchParams.set('format', format);
        history.replaceState(history.state, '', url);
      } catch { /* ignore */ }
      saveState();
      renderAt(currentT, true);
    });
  }
  affilSearch?.addEventListener('input', () => {
    const q = affilSearch.value.trim().toLowerCase();
    for (const opt of affilSelect?.options || []) {
      opt.hidden = Boolean(q) && !opt.textContent.toLowerCase().includes(q) && !opt.selected;
    }
  });
  resetBtn?.addEventListener('click', () => {
    if (!contest) return;
    try { localStorage.removeItem(storageKey); } catch { /* ignore */ }
    startPlayback(0);
  });
  window.addEventListener('pagehide', saveState);
  filterForm?.addEventListener('submit', (e) => {
    e.preventDefault();
    applyFilters();
    const toggle = document.getElementById('filter-toggle');
    if (toggle && window.bootstrap?.Dropdown) {
      window.bootstrap.Dropdown.getOrCreateInstance(toggle).hide();
    }
  });
  clearBtn?.addEventListener('click', () => {
    for (const opt of affilSelect?.options || []) opt.selected = false;
    for (const opt of catSelect?.options || []) opt.selected = false;
    applyFilters();
  });
  pagerEl?.querySelector('[data-vp-prev]')?.addEventListener('click', () => { page--; renderView(); });
  pagerEl?.querySelector('[data-vp-next]')?.addEventListener('click', () => { page++; renderView(); });

  syncFormatUi();

  const playBtn = mountPlayButton(true, () => {
    if (!contest) return;
    if (playing) stopPlayback();
    else startPlayback(currentT);
  });

  fetch(dataUrl, { credentials: 'same-origin' })
    .then((r) => {
      if (!r.ok) throw new Error(`HTTP ${r.status}`);
      return r.json();
    })
    .then((raw) => {
      contest = parseSrkContest(raw, slug, referenceReveal);
      const freezeMins = Math.max(1, Math.round((contest.duration - contest.freezeAt) / 60));
      const fm1 = document.getElementById('xmu-vp-freeze-mins');
      const fm2 = document.getElementById('xmu-vp-freeze-mins-2');
      if (fm1) fm1.textContent = String(freezeMins);
      if (fm2) fm2.textContent = String(freezeMins);
      const restored = loadState();
      const explicitFormat = new URLSearchParams(location.search).has('format');
      if (!explicitFormat && restored && (restored.format === 'icpc' || restored.format === 'ccpc')) {
        format = restored.format;
        syncFormatUi();
      }
      if (affilSelect) {
        const schools = [...new Set(contest.teams.map((t) => t.school).filter(Boolean))]
          .sort((a, b) => {
            if (a === '厦门大学') return -1;
            if (b === '厦门大学') return 1;
            return a.localeCompare(b, 'zh-CN');
          });
        const savedSchools = new Set(Array.isArray(restored?.schools) ? restored.schools : []);
        for (const s of schools) {
          const opt = document.createElement('option');
          opt.value = s;
          opt.textContent = s;
          if (savedSchools.has(s)) opt.selected = true;
          affilSelect.appendChild(opt);
        }
      }
      if (catSelect && Array.isArray(restored?.cats)) {
        const savedCats = new Set(restored.cats);
        for (const opt of catSelect.options) {
          if (savedCats.has(opt.value)) opt.selected = true;
        }
      }
      let initialT = 0;
      let shouldPlay = true;
      if (restored && typeof restored.t === 'number' && Number.isFinite(restored.t)) {
        const delta = restored.playing && typeof restored.savedAt === 'number'
          ? Math.max(0, (Date.now() - restored.savedAt) / 1000) * REPLAY_SPEED
          : 0;
        initialT = Math.max(0, Math.min(contest.duration, Math.floor(restored.t + delta)));
        shouldPlay = Boolean(restored.playing) && initialT < contest.duration;
      }
      if (barEl) {
        scrubber = attachScrubber(barEl, contest.duration, contest.freezeAt, initialT, {
          onPreview: (t) => {
            if (playing) {
              playAnchorSec = t;
              playAnchorMs = Date.now();
            }
            updateClockUi(t);
          },
          onCommit: (t) => {
            if (playing) {
              playAnchorSec = t;
              playAnchorMs = Date.now();
            }
            renderAt(t);
            saveState();
          },
        });
      }
      if (selectedSchools.size === 0 && selectedCats.size === 0 && (restored?.schools?.length || restored?.cats?.length)) {
        applyFilters();
      }
      if (shouldPlay) {
        startPlayback(initialT);
      } else {
        stopPlayback();
        scrubber?.setTime(initialT);
        renderAt(initialT, true);
      }
    })
    .catch((err) => {
      stopPlayback();
      boardMount.innerHTML = `<div class="alert alert-danger mt-3">载入区域赛榜单失败：${esc(err.message)}</div>`;
    });

  let wasDesktop = window.matchMedia('(min-width: 768px)').matches;
  window.addEventListener('resize', () => {
    const nowDesktop = window.matchMedia('(min-width: 768px)').matches;
    if (nowDesktop !== wasDesktop) {
      wasDesktop = nowDesktop;
      if (contest) renderAt(currentT, true);
    }
  });
}

document.addEventListener('DOMContentLoaded', () => {
  const srkRoot = document.getElementById('xmu-vp-app');
  if (srkRoot) {
    initSrkVp(srkRoot);
    return;
  }
  const schoolBar = document.querySelector('[data-progress-bar][data-xmu-scrub][data-replay-url]');
  if (schoolBar) {
    initSchoolReplay(schoolBar);
  }
});
