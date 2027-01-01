<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{ContestProblem, User};
use App\Form\Type\XmuArchiveSubmitType;
use App\Service\{SubmissionService, XmuContestRegistration, XmuPractice};
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\{FormError, FormFactoryInterface};
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class XmuPracticeSubmitController extends AbstractController
{
    public function __construct(
        private readonly XmuPractice $practice,
        private readonly XmuContestRegistration $registration,
        private readonly FormFactoryInterface $forms,
    ) {}

    #[IsGranted('ROLE_TEAM')]
    #[Route('/team/practice/{cid<\d+>}/submit/{label}', name: 'xmu_after_form', methods: ['GET', 'POST'])]
    public function submit(Request $request, int $cid, ?string $label = null): Response
    {
        $contest = $this->practice->contest($cid);
        $user = $this->getUser();
        $state = $request->attributes->get('xmu');
        if (!$user instanceof User || empty($state['canSubmit']) || !$user->getEnabled()
            || !$user->getTeam()?->getEnabled() || !$this->practice->matchesCategory($contest, $user->getTeam())) {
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
        $selected = $label === null ? null : XmuPractice::byLabel($problems, $label);
        $problem = $selected?->getProblem();
        $languages = $this->practice->submissionLanguages($problems, contestOrder: true);

        $form = $this->forms->createNamed('submit_problem', XmuArchiveSubmitType::class, [], [
            'action' => $this->generateUrl('xmu_after_form', ['cid' => $cid, 'label' => $label]),
            'csrf_token_id' => sprintf('xmu_after_form_%d_%d_%d_%s', $user->getUserid(), $user->getTeamId(), $cid, $label ?? ''),
            'problems' => $problems, 'languages' => $languages, 'selected_problem' => $problem,
        ]);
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
                $this->practice->withLockedContest($contest,
                    fn() => $this->practice->queueUpsolve($cp, $user, $language, $files, $entry));
                $this->addFlash('success', 'Submission done! Watch for the verdict in the list below.');
                return $this->redirectToRoute('xmu_after_view', ['cid' => $cid, 'tab' => 'records']);
            } catch (DomainException|BadRequestHttpException $error) {
                $form->addError(new FormError($error->getMessage()));
            }
        }

        $modal = $request->isXmlHttpRequest();
        return $this->render($modal ? 'team/submit_modal.html.twig' : 'team/submit.html.twig', [
            'event' => $contest, 'tab' => 'submit', 'current_team_contest' => $contest,
            'submission_languages' => $languages, 'problem' => $problem, 'form' => $form,
            'validFilenameRegex' => SubmissionService::FILENAME_REGEX,
            'pasteLimit' => $this->practice->sourceLimit(),
        ]);
    }
}
