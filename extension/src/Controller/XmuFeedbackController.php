<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\{XmuFeedback, XmuFeedbackImage};
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class XmuFeedbackController extends AbstractController
{
    public function __construct(private readonly XmuFeedback $feedback) {}

    private function uid(): int
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->getEnabled()) {
            throw $this->createAccessDeniedException();
        }
        return $user->getUserid();
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    #[Route('/feedback/count', name: 'xmu_feedback_count', methods: ['GET'])]
    public function count(Request $request): Response
    {
        $inbox = $request->query->getBoolean('inbox');
        if ($inbox) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }
        return $this->privateResponse(new JsonResponse(['count' => $this->feedback->count($this->uid(), $inbox)]));
    }

    #[Route('/feedback/image/{message<\d+>}/{position<\d+>}', name: 'xmu_feedback_image', methods: ['GET'])]
    public function image(int $message, int $position): Response
    {
        $image = $this->feedback->image($this->uid(), $this->isGranted('ROLE_ADMIN'), $message, $position);
        return $this->privateResponse(new Response($image, 200, ['Content-Type' => 'image/webp']));
    }

    #[Route('/feedback/{id<[1-9]\d*>}', name: 'xmu_feedback', methods: ['GET', 'POST'])]
    public function personal(Request $request, int $id = 0): Response
    {
        return $this->conversation($request, $id, false);
    }

    #[Route('/jury/feedback/{id<[1-9]\d*>}', name: 'jury_xmu_feedback', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function inbox(Request $request, int $id = 0): Response
    {
        return $this->conversation($request, $id, true);
    }

    private function conversation(Request $request, int $id, bool $inbox): Response
    {
        $uid = $this->uid();
        $route = $inbox ? 'jury_xmu_feedback' : 'xmu_feedback';
        $csrf = $route . '_' . $uid . '_' . $id;
        if ($request->isMethod('POST')) {
            $form = $request->request;
            if (!$this->isCsrfTokenValid($csrf, $form->getString('_token'))) {
                return $this->privateResponse(new Response('登录状态已变化，请刷新页面后再试。', 403, ['Content-Type' => 'text/plain; charset=UTF-8']));
            }
            if (!$inbox && $id && $form->has('read')) {
                $this->feedback->read($uid, $id, $form->getInt('read'));
                return new Response(null, 204);
            }
            try {
                $threadId = $this->feedback->send($uid, $inbox, $id, $form->getString('key'),
                    $form->getString('body'), $request->files->all('images'));
            } catch (DomainException $e) {
                return $this->privateResponse(new Response($e->getMessage(), 422, ['Content-Type' => 'text/plain; charset=UTF-8']));
            } catch (TooManyRequestsHttpException $e) {
                return $this->privateResponse(new Response($e->getMessage(), 429, ['Content-Type' => 'text/plain; charset=UTF-8'] + $e->getHeaders()));
            }
            if (!$request->isXmlHttpRequest()) {
                return $this->redirectToRoute($route, ['id' => $threadId], 303);
            }
            return $this->privateResponse(new JsonResponse([
                'url' => $this->generateUrl($route, ['id' => $threadId]), 'key' => bin2hex(random_bytes(16)),
            ]));
        }

        $page = max(1, min(100000, $request->query->getInt('page', 1)));
        $list = $this->feedback->threads($uid, $inbox, $page);
        $more = count($list) > XmuFeedback::PAGE_SIZE;
        if ($more) {
            array_pop($list);
        }
        // 从首页优先打开未读回复，手动新建或浏览历史时保留当前页。
        $openUnread = !$request->isXmlHttpRequest() && !$request->query->has('page')
            && !$request->query->getBoolean('new') && !empty($list[0]['unread']);
        if (!$id && $list && ($inbox || $openUnread)) {
            return $this->redirectToRoute($route, ['id' => $list[0]['id'], 'page' => $page > 1 ? $page : null]);
        }
        $thread = $id ? $this->feedback->thread($uid, $inbox, $id) : null;
        $since = $request->isXmlHttpRequest() ? max(0, $request->query->getInt('since')) : 0;
        $messages = $thread ? $this->feedback->messages($thread, $since) : [];
        $data = compact('inbox', 'route', 'list', 'page', 'more', 'thread', 'messages', 'id');
        if ($request->isXmlHttpRequest()) {
            return $this->privateResponse(new JsonResponse([
                'id' => $id, 'unread' => (bool)($thread['unread'] ?? false),
                'last' => $thread['last_message'] ?? 0,
                'list' => $this->renderView('xmu/feedback/list.html.twig', $data),
                'messages' => $this->renderView('xmu/feedback/messages.html.twig', $data),
            ]));
        }
        return $this->privateResponse($this->render('xmu/feedback/index.html.twig', $data + [
            'csrf' => $csrf, 'key' => bin2hex(random_bytes(16)), 'maxLength' => XmuFeedback::MAX_LENGTH,
            'maxCount' => XmuFeedbackImage::MAX_COUNT, 'maxBytes' => XmuFeedbackImage::MAX_BYTES,
        ]));
    }
}
