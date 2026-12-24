<?php declare(strict_types=1);

namespace App\Twig;

use App\Entity\Contest;
use App\Entity\Problem;
use App\Service\{ConfigurationService, XmuContestCheck, XmuJudgeStatus, XmuStatementLint};
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class XmuUpsolveExtension extends AbstractExtension
{
    public function __construct(
        private readonly XmuJudgeStatus $judge,
        private readonly XmuContestCheck $check,
        private readonly ConfigurationService $config,
        private readonly XmuStatementLint $lint,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('xmu_upsolves', $this->upsolves(...)),
            new TwigFunction('xmu_judge_notice', $this->judge->notice(...)),
            new TwigFunction('xmu_language_labels', $this->judge->languageLabels(...)),
            new TwigFunction('xmu_contest_check', $this->check->inspect(...)),
            new TwigFunction('xmu_statement_lint', $this->statementLint(...)),
            new TwigFunction('xmu_source_limit', fn() => (int)$this->config->get('sourcesize_limit')),
        ];
    }

    /** @return list<string> */
    public function statementLint(Problem $problem): array
    {
        return $this->lint->lintProblem($problem);
    }

    /** @return array<int, array<int, string>> 补题仅在题库展示，DOMjudge 榜单不混入补题标记。 */
    public function upsolves(Contest $contest): array
    {
        return [];
    }
}
