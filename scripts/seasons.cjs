// 离线更新赛季成绩，标准输出为 JSON。仅导出公开赛果中厦门大学的成绩和署名。
const { createHash } = require('node:crypto');
const { setTimeout: delay } = require('node:timers/promises');
const { convertToStaticRanklist, formatTimeDuration, resolveText } = require('@algoux/standard-ranklist-utils');

const hosts = require('./season-hosts.json');
const supplements = require('./season-results.json');

const api = 'https://rl.algoux.cn/api/v2/public/';
const text = value => value ? resolveText(value, ['zh-CN']).trim() : '';
const school = user => ['厦门大学', 'Xiamen University'].includes(text(user.organization || user.name));

// 旧目录中的几份无日期副本与有日期的正式榜重复。保留后者。
const copies = new Set([
    'icpc2016harbin', 'icpc2016xi_an', 'icpc2016shanghai',
    'ccpc2016shenyang', 'ccpc2017shenyang', 'ccpc2017xi_an', 'ccpc2017qingdao',
]);

async function download(url) {
    for (let attempt = 0; ; attempt++) {
        try {
            const response = await fetch(url, { signal: AbortSignal.timeout(20000) });
            if (!response.ok) throw new Error(url + ' HTTP ' + response.status);
            return Buffer.from(await response.arrayBuffer());
        } catch (error) {
            if (attempt === 2) throw error;
            await delay(1000 * (attempt + 1));
        }
    }
}

async function metadata(path) {
    const result = JSON.parse(await download(api + path));
    if (!result.success || !result.data) throw new Error(path);
    return result.data;
}

async function ranklist(id) {
    const file = await metadata('files/' + id);
    if (!file.url.startsWith('https://cdn.algoux.cn/rankland/file/') || file.hashType !== 'sha256') {
        throw new Error('未知的 RankLand 文件来源 ' + id);
    }
    const bytes = await download(file.url);
    if (createHash('sha256').update(bytes).digest('hex') !== file.hashValue) {
        throw new Error('榜单校验失败 ' + id);
    }
    return JSON.parse(bytes);
}

function team({ user, score, rankValues }, hasAwards) {
    const name = text(user.name);
    const alt = user.name.en || user.name['en-US'] || user.name.fallback;
    const members = user.teamMembers || [];
    const { rank, segmentIndex } = rankValues[0];
    const medal = ['金牌', '银牌', '铜牌'][segmentIndex] || '未获奖';
    return {
        name, alias: alt && alt !== name ? alt : undefined,
        members: members.filter(m => m.role !== 'coach').map(m => text(m.name)),
        coaches: members.filter(m => m.role === 'coach').map(m => text(m.name)),
        solved: score.value, penalty: formatTimeDuration(score.time, 'min', Math.floor),
        rank, award: rank === null ? '打星' : (hasAwards ? medal : null),
    };
}

// S# 只标在本校最佳正式队上。打星队转正后也可能由另一支队伍代表本校。
function rankSchool(srk) {
    const { rows, series } = convertToStaticRanklist(srk);
    const selected = rows.filter(r => school(r.user));
    const schoolIndex = series.findIndex(s => s.title === 'S#');
    const schoolRank = selected.map(r => r.rankValues[schoolIndex]?.rank).find(Boolean) ?? null;
    return { rows, series, selected, schoolRank };
}

// 每次只让一支打星队参加正式排名，沿用该站的分组、罚时精度和并列规则。
function projectedRanks(srk, id) {
    const rows = srk.rows.slice();
    const index = rows.findIndex(row => row.user.id === id);
    const row = rows[index];
    rows[index] = { ...row, user: { ...row.user, official: true } };
    const projected = rankSchool({ ...srk, rows });
    return { projectedRank: projected.rows[index].rankValues[0].rank, projectedSchoolRank: projected.schoolRank };
}

function result(srk, key, site, day) {
    if (!srk.rows.some(r => school(r.user))) return null;
    // 分组总决赛取本科榜，队排与奖牌均使用同一列。
    const { rows, series, selected, schoolRank } = rankSchool(srk);
    if (series[0].rule.preset !== 'ICPC' || series[0].segments.map(s => s.style).join() !== 'gold,silver,bronze') {
        throw new Error('需要核对奖项 ' + key);
    }
    // 按实际奖项累计队数，包含压线并列。旧榜的 0/0/0 表示没有提供奖项。
    const lines = [0, 1, 2].map(index => rows.filter(r => {
        const { segmentIndex } = r.rankValues[0];
        return segmentIndex !== null && segmentIndex <= index;
    }).length);
    if (selected.some(r => r.user.official !== false && r.rankValues[0].rank === null)) {
        throw new Error('需要核对分组 ' + key);
    }
    // 2022 东亚区总决赛的单场文件年份有误，使用合集记录的实际比赛日期。
    const date = key === 'icpc2022ecfinal' ? day : srk.contest.startAt.slice(0, 10);
    const host = text(srk.contest.title).match(/(?: （|-)([^（）-]+(?:大学|学院)(?:秦皇岛分校|（深圳）)?)）?$/)?.[1];
    const preliminary = site.includes('网络赛');
    if (preliminary && lines[2]) throw new Error('需要核对网络赛奖项 ' + key);
    return {
        key, site, date, preliminary: preliminary || undefined,
        host: hosts[key]?.host || host, schoolRank, lines: lines[2] ? lines : null,
        teams: selected.map(row => {
            const entry = team(row, lines[2] > 0);
            if (entry.rank === null) {
                Object.assign(entry, projectedRanks(srk, row.user.id));
                if (entry.projectedRank === null) throw new Error('需要核对打星队分组 ' + key);
            }
            return entry;
        }),
    };
}

// 按赛站、队名和正式队排核对公开资料。同名队跨站可能换人。
function supplement(seasons) {
    const index = new Map(Object.values(seasons).flat().map(event => [event.key, event]));
    for (const [key, { sources, rosterSource, ...extra }] of Object.entries(supplements)) {
        if (extra.individualAwards) {
            const { date, individualAwards } = extra;
            const names = Object.values(individualAwards).flat();
            if (key !== 'gplt' + date.slice(0, 4) || !rosterSource?.startsWith('https://')
                || Object.keys(individualAwards).length !== 3
                || !['国一', '国二', '国三'].every(tier => Array.isArray(individualAwards[tier]))
                || names.some(name => !name.trim()) || new Set(names).size !== names.length) {
                throw new Error('需要核对天梯赛个人获奖名单 ' + key);
            }
            // 天梯赛按实际比赛日期归入学年，秋季网络赛为赛季起点。
            const year = Number(date.slice(0, 4)) - (Number(date.slice(5, 7)) < 8 ? 1 : 0);
            (seasons[year] ??= []).push({ key, site: '天梯赛', date, individualAwards });
            continue;
        }
        // 名单单独标明本场出处。其他站的资料只能辅助核对姓名写法。
        if (extra.teams.some(t => t.members?.length) && !rosterSource?.startsWith('https://')) {
            throw new Error('缺少本场队员名单来源 ' + key);
        }
        const event = index.get(key);
        const standalone = Boolean(extra.date && (extra.standingsUrl || extra.teams.every(t => t.status === '待定')));
        if (!event && standalone) {
            // RankLand 暂未收录或尚未开赛的赛站直接按公开资料补录。
            (seasons[key.slice(4, 8)] ??= []).push({ key, ...extra });
            continue;
        }
        if (!event || standalone) throw new Error('需要核对赛站 ' + key);
        if (extra.lines) {
            if (event.lines && event.lines.join() !== extra.lines.join()) throw new Error('需要核对奖牌线 ' + key);
            event.lines ??= extra.lines;
        }
        event.schoolRank ??= extra.schoolRank ?? null;
        if (extra.standingsUrl) event.standingsUrl = extra.standingsUrl;
        for (const { name, rank, alias, members, sourceMembersSha256, award } of extra.teams) {
            const team = event.teams.find(t => t.name === name && t.rank === rank);
            if (!team || rank === null) throw new Error('需要核对队伍 ' + key + ' ' + name);
            if (alias && team.alias && team.alias !== alias) throw new Error('需要核对队伍别名 ' + key);
            if (alias) team.alias ??= alias;
            // 只替换核实过的原榜署名。按姓名排序后校验，换人时要求重新核对。
            if (sourceMembersSha256 && team.members.length) {
                const roster = JSON.stringify(team.members.toSorted());
                if (roster !== JSON.stringify(members.toSorted()) &&
                    createHash('sha256').update(roster).digest('hex') !== sourceMembersSha256) {
                    throw new Error('需要核对队员 ' + key + ' ' + name);
                }
            }
            if (members && (!team.members.length || sourceMembersSha256)) team.members = members;
            if (award && team.award && team.award !== award) throw new Error('需要核对奖牌 ' + key);
            team.award ??= award ?? null;
        }
    }
}

async function main() {
    const { content } = await metadata('collections/official');
    const { contests } = await metadata('contests');
    const files = new Map(contests.map(c => [c.uk, c.srkFileID]));
    const seasons = {};
    for (const category of content.root.children) {
        if (!['ICPC', 'CCPC'].includes(category.name)) continue;
        for (const season of category.children) {
            const year = season.name.match(/\d{4}/)[0];
            for (const item of season.children) {
                const [day, ...label] = item.name.split(' ');
                const title = label.join(' ');
                const key = item.uniqueKey === 'ccpc2019harbin' ? 'ccpc2019haerbin' : item.uniqueKey;
                if (copies.has(key) || /邀请赛|女生赛|高职/.test(title)) continue;
                if (title.includes('网络赛') && Number(year) < 2019) continue;
                if (!files.has(key)) throw new Error('缺少榜单 ' + key);
                const site = key === 'ccpc2015nanyang' ? '南阳' : title.replace(/站$/, '').replace(/^Final$/, '总决赛');
                const entry = result(await ranklist(files.get(key)), key, site, day);
                if (entry) (seasons[year] ??= []).push(entry);
            }
        }
    }
    supplement(seasons);
    for (const events of Object.values(seasons)) events.sort((a, b) => a.date.localeCompare(b.date));
    process.stdout.write(JSON.stringify(seasons, null, 2) + '\n');
}

main().catch(error => { console.error(error); process.exitCode = 1; });
