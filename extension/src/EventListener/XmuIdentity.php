<?php declare(strict_types=1);

namespace App\EventListener;

use App\Controller\API\SubmissionController as ApiSubmissions;
use App\Entity\{Contest, Submission, SubmissionSource, User};
use App\Service\XmuContestRegistration;
use App\Utils\Utils;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class XmuIdentity
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TokenStorageInterface $tokens,
    ) {}

    private static function category(?Contest $contest): ?string
    {
        $groups = $contest?->getTeamCategories();
        return $groups && $groups->count() === 1 ? $groups->first()->getExternalid() : null;
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -5)]
    public function activate(ControllerArgumentsEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof User || !in_array('team', $user->getRoleList(), true)
            || array_intersect(['admin', 'jury', 'judgehost'], $user->getRoleList())) {
            return;
        }
        $route = (string)$request->attributes->get('_route');
        $controller = $event->getController();
        $apiSubmit = is_array($controller) && $controller[0] instanceof ApiSubmissions
            && $controller[1] === 'addSubmissionAction';
        $api = str_starts_with($request->getPathInfo(), '/api/');
        if (!$api && !$apiSubmit && !str_starts_with($route, 'team_') && !str_starts_with($route, 'public_')
            && !str_starts_with($route, 'xmu_')) {
            return;
        }

        $team = $user->getTeam();
        $category = $team?->getCategory()?->getExternalid();
        if (!$user->getEnabled() || !$team?->getEnabled() || !in_array($category, ['xmu-solo', 'xmu-team'], true)) {
            throw new AccessDeniedHttpException('当前账号未启用或未分配参赛组别。');
        }
        $uid = $user->getUserid();
        $needsProfile = $category === 'xmu-solo' && !$this->em->getConnection()->fetchOne(
            'SELECT 1 FROM xmu_person WHERE userid = ?', [$uid]
        );
        $request->attributes->set('xmu', [
            'userId' => $uid, 'teamId' => $team->getTeamid(), 'category' => $category,
            'canSubmit' => !$needsProfile, 'needsProfile' => $needsProfile,
        ]);
        if (($route === 'team_submit' || $apiSubmit) && $needsProfile) {
            throw new AccessDeniedHttpException('请先填写个人资料。');
        }
        if ($apiSubmit) {
            $cid = $request->attributes->get('cid');
            $contest = is_string($cid) && $cid !== ''
                ? $this->em->getRepository(Contest::class)->findOneBy(['externalid' => $cid]) : null;
            if (self::category($contest) !== $category) {
                throw new AccessDeniedHttpException('账号与比赛组别不符。');
            }
        }
    }

    public static function checkSubmission(Request $request, Submission $submission, ?Connection $db = null): void
    {
        if (!in_array($submission->getSource(), [SubmissionSource::TEAM_PAGE, SubmissionSource::API], true)) {
            return;
        }
        $state = $request->attributes->get('xmu');
        if (!$state) {
            return; // 原生 Jury 导入等管理操作。
        }
        $team = $submission->getTeam();
        $group = self::category($submission->getContest());
        $late = $submission->getSubmittime() >= $submission->getContest()->getEndtime();
        $route = $request->attributes->get('_route');
        $practice = in_array($route, ['xmu_after_submit', 'xmu_after_form', 'xmu_problemset_submit', 'xmu_virtual_submit'], true);
        if ($late !== $practice) {
            throw new AccessDeniedHttpException('比赛状态已改变，请刷新本场比赛，解冻后可用 Submit 补题。');
        }
        if (!$state['canSubmit'] || $state['userId'] !== $submission->getUser()?->getUserid()
            || $team->getTeamid() !== $state['teamId'] || $group !== $state['category']) {
            throw new AccessDeniedHttpException('当前账号不能提交到这场比赛。');
        }
        if (!$practice && !$late && $db && !$db->fetchOne(
            'SELECT 1 FROM xmu_contest_registration WHERE cid = ? AND teamid = ?',
            [$submission->getContest()->getCid(), $team->getTeamid()]
        )) {
            throw new AccessDeniedHttpException('请先在比赛列表报名后再提交。');
        }
        if ($practice && $db) {
            $now = Utils::now();
            if ($db->fetchOne(
                'SELECT 1
                   FROM xmu_contest_registration r
                   JOIN contest c ON c.cid = r.cid
                  WHERE r.teamid = ?
                    AND c.enabled = 1 AND c.starttime_enabled = 1
                    AND c.activatetime <= ? AND c.starttime <= ? AND c.endtime > ?
                    AND (c.deactivatetime IS NULL OR c.deactivatetime > ?)
                  LIMIT 1',
                [$team->getTeamid(), $now, $now, $now, $now]
            )) {
                throw new AccessDeniedHttpException(XmuContestRegistration::LIVE_PROBLEMSET_SUBMIT_DENIED);
            }
        }
    }
}
