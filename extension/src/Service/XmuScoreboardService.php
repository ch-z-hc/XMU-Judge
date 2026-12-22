<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, Team};
use App\Utils\Scoreboard\Filter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

#[AsDecorator(decorates: ScoreboardService::class)]
final class XmuScoreboardService extends ScoreboardService
{
    public function __construct(
        EntityManagerInterface $em,
        DOMJudgeService $dj,
        ConfigurationService $config,
        LoggerInterface $logger,
        private readonly XmuContestRegistration $registration,
    ) {
        parent::__construct($em, $dj, $config, $logger);
    }

    /**
     * 仅展示已报名本场比赛的个人 / 队伍（同时兼容历史赛中已有赛内提交的记录）。
     *
     * @return Team[]
     */
    protected function getTeamsInOrder(
        Contest $contest,
        bool $jury = false,
        ?Filter $filter = null,
        bool $restricted = false
    ): array {
        $teams = parent::getTeamsInOrder($contest, $jury, $filter, $restricted);
        if (!$teams) {
            return [];
        }
        $allowed = $this->registration->scoreboardTeamIds($contest->getCid());
        if (!$allowed) {
            return [];
        }
        return array_intersect_key($teams, $allowed);
    }
}
