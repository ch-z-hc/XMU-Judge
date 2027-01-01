<?php declare(strict_types=1);

namespace App\Twig;

use App\Entity\{Contest, User};
use App\Service\{ConfigurationService, XmuBuildJobs, XmuContestCheck, XmuJudgeStatus, XmuProblemAccess};
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class XmuUpsolveExtension extends AbstractExtension
{
    public function __construct(
        private readonly XmuJudgeStatus $judge,
        private readonly XmuContestCheck $check,
        private readonly ConfigurationService $config,
        private readonly XmuBuildJobs $builds,
        private readonly XmuProblemAccess $access,
        private readonly Security $security,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('xmu_upsolves', $this->upsolves(...)),
            new TwigFunction('xmu_judge_notice', $this->judge->notice(...)),
            new TwigFunction('xmu_language_labels', $this->judge->languageLabels(...)),
            new TwigFunction('xmu_contest_check', $this->check->inspect(...)),
            new TwigFunction('xmu_build_states', $this->buildStates(...)),
            new TwigFunction('xmu_can_trial', $this->canTrial(...)),
            new TwigFunction('xmu_can_assist', $this->canAssist(...)),
            new TwigFunction('xmu_source_limit', fn() => (int)$this->config->get('sourcesize_limit')),
        ];
    }

    public function buildStates(array $pids, ?array $publicPids = null): array
    {
        $user = $this->security->getUser();
        return $user instanceof User ? $this->builds->indicators($user->getUserid(), $pids, $publicPids) : [];
    }

    public function canTrial(int $pid): bool
    {
        $user = $this->security->getUser();
        return $user instanceof User && $this->security->isGranted('IS_AUTHENTICATED_FULLY')
            && !$this->security->isGranted('IS_IMPERSONATOR') && $this->access->canRun($pid, $user->getUserid());
    }

    public function canAssist(): bool
    {
        $user = $this->security->getUser();
        return $user instanceof User && $user->getEnabled()
            && $this->security->isGranted('IS_AUTHENTICATED_FULLY')
            && !$this->security->isGranted('IS_IMPERSONATOR')
            && isset($this->access->trialActors([$user->getUserid()])[$user->getUserid()]);
    }

    /** @return array<int, array<int, string>> 补题仅在题库展示，DOMjudge 榜单不混入补题标记。 */
    public function upsolves(Contest $contest): array
    {
        return [];
    }
}
