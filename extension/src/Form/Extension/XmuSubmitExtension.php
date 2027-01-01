<?php declare(strict_types=1);

namespace App\Form\Extension;

use App\Entity\Language;
use App\Form\Type\SubmitProblemType;
use App\Service\{DOMJudgeService, XmuPractice};
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\{AbstractTypeExtension, FormBuilderInterface, FormError, FormEvent, FormEvents, FormInterface};
use Symfony\Component\OptionsResolver\{Options, OptionsResolver};

final class XmuSubmitExtension extends AbstractTypeExtension
{
    public function __construct(private readonly DOMJudgeService $dj) {}

    public static function getExtendedTypes(): iterable
    {
        yield SubmitProblemType::class;
    }

    // 先按比赛或题目取得可用语言，再统一三个入口的顺序、名称和粘贴文件后缀。
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $languages = $options['languages'] ?? $builder->get('language')->getOption('choices');
        $builder->add('language', EntityType::class, [
            'class' => Language::class,
            'choices' => XmuPractice::contestLanguages($languages),
            'choice_label' => static fn(Language $lang) => XmuPractice::SUBMIT_LANGUAGES[$lang->getLangid()],
            'choice_attr' => static fn(Language $lang) => [
                'data-ext' => $lang->getExtensions()[0] ?? 'txt',
                'data-entry' => $lang->getRequireEntryPoint() ? '1' : '0',
            ],
            'placeholder' => 'Select a language',
            'data' => $options['selected_language'] ?? null,
        ]);
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $language = $event->getForm()->get('language');
            if (!$language->getData()) {
                $language->addError(new FormError('请选择有效的编程语言。'));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        // 原生入口点校验会直接调用语言对象，缺少有效语言时先报告选项错误。
        $resolver->setDefault('validation_groups', static fn(FormInterface $form) =>
            $form->get('language')->getData() instanceof Language ? ['Default'] : []);
        // 防止旧标签页将代码提交到其他账号或比赛。
        $resolver->setDefault('csrf_token_id', function (Options $options): string {
            $user = $this->dj->getUser();
            $team = $user?->getTeamId();
            $cid = $team ? $this->dj->getCurrentContest($team)?->getCid() : null;
            return sprintf('xmu_submit_%d_%d_%d', $user?->getUserid(), $team, $cid);
        });
        $resolver->setDefault('csrf_message', '提交页面已过期，请确认当前身份和比赛后重新提交。');
    }
}
