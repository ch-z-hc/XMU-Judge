<?php declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class XmuHomeController extends AbstractController
{
    #[Route('/guide', name: 'xmu_guide', defaults: ['_xmu_public' => true], methods: ['GET'])]
    public function guide(): Response
    {
        return $this->render('xmu/guide.html.twig');
    }
}
