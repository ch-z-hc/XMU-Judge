<?php declare(strict_types=1);

namespace App\Controller;

use App\Service\{XmuQojAccount, XmuQojJobs};
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{File\UploadedFile, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_JURY')]
final class XmuQojController extends AbstractController
{
    #[Route('/public/p/qoj/account', name: 'xmu_qoj_account', methods: ['POST'])]
    public function account(Request $request, XmuQojAccount $accounts): Response
    {
        $form = $request->request;
        $password = (string)$form->get('qoj_password');
        $form->remove('qoj_password');
        unset($_POST['qoj_password']);
        $loopback = in_array($request->getClientIp(), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['127.0.0.1', 'localhost', '[::1]'], true);
        if ((!$request->isSecure() && !$loopback)
            || !$this->isCsrfTokenValid('qoj-account', (string)$form->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $action = (string)$form->get('action');
            $accounts->change($this->getUser()->getUserid(), $action, (string)$form->get('qoj_username'), $password);
            if ($action === 'unlink') {
                $this->addFlash('success', '已清除本地绑定和登录会话。');
            }
        } catch (DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        } finally {
            unset($password);
        }
        return $this->redirectToRoute('xmu_problemset_qoj', ['account' => 1], 303);
    }

    private function connector(): Response
    {
        $path = tempnam(sys_get_temp_dir(), 'xmu-qoj-extension-');
        if (!$path) {
            throw new \RuntimeException('无法创建浏览器扩展。');
        }
        try {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('无法打包浏览器扩展。');
            }
            foreach (['manifest.json', 'router.js', 'reader.js', 'import.js'] as $file) {
                $zip->addFile(dirname(__DIR__, 2) . '/resources/qoj/connector/' . $file, $file);
            }
            if (!$zip->close()) {
                throw new \RuntimeException('无法写入浏览器扩展。');
            }
            clearstatcache(true, $path);
            return $this->file($path, 'xmu-qoj.zip')->deleteFileAfterSend();
        } catch (\Throwable $e) {
            if (is_file($path)) {
                unlink($path);
            }
            throw $e;
        }
    }

    // 浏览器提供的题面始终作为用户补充文件校验，不能改变服务器上的账号认证状态。
    private function browser(Request $request, XmuQojJobs $jobs, int $uid, string $action): Response
    {
        $form = $request->request;
        try {
            if (!$jobs->authorized($uid)) {
                throw $this->createAccessDeniedException();
            }
            $sources = XmuQojJobs::sources((string)$form->get('sources'));
            if ($action === 'browser-sources') {
                return $this->json(['sources' => $sources]);
            }
            if (count($sources) !== 1 || !str_starts_with($sources[0], 'problem/')) {
                throw new DomainException('浏览器每次只能传回一道题面。');
            }
            $id = substr($sources[0], 8);
            $html = (string)$form->get('html');
            $pdf = (string)$form->get('pdf');
            if (strlen($html) > 1048576 || !mb_check_encoding($html, 'UTF-8') || str_contains($html, "\0")
                || !preg_match('~\A<div>#\s*' . $id . '\s*[.．]~u', $html)) {
                throw new DomainException('浏览器题面与题号不一致或文字超过 1 MiB。');
            }
            $frame = '<iframe id="statements-pdf" src="/download.php?type=statement&id=' . $id . '"></iframe>';
            if ($pdf !== '') {
                $bytes = strlen($pdf) <= 11184812 ? base64_decode($pdf, true) : false;
                if (!str_ends_with($html, $frame) || !$bytes || !str_starts_with($bytes, '%PDF-') || strlen($bytes) > 8388608) {
                    throw new DomainException('题面 PDF 缺失、编号不符或超过 8 MiB。');
                }
            } elseif (!str_contains($html, '<div id="tab-statement">') || str_contains($html, '<iframe')) {
                throw new DomainException('缺少完整的题面内容。');
            }
            $safe = str_replace([$frame, '<div id="tab-statement">'], '', $html);
            if (str_contains(preg_replace('~</?(?:div|br|p|li|pre|h[1-5])>~', '', $safe), '<')) {
                throw new DomainException('只能传回题面文字与公开样例。');
            }
            $payload = json_encode(['format' => 'browser-v1', 'html' => $html, 'pdf' => $pdf],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            return $this->json(['added' => $jobs->enqueue($uid, $sources, $payload)]);
        } catch (DomainException $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        }
    }

    #[Route('/public/p/qoj', name: 'xmu_problemset_qoj', methods: ['GET', 'POST'])]
    public function index(Request $request, XmuQojJobs $jobs): Response
    {
        $uid = $this->getUser()->getUserid();
        if ($request->isMethod('GET') && $request->query->getBoolean('connector')) {
            return $this->connector();
        }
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
                if (in_array($action, ['browser-sources', 'browser-import'], true)) {
                    return $this->browser($request, $jobs, $uid, $action);
                }
                if ($request->request->has('browser_mode')) {
                    throw new DomainException('浏览器连接已断开，请重新连接后再提交。');
                }
                $version = $request->request->get('account_version');
                if (in_array($action, ['cancel', 'retry'], true)) {
                    $jobs->change($uid, $request->request->getInt('id'), $action === 'cancel', $version);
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
                    $count = $jobs->enqueue($uid, XmuQojJobs::sources($text), $payload, version: $version);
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
            'sources' => $text, 'partial' => $part, 'openAccount' => $request->query->getBoolean('account'),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        if ($part) {
            $response->headers->set('X-XMU-Progress', '1');
        }
        return $response;
    }
}
