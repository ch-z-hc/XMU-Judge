<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, ContestProblem, Team, User};
use App\Utils\Utils;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DomainException;

final class XmuVirtualService
{
    public function __construct(
        private readonly Connection $db,
        private readonly XmuPractice $practice,
        private readonly XmuContestRegistration $registration,
        private readonly ConfigurationService $config,
    ) {}

    /**
     * 清理已结束且全程无任何有效提交的虚拟参赛记录：自动视为未参加，可再次参加且不留在终榜。
     */
    public function pruneEmptyFinished(?int $cid = null, ?int $teamId = null, ?float $now = null): int
    {
        $now ??= Utils::now();
        $where = ['vp.endtime <= ?'];
        $params = [$now];
        if ($cid !== null) {
            $where[] = 'vp.cid = ?';
            $params[] = $cid;
        }
        if ($teamId !== null) {
            $where[] = 'vp.teamid = ?';
            $params[] = $teamId;
        }
        $where[] = 'NOT EXISTS (
            SELECT 1
              FROM xmu_virtual_submission vs
              JOIN submission s ON s.submitid = vs.submitid
             WHERE vs.vpid = vp.vpid AND s.valid = 1
        )';
        return (int)$this->db->executeStatement(
            'DELETE vp FROM xmu_virtual_participation vp WHERE ' . implode(' AND ', $where),
            $params
        );
    }

    /** @return array{vpid:int, cid:int, teamid:int, userid:int, starttime:float, endtime:float}|null */
    public function find(int $cid, int $teamId, ?float $now = null): ?array
    {
        $this->pruneEmptyFinished($cid, $teamId, $now);
        $row = $this->db->fetchAssociative(
            'SELECT vpid, cid, teamid, userid, starttime, endtime
               FROM xmu_virtual_participation
              WHERE cid = ? AND teamid = ?',
            [$cid, $teamId]
        );
        if (!$row) {
            return null;
        }
        return [
            'vpid' => (int)$row['vpid'],
            'cid' => (int)$row['cid'],
            'teamid' => (int)$row['teamid'],
            'userid' => (int)$row['userid'],
            'starttime' => (float)$row['starttime'],
            'endtime' => (float)$row['endtime'],
        ];
    }

    /**
     * @param list<int> $cids
     * @return array<int, array{vpid:int, starttime:float, endtime:float, state:string}>
     */
    public function teamVirtualStates(int $teamId, array $cids, ?float $now = null): array
    {
        if (!$cids) {
            return [];
        }
        $now ??= Utils::now();
        $this->pruneEmptyFinished(null, $teamId, $now);
        $rows = $this->db->fetchAllAssociative(
            'SELECT vpid, cid, starttime, endtime
               FROM xmu_virtual_participation
              WHERE teamid = ? AND cid IN (?)',
            [$teamId, array_values(array_unique(array_map('intval', $cids)))],
            [1 => ArrayParameterType::INTEGER]
        );
        $result = [];
        foreach ($rows as $row) {
            $start = (float)$row['starttime'];
            $end = (float)$row['endtime'];
            $state = $now < $start ? 'upcoming' : ($now < $end ? 'live' : 'finished');
            $result[(int)$row['cid']] = [
                'vpid' => (int)$row['vpid'],
                'starttime' => $start,
                'endtime' => $end,
                'state' => $state,
            ];
        }
        return $result;
    }

    /**
     * 返回该队伍曾正式报名或有赛内正式提交的比赛 ID 集合。
     *
     * @param list<int> $cids
     * @return array<int, true>
     */
    public function officialContestIds(int $teamId, array $cids): array
    {
        if (!$cids) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', $cids)));
        $set = $this->registration->registeredContestIds($teamId, $ids);
        $rows = $this->db->fetchFirstColumn(
            'SELECT DISTINCT s.cid
               FROM submission s
               JOIN contest c ON c.cid = s.cid
               LEFT JOIN xmu_upsolve u ON u.submitid = s.submitid
              WHERE s.teamid = ? AND s.cid IN (?) AND s.valid = 1 AND u.submitid IS NULL
                AND s.submittime >= c.starttime AND s.submittime < c.endtime',
            [$teamId, $ids],
            [1 => ArrayParameterType::INTEGER]
        );
        foreach ($rows as $cid) {
            $set[(int)$cid] = true;
        }
        return $set;
    }

    /**
     * 判断当前账号是否有资格对指定已结束比赛发起虚拟参赛；可发起时返回 null，否则返回原因。
     */
    public function eligibilityError(Contest $contest, Team $team, ?float $now = null): ?string
    {
        $now ??= Utils::now();
        if ($this->practice->hasLiveContest($now)) {
            return '当前有正式比赛正在进行，仅非比赛时间可发起虚拟参赛。';
        }
        if (!$this->practice->available($contest)) {
            return '只有已结束的公开比赛支持虚拟参赛。';
        }
        $groups = $contest->getTeamCategories();
        $group = $groups->count() === 1 ? $groups->first()->getExternalid() : null;
        if (!in_array($group, ['xmu-solo', 'xmu-team'], true) || $team->getCategory()?->getExternalid() !== $group) {
            return $group === 'xmu-team' ? '该比赛为团队赛，请使用队伍账号发起虚拟参赛。' : '该比赛为个人赛，请使用个人账号发起虚拟参赛。';
        }
        $cid = $contest->getCid();
        $teamId = $team->getTeamid();
        if (isset($this->officialContestIds($teamId, [$cid])[$cid])) {
            return '你已报名或参加过该场正式比赛，无法再进行虚拟参赛。';
        }
        if ($this->find($cid, $teamId, $now) !== null) {
            return '你已预约或参加过该场比赛的虚拟参赛。';
        }
        return null;
    }

    /** @return array{vpid:int, cid:int, teamid:int, userid:int, starttime:float, endtime:float} */
    public function create(Contest $contest, User $user, float $startTime, ?float $now = null): array
    {
        $now ??= Utils::now();
        $team = $user->getTeam();
        if (!$team || !$user->getEnabled() || !$team->getEnabled()) {
            throw new DomainException('请使用已启用的参赛账号发起虚拟参赛。');
        }
        if ($error = $this->eligibilityError($contest, $team, $now)) {
            throw new DomainException($error);
        }
        if ($startTime < $now - 60) {
            throw new DomainException('开始时间不能早于当前时间。');
        }
        if ($startTime > $now + 30 * 86400) {
            throw new DomainException('开始时间最多可提前 30 天预约。');
        }
        $duration = max(60.0, (float)$contest->getEndtime() - (float)$contest->getStarttime());
        $endTime = $startTime + $duration;
        try {
            $this->db->insert('xmu_virtual_participation', [
                'cid' => $contest->getCid(),
                'teamid' => $team->getTeamid(),
                'userid' => $user->getUserid(),
                'starttime' => sprintf('%.9f', $startTime),
                'endtime' => sprintf('%.9f', $endTime),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('你已预约或参加过该场比赛的虚拟参赛。');
        }
        return $this->find($contest->getCid(), $team->getTeamid(), $now)
            ?? throw new DomainException('创建虚拟参赛失败，请稍后重试。');
    }

    public function cancel(int $cid, int $teamId, ?float $now = null): bool
    {
        $now ??= Utils::now();
        $deleted = $this->db->executeStatement(
            'DELETE FROM xmu_virtual_participation WHERE cid = ? AND teamid = ? AND starttime > ?',
            [$cid, $teamId, $now]
        );
        return $deleted > 0;
    }

    /** @param array{vpid:int, cid:int, teamid:int, starttime:float, endtime:float} $vp */
    public function recordSubmission(int $submitId, array $vp, float $submitTime): void
    {
        $rel = max(0.0, $submitTime - $vp['starttime']);
        $this->db->insert('xmu_virtual_submission', [
            'submitid' => $submitId,
            'vpid' => $vp['vpid'],
            'cid' => $vp['cid'],
            'teamid' => $vp['teamid'],
            'rel_time' => sprintf('%.9f', $rel),
        ]);
    }

    /**
     * 读取某场虚拟参赛中的提交记录（按时间倒序）。
     *
     * @return list<array<string, mixed>>
     */
    public function submissionsForVirtual(int $vpid): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT vs.submitid, vs.rel_time, s.probid, cp.shortname, p.name AS prob_name,
                    s.langid, l.name AS lang_name, s.submittime, j.judgingid, j.result
               FROM xmu_virtual_submission vs
               JOIN submission s ON s.submitid = vs.submitid
               JOIN contestproblem cp ON cp.cid = vs.cid AND cp.probid = s.probid
               JOIN problem p ON p.probid = s.probid
               JOIN language l ON l.langid = s.langid
               LEFT JOIN judging j ON j.submitid = s.submitid AND j.valid = 1
              WHERE vs.vpid = ? AND s.valid = 1
              ORDER BY vs.rel_time DESC, vs.submitid DESC',
            [$vpid]
        );
    }

    /**
     * 构建模拟榜单或终榜：
     * - $elapsedLimit 为 null 时生成终榜（全时长）；
     * - $elapsedLimit 为数值时生成截至虚拟赛已进行 $elapsedLimit 秒时的即时模拟排名，
     *   同步纳入正式选手、历史虚拟参赛者以及同时进行中的其他虚拟参赛者截至此刻的提交；
     * - $officialOnly 为 true 时仅保留正式赛时队伍并重新排位。
     *
     * @return array<string, mixed>
     */
    public function buildScoreboard(
        Contest $contest,
        ?float $elapsedLimit = null,
        bool $officialOnly = false,
        ?float $wallNow = null,
        ?int $myTeamId = null
    ): array {
        $wallNow ??= Utils::now();
        $cid = $contest->getCid();
        $duration = max(0.0, (float)$contest->getEndtime() - (float)$contest->getStarttime());
        $limit = $elapsedLimit === null ? $duration : max(0.0, min($elapsedLimit, $duration));

        /** @var array<int, ContestProblem> $problems */
        $problems = $this->practice->problems($contest);
        $problemIds = array_keys($problems);

        $penaltyTime = (int)$this->config->get('penalty_time');
        $compilePenalty = (bool)$this->config->get('compile_penalty');
        $scoreInSeconds = (bool)$this->config->get('score_in_seconds');

        $officialTeamIds = $this->registration->scoreboardTeamIds($cid);
        $virtualTeamIds = [];
        $allVirtualCount = 0;

        $this->pruneEmptyFinished($cid, null, $wallNow);
        $vpRows = $this->db->fetchAllAssociative(
            'SELECT vpid, teamid, starttime, endtime
               FROM xmu_virtual_participation
              WHERE cid = ? AND starttime <= ?',
            [$cid, $wallNow]
        );
        foreach ($vpRows as $vpRow) {
            $tid = (int)$vpRow['teamid'];
            if (!isset($officialTeamIds[$tid])) {
                $allVirtualCount++;
                if (!$officialOnly) {
                    $virtualTeamIds[$tid] = true;
                }
            }
        }

        $candidateIds = array_keys($officialTeamIds + $virtualTeamIds);
        $teams = [];
        if ($candidateIds) {
            $teamRows = $this->db->fetchAllAssociative(
                'SELECT t.teamid, t.externalid, COALESCE(t.display_name, t.name) AS name
                   FROM team t
                   JOIN team_category tc ON tc.categoryid = t.categoryid
                  WHERE t.teamid IN (?) AND t.enabled = 1 AND tc.visible = 1',
                [$candidateIds],
                [ArrayParameterType::INTEGER]
            );
            foreach ($teamRows as $tr) {
                $tid = (int)$tr['teamid'];
                $teams[$tid] = [
                    'teamid' => $tid,
                    'externalid' => (string)($tr['externalid'] ?? $tid),
                    'name' => (string)$tr['name'],
                    'virtual' => !isset($officialTeamIds[$tid]),
                ];
            }
        }

        // 读取可见的正式提交与虚拟提交，按相对时间升序聚合。
        $events = [];
        if ($officialTeamIds && $problemIds) {
            $offSubs = $this->db->fetchAllAssociative(
                'SELECT s.submitid, s.teamid, s.probid, (s.submittime - c.starttime) AS rel_time, j.result
                   FROM submission s
                   JOIN contest c ON c.cid = s.cid
                   LEFT JOIN judging j ON j.submitid = s.submitid AND j.valid = 1
                   LEFT JOIN xmu_upsolve u ON u.submitid = s.submitid
                  WHERE s.cid = ? AND s.valid = 1 AND u.submitid IS NULL
                    AND s.probid IN (?)
                    AND s.submittime >= c.starttime AND s.submittime < c.endtime
                    AND (s.submittime - c.starttime) <= ?
                  ORDER BY rel_time ASC, s.submitid ASC',
                [$cid, $problemIds, $limit],
                [1 => ArrayParameterType::INTEGER]
            );
            foreach ($offSubs as $s) {
                $tid = (int)$s['teamid'];
                if (isset($teams[$tid]) && !$teams[$tid]['virtual']) {
                    $events[] = [
                        'submitid' => (int)$s['submitid'],
                        'teamid' => $tid,
                        'probid' => (int)$s['probid'],
                        'rel_time' => max(0.0, (float)$s['rel_time']),
                        'result' => $s['result'] !== null && $s['result'] !== '' ? (string)$s['result'] : null,
                    ];
                }
            }
        }

        if (!$officialOnly && $virtualTeamIds && $problemIds) {
            $virtSubs = $this->db->fetchAllAssociative(
                'SELECT vs.submitid, vs.teamid, s.probid, vs.rel_time, j.result
                   FROM xmu_virtual_submission vs
                   JOIN xmu_virtual_participation vp ON vp.vpid = vs.vpid
                   JOIN submission s ON s.submitid = vs.submitid
                   LEFT JOIN judging j ON j.submitid = s.submitid AND j.valid = 1
                  WHERE vs.cid = ? AND s.valid = 1
                    AND s.probid IN (?)
                    AND vp.starttime <= ? AND s.submittime <= ?
                    AND vs.rel_time >= 0 AND vs.rel_time < ? AND vs.rel_time <= ?
                  ORDER BY vs.rel_time ASC, vs.submitid ASC',
                [$cid, $problemIds, $wallNow, $wallNow, $duration, $limit],
                [1 => ArrayParameterType::INTEGER]
            );
            foreach ($virtSubs as $s) {
                $tid = (int)$s['teamid'];
                if (isset($teams[$tid]) && $teams[$tid]['virtual']) {
                    $events[] = [
                        'submitid' => (int)$s['submitid'],
                        'teamid' => $tid,
                        'probid' => (int)$s['probid'],
                        'rel_time' => max(0.0, (float)$s['rel_time']),
                        'result' => $s['result'] !== null && $s['result'] !== '' ? (string)$s['result'] : null,
                    ];
                }
            }
        }

        // 初始化每支队伍与每道题的状态单元格。
        $cells = [];
        $summary = [];
        foreach ($problemIds as $pid) {
            $summary[$pid] = ['attempts' => 0, 'solved' => 0, 'pending' => 0];
        }
        foreach ($teams as $tid => $_) {
            foreach ($problemIds as $pid) {
                $cells[$tid][$pid] = [
                    'solved' => false,
                    'first' => false,
                    'tries' => 0,
                    'wrong' => 0,
                    'pending' => 0,
                    'solveTime' => null,
                    'displayTime' => null,
                    'penalty' => 0,
                ];
            }
        }

        foreach ($events as $ev) {
            $tid = $ev['teamid'];
            $pid = $ev['probid'];
            $cell = &$cells[$tid][$pid];
            if ($cell['solved']) {
                continue;
            }
            $res = $ev['result'];
            if ($res === null) {
                $cell['pending']++;
                $summary[$pid]['pending']++;
                continue;
            }
            if ($res === 'compiler-error' && !$compilePenalty) {
                continue;
            }
            $cell['tries']++;
            $summary[$pid]['attempts']++;
            if ($res === 'correct') {
                $cell['solved'] = true;
                $cell['solveTime'] = $ev['rel_time'];
                $timeUnit = $scoreInSeconds ? (int)floor($ev['rel_time']) : (int)floor($ev['rel_time'] / 60);
                $cell['displayTime'] = $timeUnit;
                $cell['penalty'] = $timeUnit + $cell['wrong'] * ($scoreInSeconds ? $penaltyTime * 60 : $penaltyTime);
                $summary[$pid]['solved']++;
            } else {
                $cell['wrong']++;
            }
            unset($cell);
        }

        // 首杀（First to solve）：优先按正式队伍的最早通过时间计算，避免虚拟参赛覆盖正式首杀；若正式队伍均未通过，则按全部可见队伍最早通过时间。
        foreach ($problemIds as $pid) {
            $bestOfficial = null;
            $bestAny = null;
            foreach ($teams as $tid => $info) {
                $st = $cells[$tid][$pid]['solveTime'];
                if ($st === null) {
                    continue;
                }
                if ($bestAny === null || $st < $bestAny) {
                    $bestAny = $st;
                }
                if (!$info['virtual'] && ($bestOfficial === null || $st < $bestOfficial)) {
                    $bestOfficial = $st;
                }
            }
            $target = $bestOfficial ?? $bestAny;
            if ($target !== null) {
                foreach ($teams as $tid => $info) {
                    if ($bestOfficial !== null && $info['virtual']) {
                        continue;
                    }
                    $st = $cells[$tid][$pid]['solveTime'];
                    if ($st !== null && abs($st - $target) < 1e-6) {
                        $cells[$tid][$pid]['first'] = true;
                    }
                }
            }
        }

        $rows = [];
        $officialCount = 0;
        $virtualShownCount = 0;
        foreach ($teams as $tid => $info) {
            $solved = 0;
            $penalty = 0;
            $lastSolve = 0;
            foreach ($problemIds as $pid) {
                $c = $cells[$tid][$pid];
                if ($c['solved']) {
                    $solved++;
                    $penalty += $c['penalty'];
                    $lastSolve = max($lastSolve, (int)$c['displayTime']);
                }
            }
            if ($info['virtual']) {
                $virtualShownCount++;
            } else {
                $officialCount++;
            }
            $rows[] = [
                'teamid' => $tid,
                'externalid' => $info['externalid'],
                'name' => $info['name'],
                'virtual' => $info['virtual'],
                'isMe' => $myTeamId !== null && $myTeamId === $tid,
                'solved' => $solved,
                'penalty' => $penalty,
                'lastSolve' => $lastSolve,
                'cells' => $cells[$tid],
                'rank' => 0,
                'showRank' => true,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return [$b['solved'], $a['penalty'], $a['lastSolve'], mb_strtolower($a['name']), $a['teamid']]
                <=> [$a['solved'], $b['penalty'], $b['lastSolve'], mb_strtolower($b['name']), $b['teamid']];
        });

        $prevKey = null;
        $currentRank = 0;
        foreach ($rows as $idx => &$row) {
            $key = [$row['solved'], $row['penalty'], $row['lastSolve']];
            if ($prevKey === null || $key !== $prevKey) {
                $currentRank = $idx + 1;
                $row['showRank'] = true;
                $prevKey = $key;
            } else {
                $row['showRank'] = false;
            }
            $row['rank'] = $currentRank;
        }
        unset($row);

        return [
            'problems' => $problems,
            'rows' => $rows,
            'summary' => $summary,
            'officialCount' => $officialCount,
            'virtualCount' => $virtualShownCount,
            'hasVirtualTeams' => $allVirtualCount > 0,
            'officialOnly' => $officialOnly,
            'duration' => $duration,
            'elapsed' => $limit,
            'scoreInSeconds' => $scoreInSeconds,
            'isSimulated' => $elapsedLimit !== null,
        ];
    }
}
