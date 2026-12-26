<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Component\HttpFoundation\InputBag;

final class XmuTeams
{
    private const TEAMS = " FROM team t JOIN team_category c ON c.categoryid = t.categoryid
        AND c.externalid = 'xmu-team' AND t.enabled = 1";

    private const INBOX = " JOIN xmu_team_invite i ON i.teamid = t.teamid
        JOIN xmu_roster r ON r.teamid = t.teamid AND r.seat = 1 AND r.userid = i.captainid
        JOIN `user` captain ON captain.userid = i.captainid AND captain.enabled = 1
        WHERE i.userid = ?";

    public function __construct(private readonly Connection $db) {}

    public function inboxCount(int $uid): int
    {
        return (int)$this->db->fetchOne('SELECT COUNT(*)' . self::TEAMS . self::INBOX, [$uid]);
    }

    public function overview(int $uid): array
    {
        $inbox = $this->db->fetchAllAssociative(
            'SELECT i.inviteid, i.teamid, COALESCE(t.display_name, t.name) AS name, captain.username'
            . self::TEAMS . self::INBOX . ' ORDER BY i.inviteid DESC', [$uid]
        );
        $teams = $this->db->fetchAllAssociativeIndexed(
            "SELECT t.teamid, COALESCE(t.display_name, t.name) AS name, me.seat,
                (SELECT u.username FROM `user` u JOIN userrole ur ON ur.userid = u.userid
                 JOIN `role` role ON role.roleid = ur.roleid AND role.`role` = 'team'
                 WHERE u.teamid = t.teamid AND u.enabled = 1 AND NOT EXISTS
                   (SELECT 1 FROM userrole extra WHERE extra.userid = u.userid AND extra.roleid <> ur.roleid)
                 LIMIT 1) AS login" . self::TEAMS . '
             JOIN xmu_roster me ON me.teamid = t.teamid WHERE me.userid = ? ORDER BY t.teamid DESC', [$uid]
        );
        foreach ($this->db->fetchAllAssociative(
            'SELECT r.teamid, r.seat, r.userid, u.username FROM xmu_roster me
             JOIN xmu_roster r ON r.teamid = me.teamid JOIN `user` u ON u.userid = r.userid
             WHERE me.userid = ? ORDER BY r.seat', [$uid]
        ) as $member) {
            if (isset($teams[$member['teamid']])) {
                $teams[$member['teamid']]['members'][] = $member;
            }
        }
        foreach ($this->db->fetchAllAssociative(
            'SELECT i.teamid, i.inviteid, u.username FROM xmu_team_invite i
             JOIN `user` u ON u.userid = i.userid WHERE i.captainid = ? ORDER BY i.inviteid', [$uid]
        ) as $invite) {
            if (isset($teams[$invite['teamid']])) {
                $teams[$invite['teamid']]['pending'][] = $invite;
            }
        }
        return ['inbox' => $inbox, 'teams' => $teams];
    }

    // 创建队伍或队长发出邀请时，调用方已在事务中锁定队伍。
    public function invite(int $teamId, int $captain, string $username): void
    {
        $uid = (int)$this->db->fetchOne(
            "SELECT u.userid FROM `user` u JOIN team t ON u.teamid = t.teamid
             JOIN team_category c ON c.categoryid = t.categoryid AND c.externalid = 'xmu-solo'
             JOIN userrole ur ON ur.userid = u.userid
             JOIN `role` r ON r.roleid = ur.roleid AND r.`role` = 'team'
             WHERE u.username = ? AND u.enabled = 1 AND t.enabled = 1 AND NOT EXISTS
                (SELECT 1 FROM userrole extra WHERE extra.userid = u.userid AND extra.roleid <> ur.roleid)
             FOR UPDATE", [trim($username)]
        );
        if (!$uid) {
            throw new DomainException('未找到可邀请的个人账号，请核对队员用户名。');
        }
        if ($this->db->fetchOne('SELECT 1 FROM xmu_roster WHERE teamid = ? AND userid = ?', [$teamId, $uid])
            || $this->db->fetchOne('SELECT 1 FROM xmu_team_invite WHERE teamid = ? AND userid = ?', [$teamId, $uid])) {
            throw new DomainException('队长和队员不能重复，也不能重复邀请。');
        }
        $reserved = $this->db->fetchOne(
            'SELECT (SELECT COUNT(*) FROM xmu_roster WHERE teamid = ?)
                  + (SELECT COUNT(*) FROM xmu_team_invite WHERE teamid = ?)', [$teamId, $teamId]
        );
        if ($reserved >= 3) {
            throw new DomainException('队伍已满，待确认的邀请也占用名额。');
        }
        $this->db->insert('xmu_team_invite', ['teamid' => $teamId, 'captainid' => $captain, 'userid' => $uid]);
    }

    public function update(int $uid, InputBag $form): string
    {
        $id = $form->getInt('teamid');
        $action = $form->getString('action');
        return $this->db->transactional(function (Connection $db) use ($uid, $id, $action, $form): string {
            // 与后台名单编辑锁同一行，避免并发接受、撤回或换队长时错占席位。
            if (!$db->fetchOne('SELECT t.teamid' . self::TEAMS . ' WHERE t.teamid = ? FOR UPDATE', [$id])) {
                throw new DomainException('队伍不存在或已停用。');
            }
            $seats = array_map('intval', $db->fetchAllKeyValue(
                'SELECT seat, userid FROM xmu_roster WHERE teamid = ? ORDER BY seat FOR UPDATE', [$id]
            ));
            $captain = $seats[1] ?? null;
            if ($action === 'accept' || $action === 'decline') {
                $key = ['teamid' => $id, 'captainid' => $captain, 'userid' => $uid, 'inviteid' => $form->getInt('inviteid')];
                if (!$captain || !$db->delete('xmu_team_invite', $key)) {
                    throw new DomainException('邀请已失效，请刷新后重试。');
                }
                if ($action === 'decline') {
                    return '已拒绝邀请。';
                }
                if (count($seats) >= 3 || in_array($uid, $seats, true)
                    || !$db->fetchOne('SELECT 1 FROM `user` WHERE userid = ? AND enabled = 1', [$captain])) {
                    throw new DomainException('队伍或成员状态已改变，请联系队长。');
                }
                $db->insert('xmu_roster', ['teamid' => $id, 'seat' => isset($seats[2]) ? 3 : 2, 'userid' => $uid]);
                return '已加入队伍。';
            }
            if ($action === 'leave' || ($action === 'remove' && $captain === $uid)) {
                $member = $action === 'leave' ? $uid : $form->getInt('userid');
                if ($member === $captain || !$db->delete('xmu_roster', ['teamid' => $id, 'userid' => $member])) {
                    throw new DomainException('无法移除该成员。');
                }
                return $action === 'leave' ? '已退出队伍。' : '已移除队员。';
            }
            if ($captain === $uid && $action === 'invite') {
                $this->invite($id, $uid, $form->getString('username'));
                return '已发出邀请。';
            }
            if ($captain === $uid && $action === 'cancel' && $db->delete('xmu_team_invite', [
                'teamid' => $id, 'captainid' => $uid, 'inviteid' => $form->getInt('inviteid'),
            ])) {
                return '已撤回邀请。';
            }
            throw new DomainException('操作无效或名单已更新。');
        });
    }
}
