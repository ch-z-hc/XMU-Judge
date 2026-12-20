<?php declare(strict_types=1);

namespace App\Controller;

use App\Service\XmuQojJobs;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{File\UploadedFile, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_JURY')]
final class XmuQojController extends AbstractController
{
    #[Route('/public/p/qoj', name: 'xmu_problemset_qoj', methods: ['GET', 'POST'])]
    public function index(Request $request, XmuQojJobs $jobs): Response
    {
        $uid = $this->getUser()->getUserid();
        if ($request->isMethod('GET') && $request->query->getBoolean('example')) {
            return $this->file(dirname(__DIR__, 2) . '/resources/qoj/example.json', 'qoj-example.json');
        }
        $text = '';
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('qoj', (string)$request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $action = $request->request->get('action', 'add');
                if (in_array($action, ['cancel', 'retry'], true)) {
                    $jobs->change($uid, $request->request->getInt('id'), $action === 'cancel');
                } else {
                    $text = (string)$request->request->get('sources');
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
                    $count = $jobs->enqueue($uid, XmuQojJobs::sources($text), $payload);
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
        $response = $this->render("xmu/problemset/$view.html.twig", $params + ['sources' => $text]);
        $response->headers->set('Cache-Control', 'private, no-store');
        if ($part) {
            $response->headers->set('X-XMU-Progress', '1');
        }
        return $response;
    }
}
