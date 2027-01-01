<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, RankCache, ScoreCache, Team, User};
use App\Utils\Utils;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DomainException;

final class XmuVirtualService
{
    public const HISTORY_PENALTY = 20;
    public const ALREADY_OFFICIAL = '你已报名或参加过该场正式比赛，无法再进行虚拟参赛。';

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
        $now ??= Utils::now();
        $row = $this->db->fetchAssociative(
            'SELECT vpid, cid, teamid, userid, starttime, endtime
               FROM xmu_virtual_participation
              WHERE cid = ? AND teamid = ?',
            [$cid, $teamId]
        );
        // 不存在的场次无需删除，避免两个无关预约在同一索引间隙互相阻塞。
        if (!$row || ((float)$row['endtime'] <= $now && $this->pruneEmptyFinished($cid, $teamId, $now) > 0)) {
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
     * 正式报名、有效赛时提交和导入的历史名单均算正式参赛。
     *
     * @param list<int> $cids
     * @return array<int, true>
     */
    public function officialContestIds(int $teamId, array $cids): array
    {
        if (!$cids) {
            return [];
        }
        $rows = $this->db->fetchFirstColumn(
            'SELECT v.cid FROM (SELECT cid, ? AS teamid FROM contest WHERE cid IN (?)) v
              WHERE ' . XmuContestRegistration::OFFICIAL_PARTICIPANT,
            [$teamId, $cids], [1 => ArrayParameterType::INTEGER]
        );
        return array_fill_keys($rows, true);
    }

    /**
     * 题库按场次批量判断入口。开始计时前仍由 create 在事务里复核资格和赛程。
     * @param array<int, Contest> $contests
     * @return array<int, string>
     */
    public function archiveActions(array $contests, Team $team): array
    {
        if (!$contests) {
            return [];
        }
        $now = Utils::now();
        $teamId = $team->getTeamid();
        $ids = array_keys($contests);
        $official = $this->officialContestIds($teamId, $ids);
        $states = $this->teamVirtualStates($teamId, $ids, $now);
        $actions = [];
        foreach ($states as $cid => $vp) {
            $sameGroup = $this->practice->matchesCategory($contests[$cid], $team);
            if ($vp['state'] === 'upcoming') {
                $actions[$cid] = $sameGroup && !isset($official[$cid]) ? 'upcoming' : 'reservation';
            } elseif ($vp['state'] === 'finished') {
                $actions[$cid] = 'finished';
            } elseif (!isset($official[$cid])) {
                $actions[$cid] = $sameGroup ? 'live' : 'watch';
            }
        }

        $candidates = array_filter(array_diff_key($contests, $official, $states),
            fn(Contest $c) => $this->practice->matchesCategory($c, $team));
        if (!$candidates || $this->practice->hasLiveContest($now)) {
            return $actions;
        }
        $open = $this->practice->submittableProblems(array_keys($candidates));
        $schedule = $this->registration->schedule($teamId);
        foreach (array_intersect_key($candidates, $open) as $cid => $contest) {
            $duration = max(60.0, $contest->getEndtime() - $contest->getStarttime());
            $actions[$cid] = XmuContestRegistration::overlaps($schedule, $now, $now + $duration)
                ? 'conflict' : 'start';
        }
        return $actions;
    }

    public function categoryError(Contest $contest, Team $team): ?string
    {
        if ($this->practice->matchesCategory($contest, $team)) {
            return null;
        }
        $groups = $contest->getTeamCategories();
        return match ($groups->count() === 1 ? $groups->first()->getExternalid() : null) {
            'xmu-team' => '该比赛为团队赛，仅限队伍账号参赛。',
            'xmu-solo' => '该比赛为个人赛，仅限个人账号参赛。',
            default => '该比赛的参赛组别无效。',
        };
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
        if ($error = $this->categoryError($contest, $team)) {
            return $error;
        }
        $cid = $contest->getCid();
        $teamId = $team->getTeamid();
        if (isset($this->officialContestIds($teamId, [$cid])[$cid])) {
            return self::ALREADY_OFFICIAL;
        }
        if ($this->find($cid, $teamId, $now) !== null) {
            return '你已预约或参加过该场比赛的虚拟参赛。';
        }
        if (!$this->practice->submittableProblems([$cid])) {
            return '本场暂无可提交的题目，无法开始虚拟参赛。';
        }
        return null;
    }

    /** @return array{vpid:int, cid:int, teamid:int, userid:int, starttime:float, endtime:float} */
    public function create(Contest $contest, User $user, ?float $startTime, ?float $now = null): array
    {
        $team = $user->getTeam();
        if (!$team || !$user->getEnabled() || !$team->getEnabled()) {
            throw new DomainException('请使用已启用的参赛账号发起虚拟参赛。');
        }
        $duration = max(60.0, (float)$contest->getEndtime() - (float)$contest->getStarttime());
        try {
            $this->practice->withLockedContest($contest, function () use ($contest, $team, $user, $startTime, $duration, $now): void {
                $schedule = $this->registration->bookingSchedule($team->getTeamid());
                if ($error = $this->eligibilityError($contest, $team, $now)) {
                    throw new DomainException($error);
                }
                // 只有明确选择立即开始才使用当前时刻。等锁期间过期的预约不能悄悄变成立即开赛。
                $now ??= Utils::now();
                if ($startTime !== null && $startTime <= $now) {
                    throw new DomainException('预约时间已过，请重新选择时间或立即开始。');
                }
                $startTime ??= $now;
                if ($startTime > $now + 30 * 86400) {
                    throw new DomainException('开始时间最多可提前 30 天预约。');
                }
                $endTime = $startTime + $duration;
                if (XmuContestRegistration::overlaps($schedule, $startTime, $endTime)) {
                    throw new DomainException(XmuContestRegistration::CONFLICT);
                }
                $this->db->insert('xmu_virtual_participation', [
                    'cid' => $contest->getCid(),
                    'teamid' => $team->getTeamid(),
                    'userid' => $user->getUserid(),
                    'starttime' => sprintf('%.9f', $startTime),
                    'endtime' => sprintf('%.9f', $endTime),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('你已预约或参加过该场比赛的虚拟参赛。');
        }
        return $this->find($contest->getCid(), $team->getTeamid(), $now)
            ?? throw new DomainException('创建虚拟参赛失败，请稍后重试。');
    }

    public function cancel(int $cid, int $teamId, ?float $now = null): bool
    {
        return $this->db->transactional(function () use ($cid, $teamId, $now): bool {
            $vp = $this->db->fetchAssociative(
                'SELECT vpid, starttime FROM xmu_virtual_participation WHERE cid = ? AND teamid = ? FOR UPDATE',
                [$cid, $teamId]
            );
            if (!$vp || (float)$vp['starttime'] <= ($now ?? Utils::now())) {
                return false;
            }
            return $this->db->delete('xmu_virtual_participation', ['vpid' => $vp['vpid']]) === 1;
        });
    }

    /** @param array{vpid:int, cid:int, teamid:int, starttime:float, endtime:float} $vp */
    public function recordSubmission(int $submitId, array $vp, float $submitTime): void
    {
        if ($submitTime < $vp['starttime'] || $submitTime >= $vp['endtime']) {
            throw new DomainException('虚拟参赛不在提交时段内。');
        }
        $rel = $submitTime - $vp['starttime'];
        $this->db->insert('xmu_virtual_submission', [
            'submitid' => $submitId,
            'vpid' => $vp['vpid'],
            'cid' => $vp['cid'],
            'teamid' => $vp['teamid'],
            'rel_time' => sprintf('%.9f', $rel),
        ]);
    }

    /** @return array<int, true> 已开赛的打星队，不重复列出正式队。 */
    public function starredTeams(int $cid, float $now): array
    {
        $this->pruneEmptyFinished($cid, null, $now);
        $ids = $this->db->fetchFirstColumn(
            'SELECT v.teamid FROM xmu_virtual_participation v WHERE v.cid = ? AND v.starttime <= ?
                AND NOT ' . XmuContestRegistration::OFFICIAL_PARTICIPANT,
            [$cid, $now]
        );
        return array_fill_keys($ids, true);
    }

    /**
     * 历史成绩仍按原站名次行独立回放。负数只是请求内的榜单行号，不是本站队伍 ID。
     * @return array<int, Team>
     */
    public function historicalTeams(Contest $contest): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT h.slot, COALESCE(u.username, RIGHT(h.student_number, 4)) AS name
               FROM xmu_history_player h
               LEFT JOIN xmu_person p ON p.student_number = h.student_number
               LEFT JOIN user u ON u.userid = p.userid AND u.enabled = 1
              WHERE h.cid = ? ORDER BY h.display_order', [$contest->getCid()]
        );
        $teams = [];
        foreach ($rows as $row) {
            $id = -(int)$row['slot'];
            $teams[$id] = (new Team())->setTeamid($id)->setName($row['name'])
                ->setCategory($contest->getTeamCategories()->first());
        }
        return $teams;
    }

    // 题卡和榜单走同一条回放时间轴。非历史赛的终榜从原生缓存读取正式队成绩。
    private function replayEvents(
        Contest $contest, array $teams, array $stars, ?float $elapsedLimit, float $now, bool $history, bool $includeOfficial = true
    ): iterable {
        $cid = $contest->getCid();
        $duration = (float)$contest->getEndtime() - (float)$contest->getStarttime();
        $limit = min($duration, max(0.0, $elapsedLimit ?? $duration));
        $events = [];
        if ($includeOfficial) {
            $sql = 'SELECT s.teamid, s.probid, s.submittime - c.starttime AS rel_time, j.result,
                           0 AS starred, s.submitid AS event_id, j.verified
                      FROM submission s
                      JOIN contest c ON c.cid = s.cid
                      LEFT JOIN judging j ON j.submitid = s.submitid AND j.valid = 1
                      LEFT JOIN xmu_upsolve u ON u.submitid = s.submitid
                     WHERE s.cid = ? AND s.valid = 1 AND u.submitid IS NULL
                       AND s.submittime >= c.starttime AND s.submittime < c.endtime
                       AND s.submittime - c.starttime <= ?';
            $params = [$cid, $limit];
            if ($history) {
                $sql .= ' UNION ALL
                    SELECT -CAST(slot AS SIGNED), probid, rel_time, result, 0, source_id, 1
                      FROM xmu_history_submission
                     WHERE cid = ? AND rel_time >= 0 AND rel_time < ? AND rel_time <= ?';
                array_push($params, $cid, $duration, $limit);
            }
            $events[] = $this->db->iterateAssociative($sql . ' ORDER BY rel_time, event_id', $params);
        }
        if ($stars) {
            // 每次虚拟参赛都有独立的起止时间。原赛后来缩短也不能截断已开始的虚拟赛。
            $sql = 'SELECT vs.teamid, s.probid, vs.rel_time, j.result, 1 AS starred, j.verified
                   FROM xmu_virtual_submission vs
                   JOIN xmu_virtual_participation vp ON vp.vpid = vs.vpid AND vp.cid = vs.cid AND vp.teamid = vs.teamid
                   JOIN submission s ON s.submitid = vs.submitid AND s.cid = vs.cid AND s.teamid = vs.teamid
                   LEFT JOIN judging j ON j.submitid = s.submitid AND j.valid = 1
                  WHERE vs.cid = ? AND s.valid = 1 AND vp.starttime <= ? AND s.submittime <= ?
                    AND vs.rel_time >= 0 AND vs.rel_time < vp.endtime - vp.starttime';
            $params = [$cid, $now, $now];
            if ($elapsedLimit !== null) {
                $sql .= ' AND vs.rel_time <= ?';
                $params[] = $elapsedLimit;
            }
            $events[] = $this->db->iterateAssociative($sql . ' ORDER BY vs.rel_time, vs.submitid', $params);
        }

        foreach ($events as $submissions) {
            foreach ($submissions as $sub) {
                $tid = (int)$sub['teamid'];
                if (isset($teams[$tid]) && isset($stars[$tid]) === (bool)$sub['starred']) {
                    yield $sub;
                }
            }
        }
    }

    /** 使用 DOMjudge 题卡的分时统计格式，封榜区间的两行只给出相同的总次数。 */
    public function replayProblemStats(
        Contest $contest, array $teams, array $stars, float $elapsed, float $now, bool $history, ?float $vpDuration = null
    ): array {
        $bins = StatisticsService::NUM_GROUPED_BINS;
        $start = (float)$contest->getStarttime();
        $duration = max(1.0, $vpDuration ?? (float)$contest->getEndtime() - $start);
        $limit = $elapsed < $duration ? $elapsed : null;
        $freeze = $limit !== null ? $contest->getFreezetime() : null;
        $verified = (bool)$this->config->get('verification_required');
        $buckets = [];
        for ($i = 0; $i < $bins; ++$i) {
            $end = $start + ($i + 1) * $duration / $bins;
            $buckets[] = [
                'start' => ['timestamp' => (int)($start + $i * $duration / $bins)],
                'end' => ['timestamp' => (int)$end],
                'frozen' => $freeze !== null && $end > $freeze,
                'count' => 0,
            ];
        }
        $stats = ['problems' => [], 'maxBucketSizeCorrect' => 0, 'maxBucketSizeIncorrect' => 0];
        foreach ($this->practice->problems($contest) as $pid => $problem) {
            $stats['problems'][$pid] = ['correct' => $buckets, 'incorrect' => $buckets];
        }
        foreach ($this->replayEvents($contest, $teams, $stars, $limit, $now, $history) as $sub) {
            $pid = $sub['probid'];
            if (!$sub['result'] || ($verified && !$sub['verified']) || !isset($stats['problems'][$pid])) {
                continue;
            }
            $i = min($bins - 1, (int)($sub['rel_time'] * $bins / $duration));
            $verdict = $sub['result'] === 'correct' ? 'correct' : 'incorrect';
            foreach ($buckets[$i]['frozen'] ? ['correct', 'incorrect'] : [$verdict] as $key) {
                $count = ++$stats['problems'][$pid][$key][$i]['count'];
                $peak = 'maxBucketSize' . ucfirst($key);
                $stats[$peak] = max($stats[$peak], $count);
            }
        }
        return $stats;
    }

    /**
     * 按相对时间重建榜单，结果只在本次请求内有效。历史赛的正式队与打星队采用同一计分规则。
     * @param array<int, Team> $teams
     * @param array<int, true> $stars
     * @return array{list<ScoreCache>, array<int, RankCache>, bool} 逐题记录、排名与当前封榜状态
     */
    public function replayScores(
        Contest $contest, array $teams, array $stars, ?float $elapsedLimit, float $now,
        bool $history = false, ?int $viewer = null, ?float $vpDuration = null
    ): array {
        $duration = $vpDuration ?? (float)$contest->getEndtime() - (float)$contest->getStarttime();
        $includeOfficial = $elapsedLimit !== null || $history;
        $limit = $elapsedLimit !== null && $elapsedLimit < $duration ? max(0.0, $elapsedLimit) : null;
        $problems = $this->practice->problems($contest);
        $penalty = $history ? self::HISTORY_PENALTY : (int)$this->config->get('penalty_time');
        $compilePenalty = $history || (bool)$this->config->get('compile_penalty');
        $seconds = $history || (bool)$this->config->get('score_in_seconds');
        $verificationRequired = (bool)$this->config->get('verification_required');
        $freeze = $contest->getFreezetime();
        $freeze = $freeze === null ? null : $freeze - $contest->getStarttime();
        $frozen = $freeze !== null && $limit !== null && $limit >= $freeze;

        $start = (float)$contest->getStarttime();
        $hasPauses = !$history && $elapsedLimit !== null && !$contest->getRemovedIntervals()->isEmpty();
        // 旧赛改期后可能留有早于当前开赛时间的暂停。只扣除开赛至提交之间的暂停。
        $initialTime = $hasPauses ? $contest->getContestTime($start) : 0.0;
        $cells = $ranks = $lastSolve = $lastPublicSolve = $first = [];
        foreach ($this->replayEvents($contest, $teams, $stars, $limit, $now, $history, $includeOfficial) as $sub) {
            $tid = (int)$sub['teamid'];
            $pid = (int)$sub['probid'];
            if (!isset($problems[$pid])) {
                continue;
            }
            $result = $sub['result'];
            // 封榜期间连免罚的编译错误也显示为待定，避免从次数推断判定。本人仍需等待审核。
            $afterFreeze = $freeze !== null && $sub['rel_time'] >= $freeze;
            $pending = !$result || ($verificationRequired && !$sub['verified'])
                || ($frozen && $tid !== $viewer && $afterFreeze);
            $cell = $cells[$tid][$pid] ??= (new ScoreCache())->setContest($contest)
                ->setTeam($teams[$tid])->setProblem($problems[$pid]->getProblem());
            // 滚榜依赖封榜快照。封榜后即使已通过，后续尝试也要在当时的公开榜上保留为待定。
            if (!$cell->getIsCorrectPublic() && ($pending || $afterFreeze)) {
                $cell->setPendingPublic($cell->getPendingPublic() + 1);
            }
            if ($cell->getIsCorrectRestricted()) {
                continue;
            }
            if ($pending) {
                $cell->setPendingRestricted($cell->getPendingRestricted() + 1);
                // 更早的正式提交尚未判定，暂时不能认定后来者为首解。
                if (!isset($stars[$tid])) {
                    $first[$pid] = true;
                }
                continue;
            }
            if ($result === 'compiler-error' && !$compilePenalty) {
                continue;
            }
            $cell->setSubmissionsRestricted($cell->getSubmissionsRestricted() + 1);
            if (!$afterFreeze) {
                $cell->setSubmissionsPublic($cell->getSubmissionsRestricted());
            }
            if ($result !== 'correct') {
                continue;
            }

            $time = (float)$sub['rel_time'];
            // 时间轴按实际经过时间显示，正式赛的解题用时按 DOMjudge 规则扣除暂停区间。
            if ($hasPauses && !isset($stars[$tid])) {
                $time = max(0.0, $contest->getContestTime($start + $time) - $initialTime);
            }
            $cell->setIsCorrectRestricted(true)->setSolvetimeRestricted($time);
            if (!isset($stars[$tid]) && !isset($first[$pid])) {
                $cell->setIsFirstToSolve(true);
                $first[$pid] = true;
            }
            $rank = $ranks[$tid] ??= (new RankCache())->setContest($contest)->setTeam($teams[$tid]);
            $solve = Utils::scoretime($time, $seconds);
            $wrong = Utils::calcPenaltyTime(true, $cell->getSubmissionsRestricted(), $penalty, $seconds);
            $rank->setPointsRestricted($rank->getPointsRestricted() + $problems[$pid]->getPoints());
            $rank->setTotaltimeRestricted($rank->getTotaltimeRestricted() + $solve + $wrong);
            $lastSolve[$tid] = max($lastSolve[$tid] ?? 0, $solve);
            if (!$afterFreeze) {
                $cell->setIsCorrectPublic(true)->setSolvetimePublic($time);
                $rank->setPointsPublic($rank->getPointsRestricted())->setTotaltimePublic($rank->getTotaltimeRestricted());
                $lastPublicSolve[$tid] = $lastSolve[$tid];
            }
        }
        foreach ($ranks as $tid => $rank) {
            $rank->setSortKeyRestricted(ScoreboardService::getICPCScoreKey(
                $rank->getPointsRestricted(), $rank->getTotaltimeRestricted() + $teams[$tid]->getPenalty(), $lastSolve[$tid]
            ));
            $rank->setSortKeyPublic(ScoreboardService::getICPCScoreKey(
                $rank->getPointsPublic(), $rank->getTotaltimePublic() + $teams[$tid]->getPenalty(), $lastPublicSolve[$tid] ?? 0
            ));
        }

        return [array_merge(...array_values($cells)), $ranks, $frozen];
    }
}
