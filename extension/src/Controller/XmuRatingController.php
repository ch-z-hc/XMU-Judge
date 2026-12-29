<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Contest, ContestProblem, ScoreboardType, User};
use App\Service\{DOMJudgeService, XmuRating, XmuScoreboardService, XmuVirtualService};
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\{ArrayParameterType, Connection};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class XmuRatingController extends AbstractController
{
    #[Route('/public/rating/{type}', name: 'xmu_rating', requirements: ['type' => 'solo|team'], methods: ['GET'])]
    public function index(
        Request $request, EntityManagerInterface $em, DOMJudgeService $dj,
        XmuScoreboardService $scoreboards, XmuVirtualService $virtual, ?string $type = null
    ): Response {
        $user = $this->getUser();
        if (!$type) {
            $category = $user instanceof User ? $user->getTeam()?->getCategory() : null;
            $category ??= $dj->getCurrentContest(onlyPublic: true)?->getTeamCategories()->first() ?: null;
            $type = $category?->getExternalid() === 'xmu-team' ? 'team' : 'solo';
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai'));
        $year = $request->query->getInt('year', (int)$now->format('Y'));
        $years = [(int)$now->format('Y') => true];
        $db = $em->getConnection();
        $declared = $db->fetchAllKeyValue('SELECT cid, declared_at FROM xmu_rated_contest');
        $contests = !$declared ? [] : $em->createQueryBuilder()
            ->select('c', 'category')->from(Contest::class, 'c')->join('c.team_categories', 'category')
            ->where('c.enabled = true AND c.public = true AND c.openToAllTeams = false')
            ->andWhere('c.cid IN (:declared)')->setParameter('declared', array_keys($declared))
            ->andWhere('c.endtime <= :now AND c.activatetime <= :now')
            ->setParameter('now', $now->getTimestamp())->orderBy('c.starttime', 'DESC')
            ->addOrderBy('c.cid', 'DESC')->getQuery()->getResult();

        $stages = [];
        foreach ($contests as $contest) {
            $groups = $contest->getTeamCategories();
            $freeze = $contest->getFreezeData();
            if (!$freeze->started() || !$freeze->stopped() || !$freeze->showFinal() || $groups->count() !== 1
                || $contest->getScoreboardType() !== ScoreboardType::PASS_FAIL) {
                continue;
            }
            $group = $groups->first()->getExternalid();
            if (!in_array($group, ['xmu-solo', 'xmu-team'], true)) {
                continue;
            }
            if (in_array($contest->getExternalid(), ['xmu-history-1', 'xmu-history-2'], true)
                || ($declared[$contest->getCid()] ?? INF) >= $contest->getStarttime()) {
                continue;
            }
            $date = $now->setTimestamp((int)$contest->getStarttime());
            $season = (int)$date->format('Y');
            $years[$season] = true;
            if ($season !== $year || $group !== 'xmu-' . $type || count($stages) >= XmuRating::WINDOW) {
                continue;
            }
            $stage = $this->readStage($contest, $group, $scoreboards, $db, $virtual);
            if (!$stage) {
                continue;
            }
            $stage['date'] = $date->format('m-d');
            $stages[] = $stage;
        }
        if (!isset($years[$year])) {
            throw $this->createNotFoundException('找不到该赛季。');
        }
        krsort($years);
        $result = XmuRating::calculate($stages);
        if ($type === 'solo' && $year === (int)$now->format('Y')) {
            $result['ratings'] = XmuRating::withPlayers($result['ratings'], $this->players($db));
        }
        return $this->render('public/xmu_rating.html.twig', $result + [
            'type' => $type, 'year' => $year, 'years' => array_keys($years),
        ]);
    }

    /** 个人资料按账号关联。与赛季成绩页一样，排除共用账号和兼任其他角色的选手。 */
    private function players(Connection $db): array
    {
        return $db->fetchAllAssociativeIndexed(
            "SELECT t.teamid, COALESCE(t.display_name, t.name) AS name, p.full_name, p.college, p.gender
             FROM `user` u
             JOIN team t ON t.teamid = u.teamid AND t.enabled = 1 AND u.enabled = 1
             JOIN team_category c ON c.categoryid = t.categoryid AND c.visible = 1 AND c.externalid = 'xmu-solo'
             JOIN userrole ur ON ur.userid = u.userid
             JOIN `role` r ON r.roleid = ur.roleid AND r.`role` = 'team'
             LEFT JOIN xmu_person p ON p.userid = u.userid
             WHERE (t.externalid IS NULL OR t.externalid NOT LIKE 'xmu-demo-%')
               AND NOT EXISTS (SELECT 1 FROM `user` u2 WHERE u2.teamid = t.teamid AND u2.userid <> u.userid AND u2.enabled = 1)
               AND NOT EXISTS (SELECT 1 FROM userrole ur2 WHERE ur2.userid = u.userid AND ur2.roleid <> ur.roleid)
             ORDER BY name, t.teamid"
        );
    }

    private function readStage(
        Contest $contest, string $group, XmuScoreboardService $scoreboards, Connection $db, XmuVirtualService $virtual
    ): ?array {
        $board = $scoreboards->getPracticeScoreboard($contest, $virtual, officialOnly: true)['scoreboard'];
        if (!$board) {
            return null;
        }
        // 公开榜包含允许提交的题目。零分题不计；原生 numPoints 是题目分值之和。
        $problems = array_filter($board->getProblems(), static fn(ContestProblem $p) => $p->getPoints() > 0);
        if (!$problems) {
            return null;
        }
        // 编译错误不计罚时，但属于参赛记录。改期前已标记的补题始终排除。
        $submissions = $db->fetchAllAssociative(
            'SELECT DISTINCT s.teamid, s.probid FROM submission s
               LEFT JOIN xmu_upsolve u ON u.submitid = s.submitid
              WHERE s.cid = ? AND s.valid = 1 AND u.submitid IS NULL
                AND s.submittime >= ? AND s.submittime < ? AND s.probid IN (?)',
            [$contest->getCid(), $contest->getStarttime(), $contest->getEndtime(), array_keys($problems)],
            [3 => ArrayParameterType::INTEGER]
        );
        $attempted = [];
        foreach ($submissions as $entry) {
            $attempted[$entry['teamid']][$entry['probid']] = true;
        }
        $matrix = $board->getMatrix();
        $rows = [];
        $solvers = 0;
        foreach ($board->getScores() as $score) {
            $team = $score->team;
            if ($team->getCategory()?->getExternalid() !== $group ||
                str_starts_with($team->getExternalid() ?? '', 'xmu-demo-')) {
                continue;
            }
            $id = $team->getTeamid();
            $solved = 0;
            foreach ($attempted[$id] ?? [] as $pid => $_) {
                if ($matrix[$id][$pid]->isCorrect ?? false) {
                    $solved++;
                }
            }
            $solvers += (int)($solved > 0);
            $rows[] = [
                'id' => $id, 'name' => $team->getEffectiveName(), 'rank' => $score->rank,
                'solved' => $solved, 'penalty' => $score->totalTime, 'participated' => isset($attempted[$id]),
            ];
        }
        if ($solvers < XmuRating::MIN_SOLVERS) {
            return null;
        }
        return ['cid' => $contest->getCid(), 'name' => $contest->getName(), 'problems' => count($problems), 'rows' => $rows];
    }
}
