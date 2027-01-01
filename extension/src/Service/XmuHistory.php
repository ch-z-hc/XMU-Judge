<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, User};
use App\EventListener\XmuSubmissionAccessListener;
use App\Utils\Utils;
use Doctrine\DBAL\{ArrayParameterType, Connection};
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, NotFoundHttpException};

final class XmuHistory
{
    // 详情和列表按同一学号关联启用的账号，未匹配时只展示末 4 位。
    private const PLAYER = 'JOIN xmu_history_player h ON h.cid = s.cid AND h.slot = s.slot
                  LEFT JOIN xmu_person p ON p.student_number = h.student_number
                  LEFT JOIN user u ON u.userid = p.userid AND u.enabled = 1';

    private const LANGID_SQL = "CASE
                       WHEN d.language = 'GNU C++23' THEN 'cpp23'
                       WHEN SUBSTRING_INDEX(d.language, ' ', 1) = 'C++' THEN 'cpp'
                       WHEN SUBSTRING_INDEX(d.language, ' ', 1) = 'C' THEN 'c'
                       WHEN SUBSTRING_INDEX(d.language, ' ', 1) = 'Python' THEN IF(d.language = 'Python 2', 'py2', 'py3')
                       ELSE LOWER(d.language)
                   END";

    public function __construct(
        private readonly Connection $db,
        private readonly Security $security,
        private readonly XmuPractice $practice,
    ) {}

    private function canRead(Contest $contest): bool
    {
        return $this->readableIds([$contest]) !== [];
    }

    private function isStaff(): bool
    {
        return $this->security->isGranted('ROLE_ADMIN') || $this->security->isGranted('ROLE_JURY');
    }

    /** @param Contest[] $contests */
    private function readableIds(array $contests): array
    {
        $user = $this->security->getUser();
        if (!$contests || !$user instanceof User || !$user->getEnabled() || !$this->security->isGranted('IS_AUTHENTICATED_FULLY')) {
            return [];
        }
        $staff = $this->isStaff();
        if (!$staff && (!$user->getTeam()?->getEnabled() || $this->practice->hasLiveContest())) {
            return [];
        }
        $now = Utils::now();
        $ids = $this->db->fetchFirstColumn(
            'SELECT DISTINCT h.cid FROM xmu_history_player h
              WHERE NOT EXISTS (SELECT 1 FROM xmu_virtual_participation v
                                 WHERE v.cid = h.cid AND v.teamid = ? AND v.starttime <= ? AND v.endtime > ?
                                   AND NOT ' . XmuContestRegistration::OFFICIAL_PARTICIPANT . ')',
            [$user->getTeamId(), $now, $now]
        );
        $historical = array_fill_keys($ids, true);
        $allowed = [];
        foreach ($contests as $contest) {
            if (isset($historical[$contest->getCid()]) && $this->practice->available($contest)) {
                $allowed[] = (int)$contest->getCid();
            }
        }
        return $allowed;
    }

    /**
     * 短链接优先匹配有效本地提交，历史编号必须在全部题目和场次中唯一。
     * 仅为当前页的历史提交生成链接，不改变记录本身的场次或可见范围。
     * @return array<int, array<int, int>> 题号 => 提交号 => 场次
     */
    public function uniqueSubmissionCids(array $submitIds): array
    {
        if (!$submitIds) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT MIN(h.probid) AS probid, h.source_id, MIN(h.cid) AS cid
               FROM xmu_history_submission h
               LEFT JOIN submission s ON s.submitid = h.source_id AND s.valid = 1
              WHERE h.source_id IN (?)
              GROUP BY h.source_id
             HAVING COUNT(*) = 1 AND COUNT(s.submitid) = 0',
            [$submitIds], [ArrayParameterType::INTEGER]
        );
        $result = [];
        foreach ($rows as $row) {
            $result[$row['probid']][$row['source_id']] = (int)$row['cid'];
        }
        return $result;
    }

    /** 评测列表只返回解冻后可读的历史记录，不返回学号、源码和测试点。 */
    public function recordsSql(array $archive): ?string
    {
        $ids = $this->readableIds($archive);
        if (!$ids) {
            return null;
        }
        $cids = implode(',', $ids);
        return "SELECT s.source_id AS submitid, s.probid,
                       " . self::LANGID_SQL . " COLLATE utf8mb4_unicode_ci AS langid,
                       d.language COLLATE utf8mb4_unicode_ci AS lang_name,
                       c.starttime + s.rel_time AS submittime, u.teamid,
                       COALESCE(u.username, RIGHT(h.student_number, 4)) COLLATE utf8mb4_bin AS team_name,
                       s.result, s.cid AS history_cid, NULL AS login_name, s.cid
                  FROM xmu_history_submission s
                  JOIN xmu_history_detail d ON d.cid = s.cid AND d.source_id = s.source_id
                  JOIN contest c ON c.cid = s.cid
                  JOIN contestproblem cp ON cp.cid = s.cid AND cp.probid = s.probid AND cp.allow_submit = 1
                  " . self::PLAYER . "
                 WHERE s.cid IN ($cids)";
    }

    /** 与原榜一样按赛时记录统计，历史赛不要求已有源码或测试点详情。 */
    public function progress(array $archive): array
    {
        $ids = $this->readableIds($archive);
        if (!$ids) {
            return [];
        }
        $rows = $this->db->iterateAssociative(
            "SELECT s.cid, s.probid, MAX(s.result = 'correct') AS solved
               FROM xmu_history_submission s JOIN contest c ON c.cid = s.cid
               " . self::PLAYER . "
              WHERE u.userid = ? AND s.cid IN (?) AND s.rel_time >= 0 AND s.rel_time < c.endtime - c.starttime
              GROUP BY s.cid, s.probid",
            [$this->security->getUser()->getUserid(), $ids], [1 => ArrayParameterType::INTEGER]
        );
        $result = [];
        foreach ($rows as $row) {
            $result[$row['cid']][$row['probid']] = (bool)$row['solved'];
        }
        return $result;
    }

    /** 返回当前用户在历史赛中匹配的槽位号，未匹配或当前不可读历史记录时返回 null。 */
    public function userSlot(Contest $contest, User $user): ?int
    {
        if (!$this->canRead($contest) || !$user->getEnabled()) {
            return null;
        }
        $slot = $this->db->fetchOne(
            'SELECT h.slot
               FROM xmu_history_player h
               JOIN xmu_person p ON p.student_number = h.student_number
               JOIN user u ON u.userid = p.userid AND u.enabled = 1
              WHERE h.cid = ? AND u.userid = ?',
            [$contest->getCid(), $user->getUserid()]
        );
        return $slot === false ? null : (int)$slot;
    }

    /**
     * 读取当前用户在历史赛中的赛时提交记录（按提交时间倒序）。
     *
     * @return list<array{source_id:int, probid:int, shortname:string, prob_name:string, rel_time:int, result:string, langid:string, language:string, has_source:bool}>
     */
    public function userSubmissions(Contest $contest, User $user): array
    {
        if (!$this->canRead($contest) || !$user->getEnabled()) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT s.source_id, s.probid, cp.shortname, p.name AS prob_name,
                    s.rel_time, s.result, ' . self::LANGID_SQL . ' AS langid, d.language,
                    OCTET_LENGTH(d.sourcecode) > 0 AS has_source
               FROM xmu_history_submission s
               JOIN xmu_history_detail d ON d.cid = s.cid AND d.source_id = s.source_id
               JOIN contestproblem cp ON cp.cid = s.cid AND cp.probid = s.probid AND cp.allow_submit = 1
               JOIN problem p ON p.probid = s.probid
               JOIN xmu_history_player h ON h.cid = s.cid AND h.slot = s.slot
               JOIN xmu_person xp ON xp.student_number = h.student_number
               JOIN user u ON u.userid = xp.userid AND u.enabled = 1
              WHERE s.cid = ? AND u.userid = ?
              ORDER BY s.rel_time DESC, s.source_id DESC',
            [$contest->getCid(), $user->getUserid()]
        );
        return array_map(static fn(array $r) => [
            'source_id' => (int)$r['source_id'],
            'probid' => (int)$r['probid'],
            'shortname' => (string)$r['shortname'],
            'prob_name' => (string)$r['prob_name'],
            'rel_time' => (int)$r['rel_time'],
            'result' => (string)$r['result'],
            'langid' => (string)$r['langid'],
            'language' => (string)$r['language'],
            'has_source' => (bool)$r['has_source'],
        ], $rows);
    }

    /** Home 只读当前账号的历史提交。点下载时重新核对身份，弹窗不读取源码或测试点。 */
    public function homeSubmission(Contest $contest, int $pid, int $submitId, bool $download): array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$this->canRead($contest)) {
            throw new AccessDeniedHttpException(XmuSubmissionAccessListener::DENIED_MESSAGE);
        }
        $fields = $download ? 'd.sourcecode' : 's.rel_time, s.result, d.language, d.time_ms, d.diagnostics,
                    OCTET_LENGTH(d.sourcecode) AS source_size';
        $row = $this->db->fetchAssociative(
            'SELECT ' . self::LANGID_SQL . ' AS langid, ' . $fields . '
               FROM xmu_history_submission s JOIN xmu_history_detail d USING (cid, source_id)
               ' . self::PLAYER . '
              WHERE s.cid = ? AND s.probid = ? AND s.source_id = ? AND u.userid = ?',
            [$contest->getCid(), $pid, $submitId, $user->getUserid()]
        );
        if (!$row) {
            throw new NotFoundHttpException();
        }
        return $row;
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
                    d.score, d.time_ms, d.memory_kib, d.diagnostics, d.tests,
                    u.teamid, COALESCE(u.username, RIGHT(h.student_number, 4)) AS team_name
               FROM xmu_history_submission s JOIN xmu_history_detail d USING (cid, source_id)
               ' . self::PLAYER . '
              WHERE s.cid = ? AND s.probid = ? AND s.source_id = ?', [$cid, $pid, $submitId]
        );
        if (!$selected) {
            throw new NotFoundHttpException();
        }
        $selected['source_size'] = strlen($selected['sourcecode']);
        $user = $this->security->getUser();
        if ($this->practice->hideOwnSource($user instanceof User ? $user->getTeamId() : null, $selected['teamid'], $this->isStaff())) {
            $selected['sourcecode'] = null;
        }
        $versions = $this->db->fetchAllAssociative(
            'SELECT s.source_id, s.rel_time, s.result, d.language
               FROM xmu_history_submission s JOIN xmu_history_detail d USING (cid, source_id)
              WHERE s.cid = ? AND s.probid = ? AND s.slot = ?
              ORDER BY s.rel_time, s.source_id', [$cid, $pid, $selected['slot']]
        );
        $selected['tests'] = json_decode($selected['tests'], true, flags: JSON_THROW_ON_ERROR);
        return ['selected' => $selected, 'versions' => $versions, 'name' => $selected['team_name']];
    }
}
