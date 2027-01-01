<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\ContestProblem;
use App\Service\{DOMJudgeService, XmuPractice};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/public/practice/{cid<\d+>}')]
final class XmuArchiveProblemController extends AbstractController
{
    public function __construct(
        private readonly XmuPractice $practice,
        private readonly DOMJudgeService $dj,
    ) {}

    private function problem(int $cid, string $label): ContestProblem
    {
        return XmuPractice::byLabel($this->practice->problems($this->practice->contest($cid)), $label);
    }

    #[Route('/problem/{label}/samples.zip', name: 'xmu_after_samples', methods: ['GET'])]
    public function sampleZip(int $cid, string $label): StreamedResponse
    {
        $cp = $this->problem($cid, $label);
        if ($cp->getProblem()->isInteractiveProblem() || !isset($this->practice->samples($cp->getContest())[$cp->getProbid()])) {
            throw $this->createNotFoundException();
        }
        return $this->dj->getSamplesZipStreamedResponse($cp);
    }

    #[Route('/problem/{label}/attachment/{attachmentId<\d+>}', name: 'xmu_after_attachment', methods: ['GET'])]
    public function attachment(int $cid, string $label, int $attachmentId): StreamedResponse
    {
        // 原生方法同时匹配比赛、题目和附件 ID，找不到对应附件时返回 404。
        return $this->dj->getAttachmentStreamedResponse($this->problem($cid, $label), $attachmentId);
    }

    #[Route('/problemset', name: 'xmu_after_problemset', methods: ['GET'])]
    public function problemset(int $cid): StreamedResponse
    {
        $contest = $this->practice->contest($cid);
        if (!$contest->getContestProblemsetType() || !$contest->getContestProblemsetContent()) {
            throw $this->createNotFoundException();
        }
        return $contest->getContestProblemsetStreamedResponse();
    }
}
