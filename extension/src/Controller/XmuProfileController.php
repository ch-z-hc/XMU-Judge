<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\{XmuContestRegistration, XmuPersonalData, XmuTeamImage};
use DomainException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\{Connection, ParameterType};
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_TEAM')]
final class XmuProfileController extends AbstractController
{
    #[Route('/team/profile/personal', name: 'xmu_personal', methods: ['POST'])]
    public function savePersonal(Request $request, Connection $db): Response
    {
        $state = $request->attributes->get('xmu');
        if (($state['category'] ?? null) !== 'xmu-solo' || !$this->isCsrfTokenValid('xmu_person_' . $state['userId'],
            $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $uid = $state['userId'];
        try {
            $data = XmuPersonalData::read($request->request);
            $previousName = $db->transactional(static function (Connection $db) use ($uid, $state, $data): string|false {
                // 首次保存还没有资料行可锁，先锁账号。学号冲突时不能覆盖另一人的资料。
                $db->fetchOne('SELECT userid FROM `user` WHERE userid = ? FOR UPDATE', [$uid]);
                $person = $db->fetchAssociative(
                    'SELECT full_name, student_number FROM xmu_person WHERE userid = ? FOR UPDATE', [$uid]
                );
                if (!$person) {
                    $db->insert('xmu_person', ['userid' => $uid] + $data);
                    return false;
                }
                if (($person['student_number'] ?? '') !== '' && $person['student_number'] !== $data['student_number']
                    && (new XmuContestRegistration($db))->running($state['teamId'])) {
                    throw new DomainException('比赛或虚拟参赛进行中，暂不能修改学号。');
                }
                $db->update('xmu_person', $data, ['userid' => $uid]);
                return $person['full_name'];
            });
        } catch (DomainException $e) {
            return self::plainError($e->getMessage());
        } catch (UniqueConstraintViolationException) {
            return self::plainError('该学号已绑定，请核对后重试或联系管理员。');
        }
        $update = ['completed' => $previousName === false];
        if ($request->isXmlHttpRequest() && $previousName !== $data['full_name']) {
            // 姓名变更可能改变赛季奖项归属，仅更新奖项区域。
            $update['awards'] = $this->renderView('xmu/partials/profile_body.html.twig', [
                'state' => $state, 'personal' => $data, 'awardsOnly' => true,
            ]);
        }
        return $this->saved($request, '个人资料已保存。', $update);
    }

    private static function plainError(string $message): Response
    {
        return new Response($message, Response::HTTP_UNPROCESSABLE_ENTITY, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function saved(Request $request, string $message, array $update): Response
    {
        if ($request->isXmlHttpRequest()) {
            // 只在原表单提示结果，避免下次访问无关页面时重复显示。
            return new JsonResponse(['message' => $message] + $update, headers: ['Cache-Control' => 'private, no-store']);
        }
        $this->addFlash('success', $message);
        return $this->redirectToRoute('xmu_profile', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/team/profile', name: 'xmu_profile', methods: ['GET', 'POST'])]
    public function profile(Request $request, Connection $db): Response
    {
        $user = $this->getUser();
        $team = $user instanceof User ? $user->getTeam() : null;
        $state = $request->attributes->get('xmu');
        if (!$team || !$state || $state['teamId'] !== $team->getTeamid()) {
            throw $this->createAccessDeniedException();
        }
        $id = $team->getTeamid();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('xmu_image_' . $id, $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $remove = $request->request->get('remove') === '1';
            if ($remove) {
                $db->delete('xmu_team_image', ['teamid' => $id]);
            } else {
                $upload = $request->files->get('image');
                if (!$upload instanceof UploadedFile) {
                    return self::plainError('请先选择图片。');
                }
                try {
                    $png = XmuTeamImage::thumbnail($upload);
                } catch (InvalidArgumentException $e) {
                    return self::plainError($e->getMessage());
                }
                $db->executeStatement(
                    'INSERT INTO xmu_team_image (teamid, thumbnail) VALUES (?, ?) ON DUPLICATE KEY UPDATE thumbnail = VALUES(thumbnail)',
                    [$id, $png], [ParameterType::INTEGER, ParameterType::BINARY]
                );
            }
            return $this->saved($request, $remove ? '已恢复默认榜单图片。' : '榜单图片已保存。', [
                'image' => $remove ? null : 'data:image/png;base64,' . base64_encode($png),
            ]);
        }

        $personal = $state['category'] === 'xmu-solo' ? $db->fetchAssociative(
            'SELECT student_number, grade, college, full_name, gender FROM xmu_person WHERE userid = ?', [$state['userId']]
        ) : null;
        $studentNumberLocked = $personal && ($personal['student_number'] ?? '') !== ''
            && (bool)(new XmuContestRegistration($db))->running($id);
        $view = $request->isXmlHttpRequest() ? 'xmu/profile_modal.html.twig' : 'xmu/profile.html.twig';
        return $this->render($view, [
            'team' => $team, 'state' => $state, 'personal' => $personal, 'genders' => XmuPersonalData::GENDERS,
            'studentNumberLocked' => $studentNumberLocked,
            'canEditImage' => true,
            'maxImageBytes' => XmuTeamImage::MAX_BYTES,
        ])->setPrivate()->setCache(['no_store' => true]);
    }
}
