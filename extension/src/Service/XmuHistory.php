<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, User};
use App\EventListener\XmuSubmissionAccessListener;
use App\Utils\Utils;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, NotFoundHttpException};

final class XmuHistory
{
    public function __construct(
        private readonly Connection $db,
        private readonly Security $security,
        private readonly XmuPractice $practice,
        private readonly XmuVirtualService $virtual,
    ) {}

    private function canRead(Contest $contest): bool
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->getEnabled() || !$this->security->isGranted('IS_AUTHENTICATED_FULLY')
            || !$this->practice->available($contest)) {
            return false;
        }
        $staff = $this->security->isGranted('ROLE_ADMIN') || $this->security->isGranted('ROLE_JURY');
        if (!$staff && (!$user->getTeam()?->getEnabled() || $this->practice->hasLiveContest())) {
            return false;
        }
        $now = Utils::now();
        return !$this->db->fetchOne(
            'SELECT 1 FROM xmu_virtual_participation WHERE cid = ? AND teamid = ? AND starttime <= ? AND endtime > ?',
            [$contest->getCid(), $user->getTeamId(), $now, $now]
        );
    }

    /** 每格默认打开首次通过的提交，未通过时打开最后一次尝试。榜单查询不读源码。 */
    public function links(Contest $contest): array
    {
        if (!$this->canRead($contest)) {
            return [];
        }
        $rows = $this->db->iterateAssociative(
            'SELECT s.slot, s.probid, s.source_id, s.result
               FROM xmu_history_submission s JOIN xmu_history_detail d USING (cid, source_id)
              WHERE s.cid = ? ORDER BY s.rel_time, s.source_id', [$contest->getCid()]
        );
        $links = $solved = [];
        foreach ($rows as $row) {
            $id = -(int)$row['slot'];
            $pid = (int)$row['probid'];
            if (empty($solved[$id][$pid])) {
                $links[$id][$pid] = (int)$row['source_id'];
                $solved[$id][$pid] = $row['result'] === 'correct';
            }
        }
        return $links;
    }

    public function submission(Contest $contest, int $pid, int $submitId): array
    {
        if (!$this->canRead($contest)) {
            throw new AccessDeniedHttpException(XmuSubmissionAccessListener::DENIED_MESSAGE);
        }
        $cid = $contest->getCid();
        $selected = $this->db->fetchAssociative(
            'SELECT s.slot, s.source_id, s.rel_time, s.result, d.language, d.sourcecode,
                    d.score, d.time_ms, d.memory_kib, d.diagnostics, d.tests
               FROM xmu_history_submission s JOIN xmu_history_detail d USING (cid, source_id)
              WHERE s.cid = ? AND s.probid = ? AND s.source_id = ?', [$cid, $pid, $submitId]
        );
        if (!$selected) {
            throw new NotFoundHttpException();
        }
        $versions = $this->db->fetchAllAssociative(
            'SELECT s.source_id, s.rel_time, s.result, d.language
               FROM xmu_history_submission s JOIN xmu_history_detail d USING (cid, source_id)
              WHERE s.cid = ? AND s.probid = ? AND s.slot = ?
              ORDER BY s.rel_time, s.source_id', [$cid, $pid, $selected['slot']]
        );
        $name = $this->virtual->historicalTeams($contest)[-(int)$selected['slot']]->getName();
        $selected['tests'] = json_decode($selected['tests'], true, flags: JSON_THROW_ON_ERROR);
        return ['selected' => $selected, 'versions' => $versions, 'name' => $name];
    }
}
