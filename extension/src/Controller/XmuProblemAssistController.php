<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\{XmuAssistConfig, XmuAssistJobs, XmuProblemAccess};
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(new Expression("is_granted('ROLE_TEAM') or is_granted('ROLE_JURY') or is_granted('ROLE_ADMIN')"))]
final class XmuProblemAssistController extends AbstractController
{
    #[Route('/team/assist/settings', name: 'xmu_assist_settings', methods: ['GET'])]
    public function settings(XmuAssistConfig $config, XmuProblemAccess $access): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->getEnabled() || !$this->isGranted('IS_AUTHENTICATED_FULLY')
            || $this->isGranted('IS_IMPERSONATOR')) {
            throw $this->createAccessDeniedException();
        }
        $uid = $user->getUserid();
        if (!isset($access->trialActors([$uid])[$uid])) {
            throw $this->createAccessDeniedException();
        }
        $response = $this->render('xmu/assist_settings.html.twig', [
            'assistConfig' => $config->view($uid),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/team/assist/config', name: 'xmu_assist_config', methods: ['GET', 'POST'])]
    public function config(Request $request, XmuAssistConfig $config, XmuProblemAccess $access): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->getEnabled() || !$this->isGranted('IS_AUTHENTICATED_FULLY')
            || $this->isGranted('IS_IMPERSONATOR')) {
            throw $this->createAccessDeniedException();
        }
        $uid = $user->getUserid();
        if (!isset($access->trialActors([$uid])[$uid])) {
            throw $this->createAccessDeniedException();
        }
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            if ($request->isMethod('POST')) {
                $form = $request->request;
                if (!$this->isCsrfTokenValid('xmu-assist-config', $form->getString('_token'))) {
                    throw $this->createAccessDeniedException();
                }
                $action = $form->getString('action');
                if ($action === 'save') {
                    return $this->json($config->save($uid, [
                        'provider' => $form->getString('provider'),
                        'protocol' => $form->getString('protocol'),
                        'base_url' => $form->getString('base_url'),
                        'model' => $form->getString('model'),
                        'api_key' => $form->getString('api_key'),
                    ]), 200, $headers);
                }
                if ($action === 'models') {
                    return $this->json($config->fetchModels($uid, [
                        'provider' => $form->getString('provider'),
                        'protocol' => $form->getString('protocol'),
                        'base_url' => $form->getString('base_url'),
                        'api_key' => $form->getString('api_key'),
                    ]), 200, $headers);
                }
                if ($action === 'clear') {
                    return $this->json($config->clear($uid), 200, $headers);
                }
                throw new DomainException('无效的配置操作。');
            }
            return $this->json($config->view($uid), 200, $headers);
        } catch (DomainException $error) {
            return $this->json(['error' => $error->getMessage()], 422, $headers);
        }
    }

    #[Route('/team/p/{pid<\d+>}/trial/assist', name: 'xmu_problemset_assist', methods: ['GET', 'POST'])]
    public function check(Request $request, int $pid, XmuAssistJobs $jobs, XmuProblemAccess $access): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->getEnabled() || !$this->isGranted('IS_AUTHENTICATED_FULLY')
            || $this->isGranted('IS_IMPERSONATOR')) {
            throw $this->createAccessDeniedException();
        }
        $uid = $user->getUserid();
        if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_JURY') && $access->contests($pid)) {
            throw $this->createNotFoundException();
        }
        if (!$jobs->canReview($pid, $uid)) {
            throw $this->createAccessDeniedException();
        }
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            if (!$jobs->available($pid, $uid)) {
                throw new DomainException('AI 检查服务暂时离线，请稍后重试。');
            }
            if ($request->isMethod('POST')) {
                $form = $request->request;
                if (!$this->isCsrfTokenValid("xmu-assist-$pid", $form->getString('_token'))) {
                    throw $this->createAccessDeniedException();
                }
                $action = $form->getString('action');
                if (in_array($action, ['start', 'revise'], true) && $form->getString('confirm') === 'yes') {
                    $jobs->enqueue($pid, $uid, $form->getInt('version', -1), $form->getString('fingerprint'),
                        $form->getString('draft'), $action === 'revise' ? [
                            'id' => $form->getString('id'), 'selection' => $form->getString('selection'),
                            'note' => $form->getString('note'),
                        ] : null, $form->getString('request_id'), $form->getString('remove_checker') === 'yes');
                } elseif ($action === 'discard') {
                    $jobs->discard($pid, $uid, $form->getString('id'));
                } elseif ($action === 'accept' && $form->getString('confirm') === 'yes') {
                    $jobs->accept($pid, $uid, $form->getString('id'), $form->getString('draft'),
                        $form->getString('approval'), $form->getString('confirmed') === 'yes');
                    return $this->json(['accepted' => true], 200, $headers);
                } else {
                    throw new DomainException('请核对后确认操作。');
                }
            }
            return $this->json($jobs->status($pid, $uid), 200, $headers);
        } catch (DomainException $error) {
            if ($error->getCode() === 409) {
                return $this->json(['error' => $error->getMessage(), 'stale' => true], 409, $headers);
            }
            return $this->json(['error' => $error->getMessage()], 422, $headers);
        }
    }
}
