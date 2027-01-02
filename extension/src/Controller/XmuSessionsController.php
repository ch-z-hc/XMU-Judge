<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\XmuSessions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class XmuSessionsController extends AbstractController
{
    #[Route('/account/sessions', name: 'xmu_sessions', methods: ['GET', 'POST'])]
    public function sessions(Request $request, XmuSessions $sessions): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if ($request->isMethod('POST')) {
            $target = $request->request->getString('device');
            if (!$this->isCsrfTokenValid('xmu_sessions', $request->request->get('_token'))
                || ($target !== 'others' && !preg_match('/^[0-9a-f]{32}$/D', $target))) {
                throw $this->createAccessDeniedException();
            }
            // 等 Symfony 保存当前会话、释放行锁后再删除，避免两台设备同时操作时互相等待。
            $request->attributes->set('_xmu_revoke_device', $target);
            $this->addFlash('success', $target === 'others' ? '已退出其他设备的登录。' : '已退出该设备的登录。');
            return $this->redirectToRoute('xmu_sessions', [], Response::HTTP_SEE_OTHER);
        }
        return $this->render('xmu/sessions.html.twig', ['devices' => $sessions->active($request, $user)]);
    }
}
