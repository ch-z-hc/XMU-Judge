<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, Team};
use App\Utils\{FreezeData, Utils};
use App\Utils\Scoreboard\{Filter, Scoreboard};
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\{Request, Response};

#[AsDecorator(decorates: ScoreboardService::class)]
final class XmuScoreboardService extends ScoreboardService
{
    public function __construct(
        EntityManagerInterface $em,
        DOMJudgeService $dj,
        ConfigurationService $config,
        LoggerInterface $logger,
        private readonly XmuContestRegistration $registration,
        private readonly ?XmuContestFormat $formats = null,
    ) {
        parent::__construct($em, $dj, $config, $logger);
    }

    public function getScoreboardTwigData(
        ?Request $request,
        ?Response $response,
        string $refreshUrl,
        bool $jury,
        bool $public,
        bool $static,
        ?Contest $contest = null,
        ?Scoreboard $scoreboard = null,
        bool $forceUnfrozen = false,
    ): array {
        $data = parent::getScoreboardTwigData(
            $request, $response, $refreshUrl, $jury, $public, $static, $contest, $scoreboard, $forceUnfrozen
        );
        $active = $contest ?? $data['current_contest'] ?? null;
        $board = $scoreboard ?? $data['scoreboard'] ?? null;
        $format = $active instanceof Contest && $active->getCid() !== null && $this->formats !== null
            ? $this->formats->get($active->getCid())
            : XmuContestFormat::ICPC;
        $data['xmuContestFormat'] = $format;
        $data['xmuCcpc'] = XmuContestFormat::ccpcLayout(
            $board instanceof Scoreboard ? $board : null,
            $active instanceof Contest ? $active : null,
            $format,
            $jury
        );
        return $data;
    }

    /**
     * 为已结束的校内比赛生成精简的榜单回放数据，供顶部进度条实时拖动重算。
     *
     * @return array<string, mixed>
     */
    public function getReplayData(Contest $contest, XmuVirtualService $virtual, ?int $viewerTeamId = null, ?float $now = null): array
    {
        $now ??= Utils::now();
        $stars = $virtual->starredTeams($contest->getCid(), $now);
        $historicalTeams = $virtual->historicalTeams($contest);
        $history = (bool)$historicalTeams;
        [$teams, $stars] = $this->replayTeams($contest, $historicalTeams, $stars);

        $duration = max(1, (int)round((float)$contest->getEndtime() - (float)$contest->getStarttime()));
        $freeze = $contest->getFreezetime();
        $freezeAt = $freeze === null
            ? $duration
            : max(0, min($duration, (int)round((float)$freeze - (float)$contest->getStarttime())));

        $problems = [];
        $probIndex = [];
        foreach (array_values($this->getProblems($contest)) as $i => $cp) {
            $probIndex[$cp->getProbid()] = $i;
            $problems[] = [
                'alias' => $cp->getShortname(),
                'title' => $cp->getProblem()->getName(),
                'color' => $cp->getColor() ?: '#ffffff',
            ];
        }

        $teamList = [];
        $teamIndex = [];
        $idx = 0;
        foreach ($teams as $tid => $team) {
            $teamIndex[$tid] = $idx++;
            $teamList[] = [
                'id' => (string)$tid,
                'name' => $team->getEffectiveName(),
                'school' => $team->getAffiliation()?->getName() ?? '',
                'official' => !isset($stars[$tid]),
                'own' => $viewerTeamId !== null && $tid === $viewerTeamId,
            ];
        }

        $penalty = $history ? XmuVirtualService::HISTORY_PENALTY : (int)$this->config->get('penalty_time');
        $compilePenalty = $history || (bool)$this->config->get('compile_penalty');
        $scoreInSeconds = (bool)$this->config->get('score_in_seconds');
        $verificationRequired = (bool)$this->config->get('verification_required');
        $start = (float)$contest->getStarttime();
        $hasPauses = !$history && !$contest->getRemovedIntervals()->isEmpty();
        $initialTime = $hasPauses ? $contest->getContestTime($start) : 0.0;

        $events = [];
        foreach ($virtual->replayEvents($contest, $teams, $stars, null, $now, $history, true) as $sub) {
            $tid = (int)$sub['teamid'];
            $pid = (int)$sub['probid'];
            if (!isset($teamIndex[$tid], $probIndex[$pid])) {
                continue;
            }
            $result = $sub['result'];
            if (!$result || ($verificationRequired && !$sub['verified'])) {
                continue;
            }
            if ($result === 'compiler-error' && !$compilePenalty) {
                continue;
            }
            $time = (float)$sub['rel_time'];
            if ($hasPauses && !isset($stars[$tid])) {
                $time = max(0.0, $contest->getContestTime($start + $time) - $initialTime);
            }
            $code = match ($result) {
                'correct' => 'AC',
                'compiler-error' => 'CE',
                'timelimit' => 'TLE',
                'memory-limit' => 'MLE',
                'run-error' => 'RE',
                'output-limit' => 'OLE',
                default => 'WA',
            };
            $events[] = [$teamIndex[$tid], $probIndex[$pid], round($time, 3), $code];
        }

        $format = $contest->getCid() !== null && $this->formats !== null
            ? $this->formats->get($contest->getCid())
            : XmuContestFormat::ICPC;

        return [
            'title' => $contest->getName(),
            'duration' => $duration,
            'freezeAt' => $freezeAt,
            'format' => $format,
            'penalty' => $penalty * 60,
            'compilePenalty' => $compilePenalty,
            'scoreInSeconds' => $scoreInSeconds,
            'solo' => $contest->getTeamCategories()->count() === 1
                && $contest->getTeamCategories()->first()->getExternalid() === 'xmu-solo',
            'problems' => $problems,
            'teams' => $teamList,
            'events' => $events,
        ];
    }

    /**
     * 仅展示已报名本场比赛的个人 / 队伍（同时兼容历史赛中已有赛内提交的记录）。
     *
     * @return Team[]
     */
    protected function getTeamsInOrder(
        Contest $contest,
        bool $jury = false,
        ?Filter $filter = null,
        bool $restricted = false
    ): array {
        $teams = parent::getTeamsInOrder($contest, $jury, $filter, $restricted);
        if (!$teams) {
            return [];
        }
        $allowed = $this->registration->scoreboardTeamIds($contest->getCid());
        if (!$allowed) {
            return [];
        }
        return array_intersect_key($teams, $allowed);
    }

    /** @return array<string, mixed> */
    public function getPracticeTwigData(
        Contest $contest, XmuVirtualService $virtual, ?int $teamId, ?float $elapsedLimit = null, ?float $now = null,
        ?Filter $filter = null, ?float $vpDuration = null
    ): array {
        $data = $this->getPracticeScoreboard(
            $contest, $virtual, $elapsedLimit, $now, $teamId, $filter, vpDuration: $vpDuration
        );
        $data += $this->getScoreboardTwigData(null, null, '', false, false, false, $contest, $data['scoreboard']);
        unset($data['refresh']);
        if (!empty($data['xmuHistory'])) {
            $data['showPending'] = true;
        }
        if ($filter !== null) {
            $data['scoreFilter'] = $filter;
        } else {
            $data['filterValues'] = ['categories' => [], 'affiliations' => [], 'countries' => []];
        }
        return $data + [
            'current_contest' => $contest, 'jury' => false, 'public' => false,
            'xmuArchive' => true, 'myTeamId' => $teamId,
        ];
    }

    /** 题卡统计和榜单仅回放相同的可见队伍。 */
    private function replayTeams(Contest $contest, array $historicalTeams, array $stars): array
    {
        $teams = $historicalTeams + $this->getTeamsInOrder($contest, restricted: true);
        if ($stars) {
            $participants = $this->em->createQueryBuilder()
                ->select('t, tc, ta')->from(Team::class, 't', 't.teamid')
                ->join('t.category', 'tc')->leftJoin('t.affiliation', 'ta')
                ->where('t.teamid IN (:ids) AND t.enabled = 1 AND tc.visible = 1')
                ->setParameter('ids', array_keys($stars))->getQuery()->getResult();
            $teams += $participants;
            $stars = array_intersect_key($stars, $participants);
        }
        return [$teams, $stars];
    }

    public function getVirtualProblemStats(
        Contest $contest, XmuVirtualService $virtual, float $elapsed, float $now, ?float $vpDuration = null
    ): array {
        if (!$this->config->get('show_public_stats')) {
            return [];
        }
        $historicalTeams = $virtual->historicalTeams($contest);
        $stars = $virtual->starredTeams($contest->getCid(), $now);
        [$teams, $stars] = $this->replayTeams($contest, $historicalTeams, $stars);
        return $virtual->replayProblemStats($contest, $teams, $stars, $elapsed, $now, (bool)$historicalTeams, $vpDuration);
    }

    /**
     * 赛后与积分榜共用正式成绩。积分榜不展示打星队和导入的历史回放。
     *
     * @return array{scoreboard: Scoreboard, xmuStars: array<int, true>, xmuHistory?: bool}
     */
    public function getPracticeScoreboard(
        Contest $contest, XmuVirtualService $virtual, ?float $elapsedLimit = null, ?float $now = null,
        ?int $viewer = null, ?Filter $filter = null, bool $officialOnly = false, ?float $vpDuration = null
    ): array {
        $now ??= Utils::now();
        $stars = $officialOnly ? [] : $virtual->starredTeams($contest->getCid(), $now);
        $historicalTeams = $officialOnly ? [] : $virtual->historicalTeams($contest);
        $history = (bool)$historicalTeams;
        // 仅当原生缓存可能包含补题或赛前提交时，在解冻后按完整赛时重放正式成绩。
        if (!$history && $elapsedLimit === null && $contest->getFreezeData()->showFinal()
            && $this->registration->needsScoreboardReplay($contest)) {
            $elapsedLimit = $contest->getEndtime() - $contest->getStarttime();
            $vpDuration = null;
        }
        if (!$stars && !$history && $elapsedLimit === null) {
            return ['scoreboard' => $this->getScoreboard($contest, filter: $filter), 'xmuStars' => []];
        }

        [$teams, $stars] = $this->replayTeams($contest, $historicalTeams, $stars);
        // 首解取决于全场时间轴。筛选只能改变榜单中显示的队伍。
        [$cells, $ranks, $frozen] = $virtual->replayScores(
            $contest, $teams, $stars, $elapsedLimit, $now, $history, $viewer, $vpDuration
        );
        if ($filter && $filter->getFilteredOn()) {
            $teams = array_filter($teams, static fn(Team $team) =>
                (!$filter->categories || in_array($team->getCategory()?->getCategoryid(), $filter->categories, true))
                && (!$filter->affiliations || in_array($team->getAffiliation()?->getAffilid(), $filter->affiliations, true))
                && (!$filter->countries || in_array($team->getAffiliation()?->getCountry(), $filter->countries, true))
            );
            $stars = array_intersect_key($stars, $teams);
            $cells = array_filter($cells, static fn($cell) => isset($teams[$cell->getTeam()->getTeamid()]));
            $ranks = array_intersect_key($ranks, $teams);
        }
        if (!$history && $elapsedLimit === null) {
            foreach ($this->getScorecache($contest) as $cell) {
                $id = $cell->getTeam()->getTeamid();
                if (isset($teams[$id]) && !isset($stars[$id])) {
                    $cells[] = $cell;
                }
            }
            foreach ($this->getRankcache($contest) as $rank) {
                $id = $rank->getTeam()->getTeamid();
                if (isset($teams[$id]) && !isset($stars[$id])) {
                    $ranks[$id] = $rank;
                }
            }
        }

        $keys = [];
        foreach ($teams as $id => $team) {
            $keys[$id] = isset($ranks[$id]) ? $ranks[$id]->getSortKeyRestricted() : '.';
        }
        uksort($teams, static function (int $a, int $b) use ($keys, $teams, $elapsedLimit): int {
            $order = strcmp($keys[$b], $keys[$a]);
            if ($order !== 0) {
                return $order;
            }
            // 终榜并列的历史选手保留原榜顺序。回放时按当前名字排序，避免透露最终顺序。
            if ($elapsedLimit === null && ($a < 0 || $b < 0)) {
                return ($b < 0) <=> ($a < 0);
            }
            return strnatcasecmp($teams[$a]->getEffectiveName(), $teams[$b]->getEffectiveName());
        });
        $freezeData = new FreezeData($contest);
        if ($elapsedLimit !== null) {
            // 回放的成绩已按观看者过滤，只调整封榜提示，保留原赛的终榜读取方式。
            $freezeData->setForceValue(FreezeData::KEY_SHOW_FROZEN, $frozen);
        }
        $board = new Scoreboard(
            $contest, $teams, $this->getCategories(false), $this->getProblems($contest),
            $cells, $ranks, $freezeData, false,
            $history ? XmuVirtualService::HISTORY_PENALTY : (int)$this->config->get('penalty_time'),
            $history || (bool)$this->config->get('score_in_seconds')
        );

        // 没有正式队时保留 DOMjudge 的自然名次，避免所有打星队都显示为 *1。
        if (count($stars) === count($teams)) {
            return ['scoreboard' => $board, 'xmuStars' => $stars, 'xmuHistory' => $history];
        }

        // 同分同名次。每支打星队只与成绩更好的正式队比较。
        $ahead = 0;
        $place = 1;
        $previous = null;
        foreach ($board->getScores() as $id => $score) {
            if ($keys[$id] !== $previous) {
                $place = $ahead + 1;
                $previous = $keys[$id];
            }
            $score->rank = $place;
            if (!isset($stars[$id])) {
                ++$ahead;
            }
        }
        return ['scoreboard' => $board, 'xmuStars' => $stars, 'xmuHistory' => $history];
    }
}
