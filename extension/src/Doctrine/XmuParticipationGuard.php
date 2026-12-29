<?php declare(strict_types=1);

namespace App\Doctrine;

use App\Controller\API\UserController;
use App\DataTransferObject\AddTeam;
use App\EventListener\XmuIdentity;
use App\Service\XmuContestRegistration;
use App\Entity\{Contest, ScoreboardType, Submission, SubmissionSource, Team, TeamCategory, User};
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\Event\{OnFlushEventArgs, PostPersistEventArgs, PostUpdateEventArgs};
use Doctrine\ORM\Events;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\{ControllerArgumentsEvent, FinishRequestEvent};
use Symfony\Component\HttpKernel\Exception\{BadRequestHttpException, ConflictHttpException};
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
final class XmuParticipationGuard implements EventSubscriberInterface
{
    private const TYPES = ['xmu-solo', 'xmu-team'];
    private const TEAM_ERROR = '请选择个人组或团队组。批量导入时，group_ids 只填 xmu-solo 或 xmu-team 其中一项。';
    private ?Connection $locked = null;

    public function __construct(private readonly RequestStack $requests) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER_ARGUMENTS => ['checkGroups', -10],
            KernelEvents::FINISH_REQUEST => 'releaseLock',
        ];
    }

    // 原生 JSON 导入只保留 group_ids[0]，必须在此之前拒绝多选。
    public function checkGroups(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->isMethod('POST')) {
            return;
        }
        $first = $event->getArguments()[0] ?? null;
        if ($first instanceof AddTeam) {
            self::requireGroup($first->groupIds);
            return;
        }
        $controller = $event->getController();
        if (is_array($controller) && $controller[0] instanceof UserController && $controller[1] === 'addTeamsAction') {
            $file = $request->files->get('json');
        } elseif ($request->attributes->get('_route') === 'jury_import_export'
            && ($request->request->all('json_import')['type'] ?? null) === 'teams') {
            $file = $request->files->all('json_import')['file'] ?? null;
        }
        if (isset($file) && $file->isValid()) {
            $content = $file->getContent();
            try {
                $rows = json_decode($content, true) ?? Yaml::parse($content, Yaml::PARSE_DATETIME);
            } catch (ParseException) {
                return; // 由 DOMjudge 报告上传文件的语法错误。
            }
            foreach (is_array($rows) ? $rows : [] as $row) {
                self::requireGroup($row['group_ids'] ?? []);
            }
        }
    }

    private static function requireGroup(mixed $ids): void
    {
        if (!is_array($ids) || count($ids) !== 1 || !in_array($ids[0] ?? null, self::TYPES, true)) {
            throw new BadRequestHttpException(self::TEAM_ERROR);
        }
    }

    // DOMjudge 在 preUpdate 重算相对时间。此时已写入最终时间并持有比赛行锁，抛错仍会回滚整次修改。
    public function postUpdate(PostUpdateEventArgs $event): void
    {
        $contest = $event->getObject();
        if (!$contest instanceof Contest || !$this->requests->getMainRequest()) {
            return;
        }
        $em = $event->getObjectManager();
        $changes = $em->getUnitOfWork()->getEntityChangeSet($contest);
        foreach (['enabled', 'starttimeEnabled', 'activatetime', 'starttime', 'endtime', 'deactivatetime'] as $field) {
            if (!isset($changes[$field])) {
                continue;
            }
            [$old, $new] = $changes[$field];
            if ($old !== null && $new !== null && (float)$old === (float)$new) {
                continue;
            }
            try {
                $db = $em->getConnection();
                // 只检查本次推迟会移出原赛时段的正式提交。提前开赛或校正旧的赛前记录不受影响。
                $oldStart = $changes['starttime'][0] ?? null;
                $oldEnd = $changes['endtime'][0] ?? $contest->getEndtime();
                $newStart = $contest->getStarttime(false);
                if ($oldStart !== null && $newStart > $oldStart && $db->fetchOne(
                    'SELECT 1 FROM submission s LEFT JOIN xmu_upsolve u USING(submitid)
                      WHERE s.cid = ? AND s.valid = 1 AND u.submitid IS NULL
                        AND s.submittime >= ? AND s.submittime < ? LIMIT 1 LOCK IN SHARE MODE',
                    [$contest->getCid(), $oldStart, min($newStart, $oldEnd)]
                )) {
                    throw new BadRequestHttpException('新的开赛时间晚于已有正式提交，请将开赛时间设在首次提交时或之前。');
                }
                // 补题也先锁比赛。等改期拿到行锁后，用最终截止时间核对期间已提交的补题。
                if (isset($changes['endtime']) && $db->fetchOne(
                    'SELECT 1 FROM submission s JOIN xmu_upsolve u USING(submitid)
                      WHERE s.cid = ? AND s.submittime < ? LIMIT 1 LOCK IN SHARE MODE',
                    [$contest->getCid(), $contest->getEndtime()]
                )) {
                    throw new BadRequestHttpException('新的结束时间会把补题计入正式排名，请保留原截止时间。');
                }
                (new XmuContestRegistration($db))->checkRescheduled(
                    $contest->getCid(), !empty($changes['enabled'][1])
                );
            } catch (\DomainException $e) {
                throw new ConflictHttpException($e->getMessage(), $e);
            } catch (RetryableException $e) {
                throw new ConflictHttpException('参赛信息正在更新，请稍后重试。', $e);
            }
            return;
        }
    }

    // onFlush 的准入检查早于写入事务。正式提交取得比赛外键锁后，用当前读复查等待期间的改期。
    public function postPersist(PostPersistEventArgs $event): void
    {
        $submission = $event->getObject();
        if (!$submission instanceof Submission || !$this->requests->getMainRequest()?->attributes->get('xmu')
            || !in_array($submission->getSource(), [SubmissionSource::TEAM_PAGE, SubmissionSource::API], true)) {
            return;
        }
        $at = $submission->getSubmittime();
        $contest = $submission->getContest();
        if ($at >= $contest->getEndtime()) {
            return; // 补题与虚拟参赛已在提交之前锁定原赛。
        }
        if (!$event->getObjectManager()->getConnection()->fetchOne(
            'SELECT 1 FROM contest c JOIN xmu_contest_registration r USING(cid)
              WHERE c.cid = ? AND r.teamid = ? AND c.enabled AND c.starttime_enabled
                AND c.activatetime <= ? AND c.starttime <= ? AND c.endtime > ?
                AND (c.deactivatetime IS NULL OR c.deactivatetime > ?) LOCK IN SHARE MODE',
            [$contest->getCid(), $submission->getTeam()->getTeamid(), $at, $at, $at, $at]
        )) {
            throw new ConflictHttpException(XmuContestRegistration::CHANGED);
        }
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        // 原生数据库安装、升级和 fixtures 没有 HTTP 请求。
        if (!$this->requests->getCurrentRequest()) {
            return;
        }
        $em = $event->getObjectManager();
        $uow = $em->getUnitOfWork();
        $users = [];
        $contests = [];
        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof TeamCategory && in_array($entity->getExternalid(), self::TYPES, true)) {
                throw new BadRequestHttpException('个人组和团队组不能删除。');
            }
        }
        foreach ([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates()] as $entity) {
            $new = $uow->isScheduledForInsert($entity);
            $changes = $uow->getEntityChangeSet($entity);
            if ($entity instanceof Submission && $new) {
                XmuIdentity::checkSubmission($this->requests->getMainRequest(), $entity, $em->getConnection());
            }
            if ($entity instanceof TeamCategory && !$new &&
                in_array($changes['externalid'][0] ?? $entity->getExternalid(), self::TYPES, true) &&
                (isset($changes['externalid']) || isset($changes['name']) || !$entity->getVisible())) {
                throw new BadRequestHttpException('不能重命名或隐藏个人组和团队组，也不能更改其外部 ID。');
            }
            if ($entity instanceof Contest && ($new || isset($changes['openToAllTeams']) || isset($changes['scoreboardType']))) {
                $contests[] = $entity;
            } elseif ($entity instanceof Team && ($new || isset($changes['category']))) {
                if (!$new && $em->getConnection()->fetchOne(
                    'SELECT 1 FROM xmu_roster r JOIN `user` u ON u.userid = r.userid
                     WHERE r.teamid = ? OR u.teamid = ? LIMIT 1', [$entity->getTeamid(), $entity->getTeamid()]
                )) {
                    throw new BadRequestHttpException('请先在「绑定队员」中解除绑定，再更改参赛组别。');
                }
                if (!$new && $em->getRepository(Submission::class)->count(['team' => $entity])) {
                    throw new BadRequestHttpException('已有提交记录，不能更改参赛组别。');
                }
                $category = $entity->getCategory();
                $id = $category?->getExternalid();
                if ($category && !$category->getVisible() && in_array($id, ['system', 'jury'], true)) {
                    continue;
                }
                self::requireGroup([$id]);
            } elseif ($entity instanceof User && ($new || isset($changes['team']) || isset($changes['enabled']))) {
                if (!$new && isset($changes['team']) && $em->getConnection()->fetchOne(
                    'SELECT 1 FROM xmu_roster WHERE userid = ?', [$entity->getUserid()]
                )) {
                    throw new BadRequestHttpException('请先在「团队成员与个人资料」中解除该账号的绑定。');
                }
                $users[] = $entity;
            }
        }
        foreach ([...$uow->getScheduledCollectionUpdates(), ...$uow->getScheduledCollectionDeletions()] as $collection) {
            $owner = $collection->getOwner();
            $field = $collection->getMapping()['fieldName'];
            if ($owner instanceof User && $field === 'user_roles') {
                $users[] = $owner;
            } elseif ($owner instanceof Contest && $field === 'team_categories' && !$uow->isScheduledForDelete($owner)) {
                if ($owner->getCid() && $collection->getDeleteDiff() &&
                    $em->getRepository(Submission::class)->count(['contest' => $owner])) {
                    throw new BadRequestHttpException('比赛已有提交记录，不能更改比赛类型。');
                }
                $contests[] = $owner;
            }
        }
        foreach ($contests as $contest) {
            $groups = $contest->getTeamCategories();
            if ($contest->isOpenToAllTeams() || $contest->getScoreboardType() !== ScoreboardType::PASS_FAIL
                || count($groups) !== 1 || !in_array($groups->first()->getExternalid(), self::TYPES, true)) {
                throw new BadRequestHttpException('请在「比赛」中新建 ICPC 比赛，选择个人组或团队组。');
            }
        }

        // setTeam() 并不更新反向集合，同时检查本批待写入账号与已有账号。
        $players = [];
        foreach ($users as $user) {
            $team = $user->getTeam();
            if ($uow->isScheduledForDelete($user) || !self::isPlayer($user)) {
                continue;
            }
            if (!$team) {
                throw new BadRequestHttpException('请为此账号选择个人选手或队伍。');
            }
            self::requireGroup([$team->getCategory()?->getExternalid()]);
            $key = spl_object_id($team);
            if (isset($players[$key]) && $players[$key] !== $user) {
                throw new BadRequestHttpException('该选手或队伍已有参赛账号。如需更换，请先停用原账号。');
            }
            $players[$key] = $user;
        }
        foreach ($players as $player) {
            $team = $player->getTeam();
            if ($team->getTeamid() === null) {
                continue;
            }
            // onFlush 早于事务开始。仅在绑定选手时串行检查，防止并发创建两个登录。
            if (!$this->locked) {
                $conn = $em->getConnection();
                if ((int)$conn->fetchOne("SELECT GET_LOCK('xmu-player-binding', 5)") !== 1) {
                    throw new BadRequestHttpException('正在保存其他账号的参赛信息，请稍后重试。');
                }
                $this->locked = $conn;
            }
            foreach ($em->getRepository(User::class)->findBy(['team' => $team, 'enabled' => true]) as $other) {
                if ($other !== $player && $other->getTeam() === $team && !$uow->isScheduledForDelete($other)
                    && self::isPlayer($other)) {
                    throw new BadRequestHttpException('该选手或队伍已有参赛账号。如需更换，请先停用原账号。');
                }
            }
        }
    }

    private static function isPlayer(User $user): bool
    {
        $roles = $user->getRoleList();
        return $user->getEnabled() && in_array('team', $roles, true)
            && !array_intersect($roles, ['admin', 'jury', 'judgehost']);
    }

    public function releaseLock(FinishRequestEvent $event): void
    {
        if ($event->isMainRequest() && $this->locked) {
            $this->locked->fetchOne("SELECT RELEASE_LOCK('xmu-player-binding')");
            $this->locked = null;
        }
    }
}
