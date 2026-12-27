<?php declare(strict_types=1);

namespace App\Twig;

use App\Entity\Contest;
use App\Service\{ConfigurationService, XmuContestCheck, XmuJudgeStatus};
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class XmuUpsolveExtension extends AbstractExtension
{
    public function __construct(
        private readonly XmuJudgeStatus $judge,
        private readonly XmuContestCheck $check,
        private readonly ConfigurationService $config,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('xmu_upsolves', $this->upsolves(...)),
            new TwigFunction('xmu_judge_notice', $this->judge->notice(...)),
            new TwigFunction('xmu_language_labels', $this->judge->languageLabels(...)),
            new TwigFunction('xmu_contest_check', $this->check->inspect(...)),
            new TwigFunction('xmu_source_limit', fn() => (int)$this->config->get('sourcesize_limit')),
        ];
    }

    /** @return array<int, array<int, string>> 补题仅在题库展示，DOMjudge 榜单不混入补题标记。 */
    public function upsolves(Contest $contest): array
    {
        return [];
    }
}
