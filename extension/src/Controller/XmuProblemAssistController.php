<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\XmuAssistJobs;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(new Expression("is_granted('ROLE_TEAM') or is_granted('ROLE_JURY') or is_granted('ROLE_ADMIN')"))]
final class XmuProblemAssistController extends AbstractController
{
    #[Route('/team/p/{pid<\d+>}/trial/assist', name: 'xmu_problemset_assist', methods: ['GET', 'POST'])]
    public function check(Request $request, int $pid, XmuAssistJobs $jobs): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->getEnabled() || !$this->isGranted('IS_AUTHENTICATED_FULLY')
            || $this->isGranted('IS_IMPERSONATOR')) {
            throw $this->createAccessDeniedException();
        }
        $uid = $user->getUserid();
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
                        ] : null, $form->getString('request_id'), $form->has('generate') ? $form->getString('generate') : null);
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
