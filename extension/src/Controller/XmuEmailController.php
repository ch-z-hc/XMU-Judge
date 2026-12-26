<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\{XmuEmailAccounts, XmuEmailCodes, XmuMail};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\{JsonResponse, RedirectResponse, Request, Response};
use Symfony\Component\HttpKernel\Event\{ControllerEvent, ResponseEvent};
use Symfony\Component\Routing\Attribute\Route;

final class XmuEmailController extends AbstractController
{
    private const VERIFIED = 'xmu_verified_registration';
    private const STUDENT_SUFFIX = '@stu.xmu.edu.cn';

    public function __construct(
        private readonly Connection $db,
        private readonly XmuEmailCodes $codes,
        private readonly XmuMail $mail,
        #[Autowire(param: 'min_password_length')] private readonly int $minimum,
    ) {}

    private static function studentEmail(string $email): bool
    {
        return XmuEmailAccounts::valid($email) && substr_count($email, '@') === 1
            && str_ends_with(strtolower($email), self::STUDENT_SUFFIX);
    }

    private function open(string $group): bool
    {
        return (bool)$this->db->fetchOne('SELECT 1 FROM team_category
            WHERE externalid = ? AND allow_self_registration = 1 AND visible = 1', [$group]);
    }

    #[Route('/register/username', name: 'xmu_username_check', methods: ['POST'])]
    public function username(Request $request): JsonResponse
    {
        $session = $request->getSession();
        $user = $this->getUser();
        $state = $request->attributes->get('xmu');
        $now = time();
        $verified = $session->get(self::VERIFIED);
        if ($user === null && ($verified['until'] ?? 0) > $now && self::studentEmail($verified['email'])) {
            $token = 'register_solo';
            $group = 'xmu-solo';
        } elseif ($user instanceof User && $user->getRoleList() === ['team'] && ($state['category'] ?? null) === 'xmu-solo') {
            $token = 'register_team_' . $state['userId'];
            $group = 'xmu-team';
        } else {
            return new JsonResponse([], Response::HTTP_FORBIDDEN);
        }
        if (!$this->isCsrfTokenValid($token, $request->request->getString('_token')) || !$this->open($group)) {
            return new JsonResponse([], Response::HTTP_FORBIDDEN);
        }
        $username = trim($request->request->getString('username'));
        if (!preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{2,31}$/D', $username)) {
            return new JsonResponse([], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $checks = $session->get('xmu_username_checks');
        if (!$checks || $checks['until'] <= $now) {
            $checks = ['until' => $now + 60, 'count' => 0];
        }
        if (++$checks['count'] > 60) {
            return new JsonResponse([], Response::HTTP_TOO_MANY_REQUESTS);
        }
        $session->set('xmu_username_checks', $checks);

        // 个人用户名也用作参赛名，队伍的参赛名由队长另填。
        $taken = $this->db->fetchOne('SELECT 1 FROM `user` WHERE username = ?', [$username])
            || ($group === 'xmu-solo' && $this->db->fetchOne(
                'SELECT 1 FROM team t JOIN team_category c USING (categoryid)
                 WHERE c.externalid = ? AND COALESCE(t.display_name, t.name) = ? LIMIT 1', [$group, $username]
            ));
        return new JsonResponse(['taken' => $taken], headers: ['Cache-Control' => 'private, no-store']);
    }

    // 在同一个注册入口先确认邮箱，再交回原表单处理个人资料、学号和参赛身份。
    #[AsEventListener]
    public function registration(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!$event->isMainRequest() || !in_array($route, ['register', 'xmu_register'], true) || $this->getUser()) {
            return;
        }
        if (!$this->open('xmu-solo')) {
            throw $this->createAccessDeniedException('该组别暂未开放注册。');
        }
        $verified = $request->getSession()->get(self::VERIFIED);
        if ($verified && $verified['until'] > time() && !$request->query->has('change')
            && !$request->request->has('mail_action')) {
            // 切换注册要求前已验证的邮箱也须符合新规则，旧表单重新进入邮箱验证。
            if (!self::studentEmail($verified['email'])) {
                $request->getSession()->remove(self::VERIFIED);
                $event->setController(fn() => $this->redirectToRoute('register', [], Response::HTTP_SEE_OTHER));
                return;
            }
            if ($request->isMethod('POST')) {
                // 兼容仍使用 DOMjudge 原生嵌套字段的安装。
                $email = $route === 'register' ? $request->request->all('user_registration')['email'] ?? null
                    : $request->request->getString('email');
                if (!is_string($email) || trim($email) !== $verified['email']) {
                    throw $this->createAccessDeniedException('邮箱与已验证地址不一致，请重新验证。');
                }
            }
            $request->attributes->set('xmu_verified_email', $verified['email']);
            return;
        }
        $event->setController(fn() => $this->form($request, false));
    }

    #[AsEventListener]
    public function registered(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        if ($event->isMainRequest() && $request->attributes->has('xmu_verified_email')
            && $response instanceof RedirectResponse && $response->getTargetUrl() === $this->generateUrl('login')) {
            $request->getSession()->remove(self::VERIFIED);
        }
    }

    #[Route('/forgot-password', name: 'xmu_password_reset', defaults: ['_xmu_public' => true], methods: ['GET', 'POST'])]
    public function reset(Request $request): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('root');
        }
        return $this->form($request, true);
    }

    private function form(Request $request, bool $reset): Response
    {
        $purpose = $reset ? XmuEmailCodes::RESET : XmuEmailCodes::REGISTER;
        $token = 'email_' . $purpose;
        $form = $request->request;
        $email = trim($form->getString('email'));
        $error = null;
        $sent = false;
        $status = Response::HTTP_OK;

        if (!$this->mail->configured()) {
            $error = '邮件服务暂不可用，请联系管理员。';
            $status = Response::HTTP_SERVICE_UNAVAILABLE;
        } elseif ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($token, $form->getString('_token'))) {
                throw $this->createAccessDeniedException('页面已过期，请刷新后重试。');
            }
            try {
                if (!$reset && !self::studentEmail($email)) {
                    throw new DomainException('请使用厦大学生邮箱（' . self::STUDENT_SUFFIX . '）。');
                }
                if ($reset && !XmuEmailAccounts::valid($email)) {
                    throw new DomainException('请填写有效的邮箱地址。');
                }
                if ($form->getString('mail_action') === 'send') {
                    $this->codes->issue($purpose, $email, (string)$request->getClientIp());
                    $sent = true;
                } elseif ($reset) {
                    $password = $form->getString('password');
                    if (mb_strlen($password) < $this->minimum || strlen($password) > 72 ||
                        !preg_match('/\S/u', $password) || str_contains($password, "\0")) {
                        throw new DomainException("密码至少需要 {$this->minimum} 个字符，最长 72 字节，不能全为空格。");
                    }
                    if ($password !== $form->getString('confirm_password')) {
                        throw new DomainException('两次输入的密码不一致。');
                    }
                    $this->codes->consume($purpose, $email, trim($form->getString('code')), $password);
                    $this->addFlash('success', '密码已重置，请使用新密码登录。');
                    return $this->redirectToRoute('login', [], Response::HTTP_SEE_OTHER);
                } else {
                    $this->codes->consume($purpose, $email, trim($form->getString('code')));
                    if ($this->db->fetchOne('SELECT 1 FROM `user` WHERE TRIM(email) = ?', [$email])) {
                        throw new DomainException('此邮箱已注册，请登录或找回密码。');
                    }
                    $request->getSession()->set(self::VERIFIED, ['email' => $email, 'until' => time() + 1800]);
                    return $this->redirectToRoute('register', [], Response::HTTP_SEE_OTHER);
                }
            } catch (DomainException $e) {
                $error = $e->getMessage();
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            } catch (RetryableException) {
                $error = '请求繁忙，请稍后再试。';
                $status = Response::HTTP_SERVICE_UNAVAILABLE;
            }
        }

        return $this->render('xmu/security/email.html.twig', [
            'reset' => $reset, 'email' => mb_substr($email, 0, 254), 'sent' => $sent, 'error' => $error,
            'minimum' => $this->minimum, 'token' => $token,
            'showTeam' => false, 'studentSuffix' => self::STUDENT_SUFFIX,
        ], new Response(status: $status));
    }
}
