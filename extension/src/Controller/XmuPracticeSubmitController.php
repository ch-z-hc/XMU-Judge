<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{ContestProblem, Language, Problem, User};
use App\Form\Type\SubmitProblemType;
use App\Service\{SubmissionService, XmuContestRegistration, XmuPractice};
use DomainException;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\{FormError, FormFactoryInterface, FormInterface};
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\NotNull;

final class XmuPracticeSubmitController extends AbstractController
{
    public function __construct(
        private readonly XmuPractice $practice,
        private readonly XmuContestRegistration $registration,
        private readonly FormFactoryInterface $forms,
    ) {}

    #[IsGranted('ROLE_TEAM')]
    #[Route('/team/practice/{cid<\d+>}/submit/{pid<\d+>}', name: 'xmu_after_form', methods: ['GET', 'POST'])]
    public function submit(Request $request, int $cid, ?int $pid = null): Response
    {
        $contest = $this->practice->contest($cid);
        $user = $this->getUser();
        $state = $request->attributes->get('xmu');
        if (!$user instanceof User || empty($state['canSubmit']) || !$user->getEnabled()
            || !$user->getTeam()?->getEnabled() || $user->getTeam()->getCategory() !== $contest->getTeamCategories()->first()) {
            throw $this->createAccessDeniedException('请确认登录账号与比赛组别一致，个人账号需先完善资料。');
        }
        if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_JURY')
            && $this->registration->hasRegisteredLiveContest($user->getTeamId())) {
            throw $this->createAccessDeniedException(XmuContestRegistration::LIVE_PROBLEMSET_SUBMIT_DENIED);
        }
        if (!$contest->getAllowSubmit()) {
            throw $this->createAccessDeniedException('该场比赛已暂停提交。');
        }
        $problems = array_filter($this->practice->problems($contest),
            static fn(ContestProblem $cp) => $cp->getAllowJudge());
        if ($pid !== null && !isset($problems[$pid])) {
            throw $this->createNotFoundException('该题目未开放补题。');
        }
        $problem = $pid === null ? null : $problems[$pid]->getProblem();
        $languages = $this->practice->submissionLanguages($problems);

        // 只在子字段预选题目，防止原生 PRE_SET_DATA 按当前比赛重建并隐藏题单。
        $form = $this->forms->createBuilder(SubmitProblemType::class, [], [
            'action' => $this->generateUrl('xmu_after_form', ['cid' => $cid, 'pid' => $pid]),
            'csrf_protection' => true,
            'csrf_token_id' => sprintf('xmu_after_form_%d_%d_%d_%d', $user->getUserid(), $user->getTeamId(), $cid, $pid ?? 0),
            'csrf_message' => '表单已过期或参赛身份已变更，请刷新后再提交。',
            // 原生入口点校验会直接调用语言对象。缺少有效语言时先报告选项错误。
            'validation_groups' => static fn(FormInterface $form) =>
                $form->get('language')->getData() instanceof Language ? ['Default'] : [],
        ])->add('problem', EntityType::class, [
            'class' => Problem::class,
            'choices' => array_map(static fn(ContestProblem $cp) => $cp->getProblem(), $problems),
            'choice_label' => static fn(Problem $p) => $problems[$p->getProbid()]->getShortname() . ' - ' . $p->getName(),
            'placeholder' => 'Select a problem',
            'constraints' => [new NotNull(message: '请选择题目。')],
            'data' => $problem,
        ])->add('language', EntityType::class, [
            'class' => Language::class,
            'choices' => $languages,
            'choice_label' => 'name',
            'choice_attr' => static fn(Language $l) => ['data-ext' => $l->getExtensions()[0] ?? 'txt'],
            'placeholder' => 'Select a language',
        ])->getForm();

        $form->handleRequest($request);
        if ($request->isMethod('POST') && !$form->isSubmitted()) {
            throw new BadRequestHttpException('请使用补题表单提交。');
        }
        if ($form->isSubmitted() && !$form->get('language')->getData()) {
            $form->get('language')->addError(new FormError('请选择有效的编程语言。'));
        }
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $cp = $problems[$form->get('problem')->getData()->getProbid()];
                $language = $form->get('language')->getData();
                if (!isset($this->practice->languages($cp)[$language->getLangid()])) {
                    throw new DomainException('该题目不支持所选语言。');
                }
                $files = $form->get('code')->getData();
                $files = is_array($files) ? $files : [$files];
                if (!$files) {
                    throw new DomainException('请选择源文件。');
                }
                foreach ($files as $file) {
                    if (!$file instanceof UploadedFile || !$file->isValid() || !$file->getSize()) {
                        throw new DomainException('请检查源文件是否为空或超出上传限制。');
                    }
                }
                $entry = $language->getRequireEntryPoint() ? (string)$form->get('entry_point')->getData() : '';
                $submission = $this->practice->withLockedContest($contest,
                    fn() => $this->practice->queueUpsolve($cp, $user, $language, $files, $entry));
                $sid = $submission->getSubmitid();
                $detailUrl = $this->generateUrl('xmu_submission', ['submitId' => $sid]);
                // 保留已安装的 submit 1.1.2 用于确认提交成功的响应字段。
                return $request->isXmlHttpRequest() ? $this->json([
                    'url' => $this->generateUrl('xmu_problemset_submission', ['pid' => $cp->getProbid(), 'submitId' => $sid]),
                    'detailUrl' => $detailUrl,
                ]) : $this->redirect($detailUrl);
            } catch (DomainException|BadRequestHttpException $error) {
                $form->addError(new FormError($error->getMessage()));
            }
        }

        if ($request->isXmlHttpRequest() && $request->isMethod('POST')) {
            $errors = [];
            foreach ($form->getErrors(true) as $error) {
                $errors[] = $error->getMessage();
            }
            return $this->json(['error' => implode(' ', $errors) ?: '请检查提交内容和文件大小。'], 422);
        }
        $modal = $request->isXmlHttpRequest() && !$form->isSubmitted();
        return $this->render($modal ? 'team/submit_modal.html.twig' : 'team/submit.html.twig', [
            'event' => $contest, 'tab' => 'submit', 'current_team_contest' => $contest, 'isPractice' => true,
            'submission_languages' => $languages, 'problem' => $problem, 'form' => $form,
            'validFilenameRegex' => SubmissionService::FILENAME_REGEX,
        ]);
    }
}
