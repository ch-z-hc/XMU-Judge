<?php declare(strict_types=1);

namespace App\Controller;

use App\Service\{XmuContestFormat, XmuSrkVpService};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/public/vp', name: 'xmu_vp_')]
final class XmuSrkVpController extends AbstractController
{
    public function __construct(private readonly XmuSrkVpService $vp) {}

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $response = $this->render('xmu/vp_index.html.twig', [
            'contests' => $this->vp->catalog(),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/{slug<[a-z0-9_-]+>}', name: 'show', methods: ['GET'])]
    public function show(Request $request, string $slug): Response
    {
        $item = $this->vp->contest($slug);
        if (!$item) {
            throw $this->createNotFoundException('未找到该区域赛。');
        }
        $requestedFormat = $request->query->getString('format');
        $format = $requestedFormat !== ''
            ? XmuContestFormat::normalize($requestedFormat)
            : $item['nativeFormat'];

        $response = $this->render('xmu/vp_board.html.twig', [
            'item' => $item,
            'format' => $format,
            'referenceReveal' => $this->vp->referenceReveal(),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
