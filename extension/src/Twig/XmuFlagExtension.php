<?php declare(strict_types=1);

namespace App\Twig;

use App\Service\{XmuSeasonResults, XmuSeasonSummary, XmuTeams};
use Doctrine\DBAL\{ArrayParameterType, Connection};
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class XmuFlagExtension extends AbstractExtension
{
    private const SOLO = "FROM team t
        JOIN team_category c ON c.categoryid = t.categoryid AND c.visible = 1 AND c.externalid = 'xmu-solo'
        JOIN `user` u ON u.teamid = t.teamid AND t.enabled = 1 AND u.enabled = 1
            AND NOT EXISTS (
                SELECT 1 FROM userrole other JOIN `role` privileged ON privileged.roleid = other.roleid
                WHERE other.userid = u.userid AND privileged.`role` IN ('admin', 'jury', 'judgehost')
            )
        JOIN userrole ur ON ur.userid = u.userid
        JOIN `role` player ON player.roleid = ur.roleid AND player.`role` = 'team'";

    public function __construct(
        private readonly Connection $db,
        private readonly XmuSeasonResults $results,
        private readonly XmuTeams $teams,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('xmu_images', $this->images(...)),
            new TwigFunction('xmu_roster', $this->roster(...)),
            new TwigFunction('xmu_public_person', $this->publicPerson(...)),
            new TwigFunction('xmu_person_history', $this->personHistory(...)),
            new TwigFunction('xmu_season_awards', $this->seasonAwards(...)),
            new TwigFunction('xmu_invite_count', $this->teams->inboxCount(...)),
            new TwigFunction('xmu_registration_open', $this->registrationOpen(...)),
        ];
    }

    public function registrationOpen(string $group): bool
    {
        return (bool)$this->db->fetchOne(
            'SELECT 1 FROM team_category WHERE externalid = ? AND visible = 1 AND allow_self_registration = 1', [$group]
        );
    }

    public function personHistory(int $teamId): array
    {
        if (!$this->results) {
            return XmuSeasonSummary::personHistory([], [], $teamId);
        }
        $seasons = XmuSeasonResults::all();
        $entries = XmuSeasonSummary::profileEntries($seasons, includeStarred: true);
        return XmuSeasonSummary::personHistory($seasons, $this->results->awardProfiles($entries), $teamId);
    }

    public function seasonAwards(int $teamId): array
    {
        if (!$this->results) {
            return [];
        }
        $entries = XmuSeasonSummary::profileEntries(XmuSeasonResults::all());
        $profiles = $this->results->awardProfiles($entries);
        return array_filter($entries, static fn(string $anchor): bool =>
            in_array($teamId, $profiles[$anchor] ?? [], true), ARRAY_FILTER_USE_KEY);
    }

    /** @return array{full_name: string, college: string, gender: string}|null */
    public function publicPerson(int $teamId): ?array
    {
        return $this->db->fetchAssociative(
            'SELECT p.full_name, p.college, p.gender ' . self::SOLO . '
             JOIN xmu_person p ON p.userid = u.userid WHERE t.teamid = ?
             AND NOT EXISTS (SELECT 1 FROM `user` u2 WHERE u2.teamid = t.teamid AND u2.userid <> u.userid AND u2.enabled = 1)
             AND NOT EXISTS (SELECT 1 FROM userrole ur2 WHERE ur2.userid = u.userid AND ur2.roleid <> ur.roleid)', [$teamId]
        ) ?: null;
    }

    /** @return list<array{seat: int, teamid: int, nickname: string}> */
    public function roster(int $teamId): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT r.seat, t.teamid, COALESCE(t.display_name, t.name) AS nickname ' . self::SOLO . '
             JOIN xmu_roster r ON r.userid = u.userid WHERE r.teamid = ? ORDER BY r.seat', [$teamId]
        );
    }

    /** @return array<int, string> */
    public function images(array $teamIds): array
    {
        if (!$teamIds) {
            return [];
        }
        $images = $this->db->executeQuery(
            'SELECT teamid, thumbnail FROM xmu_team_image WHERE teamid IN (?)',
            [array_values($teamIds)], [ArrayParameterType::INTEGER]
        )->fetchAllKeyValue();
        return array_map(static fn(string $png): string => 'data:image/png;base64,' . base64_encode($png), $images);
    }
}
