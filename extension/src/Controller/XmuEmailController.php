<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\{XmuEmailAccounts, XmuEmailCodes, XmuMail};
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\Events;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\{InputBag, JsonResponse, RedirectResponse, Request, RequestStack, Response};
use Symfony\Component\HttpKernel\Event\{ControllerEvent, ResponseEvent};
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Core\AuthenticationEvents;
use Symfony\Component\Security\Core\Event\AuthenticationSuccessEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsEntityListener(event: Events::postPersist, entity: User::class)]
final class XmuEmailController extends AbstractController
{
    private const VERIFIED = 'xmu_verified_registration';
    private const DRAFT = 'xmu_registration_draft';
    private const RESEND = 'xmu_email_resend';
    private const CHANGE_AUTH = 'xmu_change_email_auth';
    private const DEFAULT_EMAIL_DOMAIN = 'stu.xmu.edu.cn';

    public function __construct(
        private readonly Connection $db,
        private readonly XmuEmailCodes $codes,
        private readonly XmuMail $mail,
        private readonly RequestStack $requests,
        private readonly Security $security,
        private readonly EventDispatcherInterface $events,
        #[Autowire(param: 'min_password_length')] private readonly int $minimum,
    ) {}

    private static function readEmail(InputBag $form): string
    {
        $email = trim($form->getString('email'));
        // 旧表单和直接粘贴的完整地址优先，避免无脚本时再拼接默认域名。
        if (str_contains($email, '@') || !$form->has('email_domain')) {
            return $email;
        }
        $domain = trim($form->getString('email_domain'));
        return $email . '@' . (str_starts_with($domain, '@') ? substr($domain, 1) : $domain);
    }

    private static function emailFields(string $email): array
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, self::DEFAULT_EMAIL_DOMAIN);
        return [
            'email' => mb_substr($email, 0, 254),
            'emailLocal' => mb_substr($local, 0, 254),
            'emailDomain' => mb_substr($domain, 0, 254),
        ];
    }

    private static function validEmail(string $email): bool
    {
        return substr_count($email, '@') === 1 && XmuEmailAccounts::valid($email);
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
        $verified = $this->verifiedRegistration($request);
        if ($user === null && ($verified['until'] ?? 0) > $now && self::validEmail($verified['email'])) {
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
        $session = $request->getSession();
        $draft = $session->get(self::DRAFT);
        if ($draft && ($draft['until'] <= time() || $request->query->has('change'))) {
            $session->remove(self::DRAFT);
            $draft = null;
        }
        $verified = $this->verifiedRegistration($request);
        if ($verified && !$request->query->has('change')
            && !$request->request->has('mail_action')) {
            if (!self::validEmail($verified['email'])) {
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
                // 兼容更新前已打开的注册表单。新表单只提交 college。
                if ($route === 'xmu_register' && $request->request->has('college_other')
                    && $request->request->getString('college') === '其他') {
                    $request->request->set('college', $request->request->getString('college_other'));
                }
            }
            if ($draft) {
                $session->remove(self::DRAFT);
                if ($request->isMethod('GET') && strcasecmp($draft['email'], $verified['email']) === 0) {
                    $request->attributes->set(self::DRAFT, $draft['values']);
                }
            }
            $request->attributes->set('xmu_verified_email', $verified['email']);
            return;
        }
        // 资料表单与验证码表单的令牌不同。验证过期时先回到 GET，刷新也不会重发含密码的请求。
        $form = $request->request;
        if (!$verified && $route === 'xmu_register' && $request->isMethod('POST') && !$form->has('mail_action')
            && $this->isCsrfTokenValid('register_solo', $form->getString('_token'))) {
            $session->remove(self::VERIFIED);
            $session->set(self::DRAFT, [
                'until' => time() + 600,
                'email' => mb_substr(trim($form->getString('email')), 0, 254),
                'values' => [
                    'username' => mb_substr($form->getString('username'), 0, 32),
                    'grade' => mb_substr($form->getString('grade'), 0, 4),
                    'college' => mb_substr($form->getString('college'), 0, 100),
                ],
            ]);
            $event->setController(fn() => $this->redirectToRoute('register', [], Response::HTTP_SEE_OTHER));
            return;
        }
        $event->setController(fn() => $this->form($request, false));
    }

    // 此时个人资料的写入仍可能回滚，只记录本次请求实际创建的账号。
    public function postPersist(User $user): void
    {
        $request = $this->requests->getMainRequest();
        if ($request && $request === $this->requests->getCurrentRequest() && $request->isMethod('POST')
            && $request->attributes->get('_route') === 'xmu_register'
            && $request->attributes->has('xmu_verified_email')
            && $user->getEmail() === $request->attributes->get('xmu_verified_email')
            && $user->getUsername() === trim($request->request->getString('username'))
            && $user->getRoleList() === ['team'] && $user->getEnabled() && $user->getTeam()?->getEnabled()) {
            $user->eraseCredentials();
            $request->attributes->set('xmu_registered_user', $user);
        }
    }

    // 注册事务成功返回后、Symfony 保存安全上下文前建立当前会话。
    #[AsEventListener(priority: 32)]
    public function registered(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        if ($event->isMainRequest() && $request->attributes->has('xmu_verified_email')
            && $response instanceof RedirectResponse && $response->getTargetUrl() === $this->generateUrl('login')) {
            $session = $request->getSession();
            $session->remove(self::VERIFIED);
            $user = $request->attributes->get('xmu_registered_user');
            if (!$user instanceof User || $response->getStatusCode() !== Response::HTTP_SEE_OTHER) {
                return;
            }

            $request->request->remove('keep_login');
            $this->security->login($user, 'form_login', 'main');
            // 编程式登录会触发 LoginSuccessEvent，还需通知原生登录记录监听器。
            $this->events->dispatch(new AuthenticationSuccessEvent($this->security->getToken()), AuthenticationEvents::AUTHENTICATION_SUCCESS);
            $flashes = $session->getFlashBag();
            $flashes->set('success', array_diff($flashes->peek('success'), ['注册成功，请登录。']));
            $event->setResponse($this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER));
        }
    }

    private function verifiedRegistration(Request $request): ?array
    {
        $session = $request->getSession();
        $verified = $session->get(self::VERIFIED);
        if (!$verified || $verified['until'] <= time()) {
            return null;
        }
        $binding = $this->codes->binding($verified['email']);
        if ($binding !== null && $binding !== ($verified['binding'] ?? null)) {
            $session->remove(self::VERIFIED);
            return null;
        }
        return $verified;
    }

    #[Route('/account/email', name: 'xmu_change_email', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function changeEmail(Request $request, UserPasswordHasherInterface $hasher): Response
    {
        $user = $this->getUser();
        $state = $request->attributes->get('xmu');
        if (!$user instanceof User || $this->isGranted('IS_IMPERSONATOR') || $user->getRoleList() !== ['team']
            || ($state['category'] ?? null) !== 'xmu-solo' || $state['userId'] !== $user->getUserid()
            || $state['teamId'] !== $user->getTeamId() || !$user->getEnabled() || !$user->getTeam()?->getEnabled()) {
            throw $this->createAccessDeniedException();
        }
        $token = 'xmu_change_email_' . $user->getUserid();
        $form = $request->request;
        $email = self::readEmail($form);
        $current = trim((string)$user->getEmail());
        $sent = false;
        $retryAfter = null;
        $error = null;
        $status = Response::HTTP_OK;
        if (!$this->mail->configured()) {
            $error = '邮件服务暂不可用，请联系管理员。';
            $status = Response::HTTP_SERVICE_UNAVAILABLE;
        } elseif ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($token, $form->getString('_token'))) {
                throw $this->createAccessDeniedException('页面已过期，请刷新后重试。');
            }
            $session = $request->getSession();
            // 重发只复用本次密码验证，换账号、会话、密码或邮箱后必须重新验证。
            $scope = hash('sha256', serialize([$user->getUserid(), $session->getId(), $user->getPassword(), $current, $email]));
            $auth = $session->get(self::CHANGE_AUTH);
            if (!$auth || $auth['scope'] !== $scope || $auth['until'] <= time()) {
                $auth = null;
            }
            $action = $form->getString('mail_action');
            try {
                if ($action === 'resend' && !$auth) {
                    throw new DomainException('请重新输入当前密码后发送验证码。');
                }
                if (!self::validEmail($email)) {
                    throw new DomainException('请填写有效的邮箱地址。');
                }
                if (strcasecmp($email, $current) === 0) {
                    throw new DomainException('新邮箱不能与当前邮箱相同。');
                }
                if ($current !== '' && strcasecmp($user->getUsername(), $current) === 0) {
                    throw new DomainException('原邮箱同时是登录名，请先联系管理员修改登录名。');
                }
                if ($action === 'send' || $action === 'resend') {
                    if ($action === 'resend') {
                        $sent = true;
                    } else {
                        $this->codes->limitPasswordChecks($user);
                        $password = $form->getString('current_password');
                        if ($password === '' || str_contains($password, "\0") || !$hasher->isPasswordValid($user, $password)) {
                            throw new DomainException('当前密码不正确。');
                        }
                        $auth = ['scope' => $scope, 'until' => time() + 600];
                    }
                    $this->codes->issueChange($user, $email, (string)$request->getClientIp(), $session->getId());
                    $auth['resendAt'] = time() + XmuEmailCodes::RESEND_DELAY;
                    $session->set(self::CHANGE_AUTH, $auth);
                    $sent = true;
                } elseif ($action === 'confirm') {
                    $sent = true;
                    $this->codes->change($user, $email, trim($form->getString('code')), $session->getId());
                    $session->remove(self::CHANGE_AUTH);
                    $session->remove(self::VERIFIED);
                    $this->addFlash('success', '邮箱已修改，可使用新邮箱登录或找回密码。');
                    return $this->redirectToRoute('xmu_change_email', [], Response::HTTP_SEE_OTHER);
                } else {
                    throw new DomainException('请重新填写邮箱。');
                }
            } catch (DomainException $e) {
                $error = $e->getMessage();
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            } catch (RetryableException) {
                $error = '请求繁忙，请稍后再试。';
                $status = Response::HTTP_SERVICE_UNAVAILABLE;
            }
            if ($sent && $auth) {
                $retryAfter = max(0, $auth['resendAt'] - time());
            }
        }
        return $this->render('xmu/security/change_email.html.twig', [
            'token' => $token, 'sent' => $sent, 'retryAfter' => $retryAfter, 'error' => $error,
            'current' => XmuEmailAccounts::valid($current) ? $current[0] . '***' . strrchr($current, '@') : '',
            ...self::emailFields($email),
        ], new Response(status: $status));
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
        $session = $request->getSession();
        $email = $reset ? trim($form->getString('email')) : self::readEmail($form);
        $error = null;
        $sent = false;
        $status = Response::HTTP_OK;
        if (!$reset && $request->isMethod('GET') && ($draft = $session->get(self::DRAFT))) {
            $email = $draft['email'];
            $error = '邮箱验证已过期，请重新获取验证码。10 分钟内验证原邮箱可恢复用户名、学院和入学年份。';
        }

        // 只显示本会话申请过的倒计时，避免透露其他人是否使用过这个邮箱。
        $recipient = hash('sha256', strtolower($email));
        $resend = array_filter($session->get(self::RESEND, []), static fn(int $until): bool => $until > time());

        if (!$this->mail->configured()) {
            $error = '邮件服务暂不可用，请联系管理员。';
            $status = Response::HTTP_SERVICE_UNAVAILABLE;
        } elseif ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($token, $form->getString('_token'))) {
                throw $this->createAccessDeniedException('页面已过期，请刷新后重试。');
            }
            try {
                if ($reset ? !XmuEmailAccounts::valid($email) : !self::validEmail($email)) {
                    throw new DomainException('请填写有效的邮箱地址。');
                }
                if ($form->getString('mail_action') === 'send') {
                    $this->codes->issue($purpose, $email, (string)$request->getClientIp());
                    $resend[$recipient] = time() + XmuEmailCodes::RESEND_DELAY;
                    $session->set(self::RESEND, $resend);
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
                    $binding = $this->codes->binding($email);
                    $this->codes->consume($purpose, $email, trim($form->getString('code')));
                    if ($this->db->fetchOne('SELECT 1 FROM `user` WHERE TRIM(email) = ?', [$email])) {
                        throw new DomainException('此邮箱已注册，请登录或找回密码。');
                    }
                    $request->getSession()->set(self::VERIFIED, [
                        'email' => $email, 'until' => time() + 1800, 'binding' => $binding,
                    ]);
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
            'reset' => $reset, 'sent' => $sent, 'error' => $error,
            'retryAfter' => max(0, ($resend[$recipient] ?? 0) - time()),
            'minimum' => $this->minimum, 'token' => $token,
            ...self::emailFields($email),
        ], new Response(status: $status));
    }
}
