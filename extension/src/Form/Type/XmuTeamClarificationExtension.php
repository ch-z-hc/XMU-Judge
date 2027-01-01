<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Service\DOMJudgeService;
use Symfony\Component\Form\{AbstractTypeExtension, FormBuilderInterface};
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;

// 原生控制器按题目主键保存答疑，表单选项仅提交场次与场内题号。
final class XmuTeamClarificationExtension extends AbstractTypeExtension
{
    public function __construct(private readonly DOMJudgeService $dj) {}

    public static function getExtendedTypes(): iterable
    {
        return [TeamClarificationType::class];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $contest = $this->dj->getCurrentContest($this->dj->getUser()?->getTeamId());
        if (!$contest || !$contest->getFreezeData()->started()) {
            return;
        }
        $labels = [];
        foreach ($contest->getProblems() as $cp) {
            $labels[$cp->getCid() . '-' . $cp->getProbid()] = $cp->getCid() . '-problem-' . $cp->getShortname();
        }
        $builder->add('subject', ChoiceType::class, [
            'choices' => $builder->get('subject')->getOption('choices'),
            'choice_value' => static fn(?string $value) => $labels[$value] ?? $value ?? '',
        ]);
    }
}
