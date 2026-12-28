<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\{XmuPractice, XmuQojDesktop, XmuQojJobs};
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Cookie, File\UploadedFile, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class XmuQojController extends AbstractController
{
    private function requireAuthorizedUid(XmuQojJobs $jobs): int
    {
        $user = $this->getUser();
        if (!$user instanceof User || $this->isGranted('IS_IMPERSONATOR') || !$jobs->authorized($user->getUserid())) {
            throw $this->createAccessDeniedException('请使用个人账号管理题库题目。');
        }
        return $user->getUserid();
    }

    #[Route('/public/p/qoj/session', name: 'xmu_qoj_session', methods: ['POST'])]
    public function session(Request $request, XmuQojJobs $jobs, XmuQojDesktop $desktop, XmuPractice $practice): Response
    {
        $uid = $this->requireAuthorizedUid($jobs);
        $form = $request->request;
        $loopback = in_array($request->getClientIp(), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1'], true);
        if ((!$request->isSecure() && !$loopback)
            || !$this->isCsrfTokenValid('qoj-window', (string)$form->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $action = (string)$form->get('action');
        if (!$this->isGranted('ROLE_JURY') && !in_array($action, ['cancel', 'unlink'], true) && $practice->hasLiveContest()) {
            $response = $this->json(['error' => '比赛进行期间暂不可使用隔离浏览器验证。'], 422);
            $response->headers->set('Cache-Control', 'private, no-store');
            return $response;
        }
        try {
            $result = $desktop->action($uid, $request->getSession(),
                $action, (string)$form->get('attempt'));
            $proof = $result['proof'] ?? null;
            unset($result['proof']);
            $response = $this->json($result);
            if ($proof !== null) {
                $response->headers->setCookie(Cookie::create('xmu_qoj_view', $proof, time() + 25,
                    '/p/qoj/view', null, $request->isSecure(), true, false, Cookie::SAMESITE_STRICT));
            }
        } catch (DomainException $e) {
            $response = $this->json(['error' => $e->getMessage()], 422);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/public/p/qoj', name: 'xmu_problemset_qoj', methods: ['GET', 'POST'])]
    public function index(Request $request, XmuQojJobs $jobs): Response
    {
        $uid = $this->requireAuthorizedUid($jobs);
        if ($request->isMethod('GET') && $request->query->getBoolean('example')) {
            return $this->file(dirname(__DIR__, 2) . '/resources/qoj/example.json', 'qoj-example.json');
        }
        $text = '';
        $anonymous = false;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('qoj', (string)$request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $action = $request->request->get('action', 'add');
                if (!in_array($action, ['add', 'cancel', 'retry'], true) || $request->request->has('browser_mode')) {
                    throw new DomainException('导入页面已更新，请刷新页面。');
                }
                if ($action !== 'cancel' && $request->request->get('confirm_ai') !== '1') {
                    throw new DomainException('请确认将题面和样例发送给 OpenAI。');
                }
                $version = $request->request->get('account_version');
                if (in_array($action, ['cancel', 'retry'], true)) {
                    $jobs->change($uid, $request->request->getInt('id'), $action === 'cancel', $version);
                } else {
                    $text = (string)$request->request->get('sources');
                    $anonymous = $version === '';
                    $file = $request->files->get('statement');
                    $payload = null;
                    if ($file !== null) {
                        if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > 1024 * 1024 || !$file->getSize()) {
                            throw new DomainException('请上传不超过 1 MB 的非空题面文件。');
                        }
                        $payload = $file->getContent();
                        if (!mb_check_encoding($payload, 'UTF-8') || str_contains($payload, "\0")) {
                            throw new DomainException('请使用 UTF-8 格式的 HTML 或 JSON 题面。');
                        }
                    }
                    $count = $jobs->enqueue($uid, XmuQojJobs::sources($text), $payload, version: $anonymous ? null : $version);
                    $this->addFlash('success', $count ? "已添加 $count 项任务。" : '所选题目已在队列中。');
                }
                return $this->redirectToRoute('xmu_problemset_qoj', [], 303);
            } catch (DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }
        $params = $jobs->listing($uid, max(1, min(100000, $request->query->getInt('page', 1))));
        $part = $request->isMethod('GET') && $request->query->getBoolean('progress');
        $view = $part ? '_qoj_jobs' : 'qoj';
        $response = $this->render("xmu/problemset/$view.html.twig", $params + [
            'sources' => $text, 'partial' => $part, 'anonymous' => $anonymous,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        if ($part) {
            $response->headers->set('X-XMU-Progress', '1');
        }
        return $response;
    }
}
