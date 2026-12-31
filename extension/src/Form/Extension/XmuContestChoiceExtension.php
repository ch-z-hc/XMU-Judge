<?php declare(strict_types=1);

namespace App\Form\Extension;

use App\Entity\Contest;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;

final class XmuContestChoiceExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [EntityType::class];
    }

    // 旧训练赛名称含组别后缀。列表已有组别列，其他入口用括号标明组别，保留原始名称和表单值。
    public static function label(string $name, ?string $division = null): string
    {
        $label = preg_replace_callback(
            '/ · (Individual|Solo|Team|个人赛|团队赛|个人场|团队场)\z/u',
            static function (array $match) use ($division): string {
                $group = match ($match[1]) {
                    'Individual', 'Solo', '个人场' => '个人赛',
                    'Team', '团队场' => '团队赛',
                    default => $match[1],
                };
                if (($division === 'xmu-solo' && $group === '个人赛') || ($division === 'xmu-team' && $group === '团队赛')) {
                    return '';
                }
                return '（' . $group . '）';
            },
            $name,
        ) ?? $name;
        return str_replace(' · ', ' ', $label);
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        if ($options['class'] !== Contest::class) {
            return;
        }
        foreach ($view->vars['choices'] as $choice) {
            if ($choice instanceof ChoiceView && is_string($choice->label)) {
                $choice->label = self::label($choice->label);
            }
        }
    }
}
