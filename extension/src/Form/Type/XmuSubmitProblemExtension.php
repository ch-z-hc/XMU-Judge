<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Entity\{ContestProblem, Problem};
use App\Service\{DOMJudgeService, XmuPractice};
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\{AbstractTypeExtension, FormBuilderInterface, FormEvent, FormEvents, FormInterface, FormView};
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\OptionsResolver\{Options, OptionsResolver};
use Symfony\Component\Validator\Constraints\NotNull;

// 正式赛仍用 DOMjudge 的表单、提交控制器和评测流程。选项及令牌都绑定本场。
final class XmuSubmitProblemExtension extends AbstractTypeExtension
{
    public function __construct(
        private readonly DOMJudgeService $dj,
        private readonly XmuPractice $practice,
        private readonly RequestStack $requests,
    ) {}

    public static function getExtendedTypes(): iterable
    {
        return [SubmitProblemType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('csrf_token_id', function (Options $options): string {
            $team = $this->dj->getUser()?->getTeamId();
            return sprintf('team_submit_%d_%d', $team, $this->dj->getCurrentContest($team)?->getCid());
        });
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['pasteLimit'] = $this->practice->sourceLimit();
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        if (!XmuPractice::legacyClient($this->requests->getCurrentRequest())) {
            return;
        }
        // 仅兼容旧客户端读取选项，实际提交仍要通过 cpp23 的白名单校验。
        foreach ($view['language']->vars['choices'] as $choice) {
            if ($choice->value === 'cpp23') {
                $view['language']->vars['choices'][] = new ChoiceView($choice->data, 'cpp', $choice->label, ['hidden' => true]);
                break;
            }
        }
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // 归档和虚拟参赛由 XmuArchiveSubmitType 提供对应场次及题目。
        if ($builder->getType()->getInnerType() instanceof XmuArchiveSubmitType) {
            return;
        }
        $request = $this->requests->getCurrentRequest();
        if (XmuPractice::legacyClient($request)) {
            $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($request): void {
                $data = $event->getData();
                $alias = ($data['language'] ?? null) === 'cpp';
                $request->getSession()->set('xmu_submit_cpp_alias', $alias);
                if ($alias) {
                    $data['language'] = 'cpp23';
                    $event->setData($data);
                }
            });
        }
        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
            $contest = $this->dj->getCurrentContest($this->dj->getUser()?->getTeamId());
            $problems = $contest ? $this->practice->problems($contest) : [];
            $request = $this->requests->getCurrentRequest();
            $event->getForm()->add('problem', EntityType::class, [
                'class' => Problem::class,
                'choices' => array_map(static fn(ContestProblem $cp) => $cp->getProblem(), $problems),
                'choice_value' => static fn(?Problem $p) => $p
                    ? XmuPractice::submitLabel($problems[$p->getProbid()]->getShortname(), $request) : '',
                'choice_label' => static fn(Problem $p) => $problems[$p->getProbid()]->getShortname() . ' - ' . $p->getName(),
                'placeholder' => 'Select a problem',
                'constraints' => [new NotNull(message: '请选择题目。')],
            ]);
        }, -10);
    }
}
