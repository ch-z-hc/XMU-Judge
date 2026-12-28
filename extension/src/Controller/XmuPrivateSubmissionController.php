<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Problem, User};
use App\Service\{ConfigurationService, XmuPrivateSubmissions};
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/team/p/{pid<\d+>}', name: 'xmu_problemset_private_')]
final class XmuPrivateSubmissionController extends AbstractController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private readonly XmuPrivateSubmissions $jobs,
        private readonly EntityManagerInterface $em,
        private readonly ConfigurationService $config,
    ) {}

    private function actor(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->getEnabled() || $this->isGranted('IS_IMPERSONATOR')) {
            throw $this->createAccessDeniedException();
        }
        return $user;
    }

    #[Route('/private-submit', name: 'submit', methods: ['POST'])]
    public function submit(Request $request, int $pid): Response
    {
        $uid = $this->actor()->getUserid();
        $form = $request->request;
        if (!$this->isCsrfTokenValid("private-submit-$pid", $form->getString('_token'))) {
            throw $this->createAccessDeniedException('表单已过期，请刷新页面。');
        }
        if (!$this->jobs->allowed($pid, $uid)) {
            throw $this->createNotFoundException();
        }
        try {
            $code = $form->getString('code');
            $file = $request->files->get('answer');
            if ($file !== null) {
                if (!$file instanceof UploadedFile || !$file->isValid() || !$file->getSize()
                    || $file->getSize() > $this->jobs->limit() * 1024 || trim($code) !== '') {
                    throw new DomainException('请上传一个非空源文件或粘贴代码，最多 ' . $this->jobs->limit() . ' KiB。');
                }
                $code = $file->getContent();
            }
            $submitId = $this->jobs->enqueue($pid, $uid, $form->getString('fingerprint'), $form->getString('language'), $code);
            $detailUrl = $this->generateUrl('xmu_problemset_private_submission', compact('pid', 'submitId'));
            return $request->isXmlHttpRequest() ? $this->json(compact('detailUrl'), 200, self::HEADERS) : $this->redirect($detailUrl);
        } catch (DomainException $e) {
            if ($request->isXmlHttpRequest()) {
                return $this->json(['error' => $e->getMessage()], 422, self::HEADERS);
            }
            $this->addFlash('danger', $e->getMessage());
            return $this->redirectToRoute('xmu_problemset_show', ['pid' => $pid, '_fragment' => 'submit_code']);
        }
    }

    #[Route('/private-submissions', name: 'submissions', methods: ['GET'])]
    public function submissions(Request $request, int $pid): Response
    {
        $user = $this->actor();
        try {
            $page = $this->jobs->page($pid, $user->getUserid(), $request->query->getInt('page', 1),
                $request->query->getInt('rows', 10));
        } catch (DomainException) {
            throw $this->createNotFoundException();
        }
        return $this->render('xmu/problemset/submissions.html.twig', $page + [
            'problem' => $this->em->find(Problem::class, $pid), 'privateSubmit' => true,
            'teamView' => $user->getTeam() !== null, 'profileIds' => [], 'isFiltered' => false, 'form' => [],
        ], new Response(headers: self::HEADERS));
    }

    #[Route('/private-submissions/{submitId<\d+>}', name: 'submission', methods: ['GET'])]
    public function detail(Request $request, int $pid, int $submitId): Response
    {
        $user = $this->actor();
        $poll = $request->query->getBoolean('status_only');
        $row = $this->jobs->detail($pid, $user->getUserid(), $submitId, $poll) ?? throw $this->createNotFoundException();
        if ($poll) {
            return $this->json($row, 200, self::HEADERS);
        }
        $report = json_decode($row['report'] ?? 'null', true);
        $cases = $report['cases'] ?? [];
        $code = $row['sourcecode'];
        unset($row['sourcecode'], $row['report']);
        $row['name'] = $row['prob_name'];
        $row['practice_id'] = null;
        $row['output_compile'] = $report['compile'] ?? null;
        return $this->render('xmu/problemset/submission.html.twig', [
            'problem' => $this->em->find(Problem::class, $pid), 'privateSubmit' => true,
            'teamView' => $user->getTeam() !== null, 'profileIds' => [], 'submission' => $row,
            'cases' => $cases, 'totalMs' => $cases ? (int)round(1000 * array_sum(array_column($cases, 'runtime'))) : null,
            'peakMemory' => $cases ? max(array_column($cases, 'memory')) : null, 'sourceSize' => strlen($code),
            'files' => $this->config->get('allow_team_submission_download')
                ? [['filename' => $row['langid'] === 'py3' ? 'main.py' : 'main.cpp', 'sourcecode' => $code]] : [],
        ], new Response(headers: self::HEADERS));
    }
}
