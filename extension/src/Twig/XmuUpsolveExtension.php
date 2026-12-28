<?php declare(strict_types=1);

namespace App\Twig;

use App\Entity\{Contest, User};
use App\Service\{ConfigurationService, XmuBuildJobs, XmuContestCheck, XmuJudgeStatus};
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class XmuUpsolveExtension extends AbstractExtension
{
    public function __construct(
        private readonly XmuJudgeStatus $judge,
        private readonly XmuContestCheck $check,
        private readonly ConfigurationService $config,
        private readonly XmuBuildJobs $builds,
        private readonly TokenStorageInterface $tokens,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('xmu_upsolves', $this->upsolves(...)),
            new TwigFunction('xmu_judge_notice', $this->judge->notice(...)),
            new TwigFunction('xmu_language_labels', $this->judge->languageLabels(...)),
            new TwigFunction('xmu_contest_check', $this->check->inspect(...)),
            new TwigFunction('xmu_build_states', $this->buildStates(...)),
            new TwigFunction('xmu_source_limit', fn() => (int)$this->config->get('sourcesize_limit')),
        ];
    }

    public function buildStates(array $pids): array
    {
        $user = $this->tokens->getToken()?->getUser();
        return $user instanceof User ? $this->builds->indicators($user->getUserid(), $pids) : [];
    }

    /** @return array<int, array<int, string>> 补题仅在题库展示，DOMjudge 榜单不混入补题标记。 */
    public function upsolves(Contest $contest): array
    {
        return [];
    }
}
