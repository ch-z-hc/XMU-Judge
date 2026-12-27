<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{JudgeTask, Judging, SubmissionSource};
use App\Service\{DOMJudgeService, RejudgingService, XmuContestCheck, XmuContestDraft};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_JURY')]
final class XmuJuryToolsController extends AbstractController
{
    // 原生切换器会返回来源页，比赛列表的行内入口要直接进入所选比赛的榜单。
    #[Route('/jury/contests/{contestId<\d+>}/scoreboard', name: 'jury_xmu_contest_scoreboard', methods: ['GET'])]
    public function scoreboard(int $contestId, DOMJudgeService $dj): Response
    {
        if (!isset($dj->getCurrentContests()[$contestId])) {
            throw $this->createNotFoundException('该场比赛已不在可选范围内。');
        }

        $response = $this->redirectToRoute('jury_scoreboard');
        return $dj->setCookie('domjudge_cid', (string)$contestId, response: $response);
    }

    #[Route('/jury/tools', name: 'jury_xmu_tools', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('xmu/jury/tools.html.twig');
    }

    /** 原生的重判本题按当前活动比赛筛选。这里仅处理指定草稿内已过期的题包验题提交。 */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/jury/contests/{cid<\d+>}/problems/{pid<\d+>}/verify', name: 'jury_xmu_draft_rejudge', methods: ['POST'])]
    public function rejudgeDraft(Request $request, int $cid, int $pid, EntityManagerInterface $em,
                                 XmuContestDraft $drafts, XmuContestCheck $check,
                                 RejudgingService $service, DOMJudgeService $dj): Response
    {
        $db = $em->getConnection();
        $count = $db->transactional(function () use ($request, $cid, $pid, $em, $db, $drafts, $check, $service, $dj) {
            $draft = $drafts->requireEditable($cid);
            if (!$drafts->includes($cid, $pid)) {
                throw new ConflictHttpException('题目已移出该场比赛。');
            }
            $db->fetchOne('SELECT probid FROM problem WHERE probid = ? FOR UPDATE', [$pid]);
            $db->fetchFirstColumn(
                'SELECT s.submitid FROM submission s JOIN judging j ON j.submitid = s.submitid AND j.cid = s.cid AND j.valid = 1
                  WHERE s.cid = ? AND s.probid = ? AND s.source = ? AND s.expected_results IS NOT NULL
                    AND s.valid = 1 FOR UPDATE', [$cid, $pid, SubmissionSource::PROBLEM_IMPORT->value]
            );
            $row = array_column($check->inspect($draft)['rows'], null, 'pid')[$pid];
            $ids = $row['rejudgeIds'];
            if (!$ids || $row['repair'] || $row['pending']) {
                throw new ConflictHttpException('本题状态已变化，请返回比赛设置重新检查。');
            }
            if (!$this->isCsrfTokenValid("xmu-rejudge-$cid-$pid-" . implode('-', $ids), $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('验题记录已变化或令牌无效。请刷新后重新确认。');
            }

            $judgings = $em->getRepository(Judging::class)->findBy(['judgingid' => $ids]);
            if (count($judgings) !== count($ids)) {
                throw new ConflictHttpException('待重判的验题记录已变化，请刷新后重试。');
            }
            $skipped = [];
            $job = $service->createRejudging("草稿比赛 #$cid 题目 #$pid 验题", JudgeTask::PRIORITY_DEFAULT,
                $judgings, true, 1, 0, null, $skipped);
            if (!$job || $skipped) {
                throw new ConflictHttpException('部分记录已在重判或不允许评测，请刷新后核对。');
            }
            $dj->auditlog('rejudging', $job->getRejudgingid(), 'create', "草稿验题 #$pid", cid: $cid);
            return count($judgings);
        });
        $this->addFlash('success', "本场题目 #$pid 的 $count 份验题提交已加入重判队列。");
        return $this->redirectToRoute('xmu_manage_edit', ['id' => $cid, '_fragment' => 'problem-' . $pid]);
    }
}
