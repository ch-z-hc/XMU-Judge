<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Entity\{ContestProblem, Language, Problem};
use App\Service\XmuPractice;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\{AbstractType, FormBuilderInterface, FormInterface, FormView};
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;

// 使用正式赛的控件和脚本，题目、语言及提交地址由归档场次提供。
final class XmuArchiveSubmitType extends AbstractType
{
    public function getParent(): string
    {
        return SubmitProblemType::class;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['problems', 'languages']);
        $resolver->setDefaults([
            'selected_problem' => null,
            'selected_language' => null,
            'virtual' => false,
            'client' => null,
            'problem_separator' => ' - ',
            'csrf_protection' => true,
            'csrf_message' => '表单已过期或参赛身份已变更，请刷新后再提交。',
            // 原生入口点校验会直接调用语言对象，缺少有效语言时先报告选项错误。
            'validation_groups' => static fn(FormInterface $form) =>
                $form->get('language')->getData() instanceof Language ? ['Default'] : [],
        ]);
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $problems = $options['problems'];
        // 只在子字段预选题目，防止原生 PRE_SET_DATA 按当前比赛重建并隐藏题单。
        $builder->add('problem', EntityType::class, [
            'class' => Problem::class,
            'choices' => array_map(static fn(ContestProblem $cp) => $cp->getProblem(), $problems),
            'choice_value' => static fn(?Problem $p) => $p
                ? XmuPractice::submitLabel($problems[$p->getProbid()]->getShortname(), $options['client']) : '',
            'choice_label' => static fn(Problem $p) =>
                $problems[$p->getProbid()]->getShortname() . $options['problem_separator'] . $p->getName(),
            'placeholder' => 'Select a problem',
            'constraints' => [new NotNull(message: '请选择题目。')],
            'data' => $options['selected_problem'],
        ])->add('language', EntityType::class, [
            'class' => Language::class,
            'choices' => $options['languages'],
            'choice_label' => 'name',
            'choice_attr' => $options['virtual'] ? [] : static fn(Language $language) => [
                'data-ext' => $language->getExtensions()[0] ?? 'txt',
            ],
            'placeholder' => 'Select a language',
            'data' => $options['selected_language'],
        ]);
        if ($options['virtual']) {
            $builder->add('code', FileType::class, ['label' => 'Source file']);
        }
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        if (!$options['virtual']) {
            return;
        }
        // 已安装的 submit 客户端按原字段名提交。保留原生控件 ID，浏览器继续用 DOMjudge 的脚本。
        foreach (['problem' => 'problem_id', 'language' => 'language', 'entry_point' => 'entry_point',
                  'code' => 'file', '_token' => '_token'] as $field => $name) {
            $view[$field]->vars['full_name'] = $name;
        }
    }
}
