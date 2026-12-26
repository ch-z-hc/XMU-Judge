<?php declare(strict_types=1);

namespace App\Controller;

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
                        p.student_number, p.college, p.full_name, p.gender '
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
            throw new DomainException('请选择一名队长。若要清空名单，请使用“全部解绑”。');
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
