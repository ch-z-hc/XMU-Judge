<?php declare(strict_types=1);

namespace App\Controller;

use App\Service\XmuSeasonResults;
use App\Service\XmuSeasonSummary;
use App\Service\XmuContestRegistration;
use Doctrine\DBAL\{ArrayParameterType, Connection};
use Doctrine\DBAL\Exception\{RetryableException, UniqueConstraintViolationException};
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class XmuMembersController extends AbstractController
{
    private const TEAMS = "FROM team t JOIN team_category c ON c.categoryid = t.categoryid AND c.externalid = 'xmu-team'";
    private const SOLO = "FROM `user` u JOIN team t ON t.teamid = u.teamid
                          JOIN team_category c ON c.categoryid = t.categoryid AND c.externalid = 'xmu-solo'";

    #[Route('/jury/xmu-members', name: 'xmu_members', methods: ['GET', 'POST'])]
    public function members(Request $request, Connection $db): Response
    {
        $teamId = $request->query->getInt('teamId');
        if (!$teamId && $request->isMethod('GET') && $request->query->get('view') === 'players') {
            $response = $this->redirectToRoute('jury_users', ['division' => 'xmu-solo']);
        } elseif ($request->isMethod('POST')) {
            if (!$teamId || !$this->isCsrfTokenValid('xmu_members_' . $teamId, $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $clear = $request->request->get('action') === 'clear';
                $seats = $clear ? [] : $this->readSeats($request);
                $revision = $request->request->get('revision');
                $db->transactional(function (Connection $db) use ($teamId, $seats, $revision): void {
                    // 即使还没有成员，也先锁定队伍，再核对表单打开时的名单。
                    if (!$db->fetchOne('SELECT t.teamid ' . self::TEAMS . ' WHERE t.teamid = ? FOR UPDATE', [$teamId])) {
                        throw $this->createNotFoundException('找不到这支队伍。');
                    }
                    $before = array_map('intval', $db->fetchAllKeyValue(
                        'SELECT seat, userid FROM xmu_roster WHERE teamid = ? ORDER BY seat LOCK IN SHARE MODE', [$teamId]
                    ));
                    if ($revision !== $this->revision($before)) {
                        throw new DomainException('名单已被其他管理员更新。请核对后重新保存。');
                    }
                    $registration = new XmuContestRegistration($db);
                    if (array_diff($before, $seats)) {
                        $registration->checkLeaving($teamId);
                    }
                    $registration->checkJoining($teamId, array_values(array_diff($seats, $before)));
                    if ($seats && count($this->eligible($db, array_values($seats))) !== count($seats)) {
                        throw new DomainException('只能选择已启用且仅有选手权限的个人赛账号。');
                    }
                    if ($before === $seats) {
                        return;
                    }
                    // 管理员替换名单时，旧名单发出的邀请不能再补入新名单。
                    $db->delete('xmu_team_invite', ['teamid' => $teamId]);
                    $db->delete('xmu_roster', ['teamid' => $teamId]);
                    foreach ($seats as $seat => $userId) {
                        $db->insert('xmu_roster', ['teamid' => $teamId, 'seat' => $seat, 'userid' => $userId]);
                    }
                });
                $this->addFlash('success', $clear ? '已解除这支队伍的全部成员绑定。' : '已保存队伍成员。');
            } catch (DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            } catch (UniqueConstraintViolationException) {
                $this->addFlash('danger', '队内成员或席位重复，请核对名单后重试。');
            } catch (RetryableException) {
                $this->addFlash('warning', '其他管理员正在更新名单，请稍后重试。');
            }
            $response = $this->redirectToRoute('xmu_members', ['teamId' => $teamId], Response::HTTP_SEE_OTHER);
        } else {
            $teams = $db->fetchAllKeyValue('SELECT t.teamid, COALESCE(t.display_name, t.name) AS label '
                . self::TEAMS . ' ORDER BY label, t.teamid');
            if ($teamId && !isset($teams[$teamId])) {
                throw $this->createNotFoundException('找不到这支队伍。');
            }
            $rosters = $memberships = [];
            foreach ($db->fetchAllAssociative('SELECT teamid, seat, userid FROM xmu_roster ORDER BY teamid, seat') as $row) {
                $id = (int)$row['teamid'];
                if (!isset($teams[$id])) {
                    continue;
                }
                $seat = (int)$row['seat'];
                $userId = (int)$row['userid'];
                $memberships[$userId][$id] = $seat;
                $rosters[$id][$seat] = $userId;
            }
            $seats = $rosters[$teamId] ?? [];
            $players = $db->fetchAllAssociativeIndexed(
                'SELECT u.userid, u.username, COALESCE(t.display_name, t.name) AS nickname,
                        p.student_number, p.grade, p.college, p.full_name, p.gender '
                . self::SOLO . '
                 LEFT JOIN xmu_person p ON p.userid = u.userid
                 ORDER BY u.username, u.userid'
            );
            $response = $this->render('xmu/members.html.twig', [
                'teams' => $teams, 'teamId' => $teamId, 'players' => $players, 'eligible' => $this->eligible($db),
                'memberships' => $memberships, 'rosters' => $rosters, 'seats' => $seats,
                'revision' => $this->revision($seats),
            ]);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/jury/xmu-members/awards', name: 'jury_xmu_awards', methods: ['GET', 'POST'])]
    public function awards(Request $request, Connection $db, XmuSeasonResults $results): Response
    {
        $member = $request->query->getString('member');
        $medals = XmuSeasonResults::awards();
        $awards = $member === '' ? [] : array_filter($medals, static fn(array $medal): bool =>
            in_array($member, $medal['members'], true));
        if (!$awards && ($member !== '' || $request->isMethod('POST'))) {
            throw $this->createNotFoundException('找不到该队员的获奖记录。');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('xmu_awards_' . $member, $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $db->transactional(function (Connection $db) use ($request, $member, $awards, $results): void {
                    $selected = $request->request->all('player');
                    $before = $this->awardOwners($db, $member, true);
                    if (array_keys($selected) !== array_keys($awards)
                        || $request->request->get('revision') !== $this->revision($before)) {
                        throw new DomainException('奖项关联已变更，请核对后重新保存。');
                    }
                    $newOwners = [];
                    foreach ($selected as $anchor => $id) {
                        // 留空恢复自动匹配，0 表示明确不关联，其余值是人工指定的账号 ID。
                        if ($id === '' || $id === '0') {
                            continue;
                        }
                        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id)) {
                            throw new DomainException('请选择有效的个人账号。');
                        }
                        if ($id !== (string)($before[$anchor] ?? '')) {
                            $newOwners[] = (int)$id;
                        }
                    }
                    if (array_diff($newOwners, array_keys($results->players($newOwners)))) {
                        throw new DomainException('请选择已填写资料、可公开展示的个人账号。');
                    }
                    foreach ($awards as $anchor => $award) {
                        $id = $selected[$anchor];
                        if ($id === (string)($before[$anchor] ?? '')) {
                            continue;
                        }
                        $key = ['event_key' => $award['key'], 'team_name' => $award['team'], 'member_name' => $member];
                        $db->delete('xmu_season_award', $key);
                        if ($id !== '') {
                            $db->insert('xmu_season_award', $key + ['userid' => $id === '0' ? null : (int)$id]);
                        }
                    }
                });
                $this->addFlash('success', '已更新赛季奖项。');
            } catch (DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            } catch (UniqueConstraintViolationException $e) {
                $this->addFlash('danger', '同一账号在同一赛站只能关联一个席位。请先核对已关联的奖项。');
            } catch (RetryableException $e) {
                $this->addFlash('warning', '奖项关联正在更新，请核对后重试。');
            }
            $response = $this->redirectToRoute('jury_xmu_awards', ['member' => $member], Response::HTTP_SEE_OTHER);
        } else {
            $players = $results->players();
            $matches = XmuSeasonResults::matchAwards($medals, $players, $results->decisions());
            $owners = $member === '' ? [] : $this->awardOwners($db, $member);
            if ($member !== '') {
                uasort($players, static fn(array $a, array $b): int =>
                    ($b['full_name'] === $member) <=> ($a['full_name'] === $member));
            }
            $response = $this->render('xmu/awards.html.twig', [
                'recipients' => $member === '' ? XmuSeasonSummary::recipients($medals, $matches) : [],
                'member' => $member, 'awards' => $awards, 'players' => $players,
                'assigned' => $matches['assigned'], 'pending' => $matches['pending'],
                'owners' => $owners, 'revision' => $this->revision($owners),
            ]);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    private function awardOwners(Connection $db, string $member, bool $lock = false): array
    {
        $owners = [];
        $rows = $db->fetchAllAssociative(
            'SELECT event_key, team_name, userid FROM xmu_season_award WHERE member_name = ?
             ORDER BY event_key, team_name' . ($lock ? ' FOR UPDATE' : ''), [$member]
        );
        foreach ($rows as $row) {
            $owners[XmuSeasonResults::anchor($row['event_key'], $row['team_name'])] = (int)$row['userid'];
        }
        return $owners;
    }

    /** @return array<int, int> */
    private function readSeats(Request $request): array
    {
        $input = $request->request->all('seat');
        if ($request->request->get('action') !== 'save' || count($input) !== 3 || !isset($input[1], $input[2], $input[3])) {
            throw new DomainException('成员信息不完整，请重新选择。');
        }
        $seats = [];
        foreach ($input as $seat => $value) {
            if ($value === '') {
                continue;
            }
            if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value)) {
                throw new DomainException('请选择有效的个人赛账号。');
            }
            $seats[$seat] = (int)$value;
        }
        if (!isset($seats[1])) {
            throw new DomainException('请选择一名队长。若要清空名单，请使用「全部解绑」。');
        }
        if (count(array_unique($seats)) !== count($seats)) {
            throw new DomainException('同一账号在一支队伍中只能占一个席位。');
        }
        return $seats;
    }

    private function revision(array $seats): string
    {
        return hash('sha256', json_encode($seats, JSON_THROW_ON_ERROR));
    }

    /** @return array<int, list<string>> */
    private function eligible(Connection $db, array $ids = []): array
    {
        $sql = 'SELECT u.userid, r.`role` ' . self::SOLO . '
                JOIN userrole ur ON ur.userid = u.userid JOIN `role` r ON r.roleid = ur.roleid
                WHERE u.enabled = 1 AND t.enabled = 1';
        $rows = $ids
            ? $db->fetchAllAssociative($sql . ' AND u.userid IN (?) ORDER BY u.userid FOR UPDATE',
                [$ids], [ArrayParameterType::INTEGER])
            : $db->fetchAllAssociative($sql);
        $roles = [];
        foreach ($rows as $row) {
            $roles[$row['userid']][] = $row['role'];
        }
        return array_filter($roles, static fn(array $list) => $list === ['team']);
    }
}
