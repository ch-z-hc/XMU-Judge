<?php declare(strict_types=1);

namespace App\Twig;

use App\Form\Extension\XmuContestChoiceExtension;
use App\Form\Extension\XmuParticipationExtension;
use App\Service\XmuContestFormat;
use Doctrine\DBAL\{ArrayParameterType, Connection};
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class XmuJuryExtension extends AbstractExtension
{
    public function __construct(
        private readonly Connection $db,
        private readonly AuthorizationCheckerInterface $auth,
    ) {}

    public function getFilters(): array
    {
        return [
            new TwigFilter('xmu_contest_label', XmuContestChoiceExtension::label(...)),
            new TwigFilter('xmu_category_label', XmuParticipationExtension::categoryLabel(...)),
            new TwigFilter('xmu_jury_notice', self::notice(...)),
        ];
    }

    // 仅翻译上游固定提示。未知消息和用户输入保留原文，由 Twig 转义。
    public static function notice(string $message): string
    {
        if (preg_match('/^Cannot (edit|delete) problem, it belongs to locked contest (c[0-9]+)$/D', $message, $m)) {
            $action = $m[1] === 'edit' ? '编辑' : '删除';
            return "比赛 $m[2] 已锁定，无法{$action}这道题。";
        }
        // DOMjudge 9.0.2 在查看测试点时直接拼接多个比赛编号。
        if (preg_match('/^Problem belongs to locked contest [(]((?:c[0-9]+)+), disallowing editing[.]$/D', $message, $m)
            || preg_match('/^Cannot edit problem \/ testcases, it belongs to locked contest\(s\) (c[0-9]+(?:, c[0-9]+)*)$/D', $message, $m)) {
            preg_match_all('/c[0-9]+/', $m[1], $ids);
            return '比赛 ' . implode('、', $ids[0]) . ' 已锁定，无法编辑题目和测试点。';
        }
        if (preg_match('/^Testcase #(\d+) has identical input to testcase #(\d+)[.]$/D', $message, $m)) {
            return "测试点 #$m[1] 和 #$m[2] 的输入相同。";
        }
        return match ($message) {
            'Some errors occurred while saving configuration, please check the data you entered.' =>
                '保存失败，请检查标出的设置项。',
            'After changing specific scoring related settings, you might need to refresh the scoreboard (cache).' =>
                '计分设置已更改，可能需要重新计算榜单。',
            'After changing specific judging related settings, you might need to rejudge affected submissions.' =>
                '评测设置已更改，可能需要重判受影响的提交。',
            'No contest selected', 'No current contest selected, please select one first.' => '请先选择比赛。',
            'No current contest selected, please create one first.' => '请先创建比赛。',
            'No external contest present yet, please configure one first' => '请先配置外部比赛。',
            'Shadow differences only supported when shadow_mode is true' => '开启影子评测后可查看差异。',
            'You cannot edit a locked contest.' => '比赛已锁定，无法编辑。',
            'You cannot delete a locked contest.' => '比赛已锁定，无法删除。',
            'You cannot delete a problem from a locked contest.' => '比赛已锁定，无法移出题目。',
            'No teams could be deleted (they might be in a locked contest).' => '未删除任何队伍，请检查关联比赛是否已锁定。',
            default => $message,
        };
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('xmu_jury_schedule', $this->schedule(...)),
            new TwigFunction('xmu_jury_people', $this->people(...)),
            new TwigFunction('xmu_contest_format', $this->contestFormat(...)),
        ];
    }

    public function contestFormat(int $cid): string
    {
        return (new XmuContestFormat($this->db))->get($cid);
    }

    /** 每个账号一行，尚未绑定账号的参赛者也单独保留。 */
    public function people(array $users, array $contests): array
    {
        if (!$this->auth->isGranted('ROLE_JURY')) {
            return [];
        }

        // 与 Team::isLocked() 一致，直接参赛和通过组别参赛都受锁定限制。
        $teams = $this->db->fetchAllAssociativeIndexed(
            'SELECT t.teamid, COALESCE(t.display_name, t.name) AS name, t.enabled, t.label,
                    t.externalid, t.location, c.externalid AS division, c.name AS category,
                    entries.locked, COALESCE(entries.total, 0)
                        + (SELECT COUNT(*) FROM contest WHERE open_to_all_teams = 1) AS contests
               FROM team t
               LEFT JOIN team_category c ON c.categoryid = t.categoryid
               LEFT JOIN (
                   SELECT e.teamid, MAX(ct.is_locked) AS locked, COUNT(*) AS total
                     FROM (
                         SELECT teamid, cid FROM contestteam
                         UNION
                         SELECT t.teamid, cc.cid FROM team t
                           JOIN contestteamcategory cc ON cc.categoryid = t.categoryid
                     ) e JOIN contest ct ON ct.cid = e.cid
                    GROUP BY e.teamid
               ) entries ON entries.teamid = t.teamid'
        );
        $stats = $contests ? $this->db->fetchAllAssociativeIndexed(
            "SELECT s.teamid, COUNT(DISTINCT s.submitid) AS submissions, COUNT(j.judgingid) AS solved
               FROM submission s LEFT JOIN judging j ON j.submitid = s.submitid AND j.valid = 1 AND j.result = 'correct'
              WHERE s.cid IN (?)
              GROUP BY s.teamid",
            [array_keys($contests)], [ArrayParameterType::INTEGER]
        ) : [];

        $profiles = $memberships = [];
        if ($this->auth->isGranted('ROLE_ADMIN')) {
            // 上游列表只提供原始唯一登录名。资料按 userid 关联并限于个人组，不能从队名或名单推断。
            $profiles = $this->db->fetchAllAssociativeIndexed(
                "SELECT u.username, u.userid, u.teamid, p.student_number, p.full_name, p.college, p.grade, p.gender
                   FROM `user` u
                   LEFT JOIN team t ON t.teamid = u.teamid
                   LEFT JOIN team_category c ON c.categoryid = t.categoryid
                   LEFT JOIN xmu_person p ON p.userid = u.userid AND c.externalid = 'xmu-solo'"
            );
            foreach ($this->db->iterateAssociative('SELECT userid, teamid, seat FROM xmu_roster ORDER BY teamid') as $seat) {
                $id = $seat['teamid'];
                if (($teams[$id]['division'] ?? null) === 'xmu-team') {
                    $memberships[$seat['userid']][$id] = ['name' => $teams[$id]['name'], 'seat' => $seat['seat']];
                }
            }
        }

        $rows = $bound = [];
        foreach ($users as $user) {
            $data = $user['data'];
            $id = ($data['teamid']['value'] ?? null)?->getTeamid();
            $team = $teams[$id] ?? null;
            $person = $profiles[$data['username']['value']] ?? null;
            if ($person && $person['teamid'] !== $id) {
                $person = null;
            }
            if ($person && ($team['division'] ?? null) === 'xmu-solo') {
                $person['memberships'] = $memberships[$person['userid']] ?? [];
            }
            $rows[] = ['user' => $user, 'teamId' => $id, 'team' => $team, 'person' => $person, 'stats' => $stats[$id] ?? []];
            $bound[$id] = true;
        }
        foreach (array_diff_key($teams, $bound) as $id => $team) {
            $rows[] = ['user' => null, 'teamId' => $id, 'team' => $team, 'person' => null, 'stats' => $stats[$id] ?? []];
        }
        return $rows;
    }

    public function schedule(int $page = 1, int $perPage = 15, ?string $division = null): array
    {
        if (!$this->auth->isGranted('ROLE_JURY')) {
            return ['items' => [], 'page' => 1, 'pages' => 1, 'total' => 0, 'division' => null];
        }
        // 和前台一样只将单一组别的比赛归入对应组。全部比赛仍包含无组别和多组别的比赛。
        $division = in_array($division, ['xmu-solo', 'xmu-team'], true) ? $division : null;
        $from = 'FROM contest c LEFT JOIN (
                    SELECT cc.cid, CASE WHEN COUNT(*) = 1 THEN MAX(tc.externalid) END AS division
                      FROM contestteamcategory cc JOIN team_category tc ON tc.categoryid = cc.categoryid
                     GROUP BY cc.cid
                 ) g ON g.cid = c.cid';
        $params = [];
        if ($division !== null) {
            $from .= ' WHERE g.division = :division';
            $params['division'] = $division;
        }
        // 先按组别筛选，再统计页数和取当前页。
        $perPage = max(1, min(100, $perPage));
        $total = (int) $this->db->fetchOne('SELECT COUNT(*) ' . $from, $params);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $perPage;
        $items = $this->db->fetchAllAssociative(
            "SELECT c.cid, c.name, c.shortname, c.is_locked AS locked, c.open_to_all_teams,
                    c.starttime, c.endtime, g.division,
                    c.activatetime <= UNIX_TIMESTAMP() AND
                        (c.deactivatetime IS NULL OR c.deactivatetime > UNIX_TIMESTAMP()) AS active,
                    CASE WHEN c.enabled = 0 THEN 'disabled'
                         WHEN c.starttime_enabled = 0 THEN 'paused'
                         WHEN c.starttime > UNIX_TIMESTAMP() THEN 'upcoming'
                         WHEN c.freezetime <= UNIX_TIMESTAMP() AND
                             (c.deactivatetime IS NULL OR c.deactivatetime > UNIX_TIMESTAMP()) AND
                             (c.unfreezetime IS NULL OR c.unfreezetime > UNIX_TIMESTAMP()) THEN 'frozen'
                         WHEN c.endtime <= UNIX_TIMESTAMP() THEN 'finished'
                         ELSE 'live' END AS stage
               $from
              ORDER BY FIELD(stage, 'live', 'frozen', 'upcoming', 'paused', 'finished', 'disabled'),
                       IF(c.starttime > UNIX_TIMESTAMP(), c.starttime, -c.starttime), c.cid DESC
              LIMIT $perPage OFFSET $offset",
            $params
        );
        return ['items' => $items, 'page' => $page, 'pages' => $pages, 'total' => $total, 'division' => $division];
    }
}
