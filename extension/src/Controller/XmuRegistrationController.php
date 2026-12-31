<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Role, Team, TeamAffiliation, TeamCategory, User};
use App\Service\{XmuEmailAccounts, XmuPersonalData, XmuTeams};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\{RetryableException, UniqueConstraintViolationException};
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\{InputBag, Request, Response};
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class XmuRegistrationController extends AbstractController
{
    private const FULL_NAME_PATTERN = '\p{Unified_Ideograph}+';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly XmuTeams $teams,
        private readonly UserPasswordHasherInterface $hasher,
        #[Autowire(param: 'min_password_length')]
        private readonly int $minimumPasswordLength,
    ) {}

    private function individual(Request $request): ?int
    {
        $state = $request->attributes->get('xmu');
        $user = $this->getUser();
        return ($state['category'] ?? null) === 'xmu-solo' && $user instanceof User && $user->getRoleList() === ['team']
            ? $state['userId'] : null;
    }

    #[Route('/register', name: 'xmu_register', methods: ['GET', 'POST'])]
    #[Route('/register/team', name: 'xmu_register_team', methods: ['GET', 'POST'])]
    public function register(Request $request): Response
    {
        $team = $request->attributes->get('_route') === 'xmu_register_team';
        $captain = $this->individual($request);
        if (!$team && $this->getUser()) {
            return $this->redirectToRoute($captain ? 'xmu_teams' : 'xmu_home');
        }
        $category = $this->em->getRepository(TeamCategory::class)->findOneBy([
            'externalid' => $team ? 'xmu-team' : 'xmu-solo', 'allow_self_registration' => true, 'visible' => true,
        ]);
        if (!$category) {
            throw $this->createAccessDeniedException('该组别暂未开放注册。');
        }
        if ($team && !$this->getUser()) {
            return $this->redirectToRoute('login', $request->isMethod('GET') ? ['team' => 1] : []);
        }
        $token = $team ? 'register_team_' . $captain : 'register_solo';
        $values = [];
        $error = null;
        if ($request->isMethod('POST')) {
            $form = $request->request;
            if (($team && !$captain) || !$this->isCsrfTokenValid($token, $form->get('_token'))) {
                throw $this->createAccessDeniedException('请刷新注册页后再试。');
            }
            foreach (['username', 'email', 'student_number', 'full_name', 'college', 'grade', 'gender',
                      'team_name', 'member1', 'member2'] as $key) {
                $values[$key] = mb_substr(trim($form->getString($key)), 0, 255);
            }
            try {
                $this->create($form, $category, $captain);
                if ($team) {
                    $this->addFlash('success', '队伍已创建。请用队伍账号参加团队赛。');
                    return $this->redirectToRoute('xmu_teams', [], Response::HTTP_SEE_OTHER);
                }
                $this->addFlash('success', '注册成功，请登录。');
                return $this->redirectToRoute('login', [], Response::HTTP_SEE_OTHER);
            } catch (DomainException $e) {
                $error = $e->getMessage();
            } catch (UniqueConstraintViolationException) {
                $error = '用户名或学号已使用，请核对后重试。';
            } catch (RetryableException) {
                $error = '其他用户正在注册，请稍后重试。';
            }
        }

        return $this->render('xmu/register.html.twig', [
            'team' => $team, 'captain' => $captain, 'token' => $token, 'values' => $values, 'error' => $error,
            'genders' => XmuPersonalData::GENDERS, 'minimum' => $this->minimumPasswordLength,
            'fullNamePattern' => self::FULL_NAME_PATTERN,
        ], new Response(status: $error ? 422 : 200));
    }

    private function create(InputBag $form, TeamCategory $category, ?int $captain): void
    {
        $username = trim($form->getString('username'));
        if (!preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{2,31}$/D', $username)) {
            throw new DomainException('用户名需为 3 至 32 位，以字母、数字或下划线开头，可包含点和短横线。');
        }
        $password = $form->getString('password');
        if (mb_strlen($password) < $this->minimumPasswordLength || strlen($password) > 72 ||
            !preg_match('/\S/u', $password) || str_contains($password, "\0")) {
            throw new DomainException("密码至少需要 {$this->minimumPasswordLength} 个字符，最长 72 字节，不能全为空格。");
        }
        if ($password !== $form->getString('confirm_password')) {
            throw new DomainException('两次输入的密码不一致。');
        }
        $name = $username;
        $email = $personal = null;
        if ($captain !== null) {
            if ($this->hasher->isPasswordValid($this->getUser(), $password)) {
                throw new DomainException('队伍密码不能与队长的个人密码相同。');
            }
            $name = trim($form->getString('team_name'));
            if (mb_strlen($name) > 64 || !preg_match('/[^\p{Z}\s]/u', $name) || preg_match('/[\p{Cc}\p{Cf}]/u', $name)) {
                throw new DomainException('请填写有效队名，最多 64 个字符。');
            }
        } else {
            $email = trim($form->getString('email'));
            if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new DomainException('请填写有效的邮箱地址。');
            }
            $personal = XmuPersonalData::read($form);
            if (!preg_match('/^' . self::FULL_NAME_PATTERN . '$/uD', $personal['full_name'])) {
                throw new DomainException('姓名只能包含汉字。');
            }
        }

        $em = $this->em;
        $role = $em->getRepository(Role::class)->findOneBy(['dj_role' => 'team']);
        if (!$role) {
            throw new DomainException('参赛组别尚未配置，请联系管理员。');
        }
        $participant = (new Team())->setName($name)->setCategory($category)
            ->setExternalid(Uuid::uuid4()->toString())
            ->setAffiliation($em->getRepository(TeamAffiliation::class)->findOneBy(['externalid' => 'xmu']));
        // 与后台创建选手共用密码散列、参赛组别和单账号限制。表单不能指定角色或现有队伍。
        $user = (new User())->setExternalid(Uuid::uuid4()->toString())->setUsername($username)
            ->setName($name)->setEmail($email)->setTeam($participant)->addUserRole($role)->setPlainPassword($password);

        $em->getConnection()->transactional(function (Connection $db) use (
            $em, $user, $participant, $category, $personal, $captain, $form
        ): void {
            // 同组注册串行检查显示名和邮箱。用户名与学号另有数据库唯一索引。
            if (!$db->fetchOne('SELECT 1 FROM team_category WHERE categoryid = ? AND allow_self_registration = 1 FOR UPDATE',
                [$category->getCategoryid()])) {
                throw new DomainException('该组别已停止注册。');
            }
            if ($db->fetchOne('SELECT 1 FROM `user` WHERE username = ?', [$user->getUsername()])) {
                throw new DomainException('用户名已使用，请换一个。');
            }
            if ($db->fetchOne('SELECT 1 FROM team WHERE categoryid = ? AND COALESCE(display_name, name) = ?',
                [$category->getCategoryid(), $participant->getName()])) {
                throw new DomainException($captain ? '队名已使用，请换一个。' : '用户名已使用，请换一个。');
            }
            if ($personal && XmuEmailAccounts::inUse($db, $user->getEmail())) {
                throw new DomainException('邮箱已使用，请核对后重试。');
            }
            $em->persist($participant);
            $em->persist($user);
            $em->flush();
            if ($personal) {
                $db->insert('xmu_person', ['userid' => $user->getUserid()] + $personal);
                return;
            }
            $id = $participant->getTeamid();
            $db->insert('xmu_roster', ['teamid' => $id, 'seat' => 1, 'userid' => $captain]);
            foreach (['member1', 'member2'] as $key) {
                if (trim($form->getString($key)) !== '') {
                    $this->teams->invite($id, $captain, $form->getString($key));
                }
            }
        });
    }

    #[Route('/team/teams', name: 'xmu_teams', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_TEAM')]
    public function teams(Request $request): Response
    {
        $uid = $this->individual($request);
        if (!$uid) {
            throw $this->createAccessDeniedException('请使用个人账号管理队伍。');
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('xmu_teams_' . $uid, $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $this->addFlash('success', $this->teams->update($uid, $request->request));
            } catch (DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            } catch (RetryableException|UniqueConstraintViolationException) {
                $this->addFlash('warning', '名单已变更，请刷新后再试。');
            }
            return $this->redirectToRoute('xmu_teams', [], Response::HTTP_SEE_OTHER);
        }
        return $this->render('xmu/teams.html.twig', $this->teams->overview($uid) + ['uid' => $uid]);
    }
}
