<?php

namespace App\Controller\Web;

use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HomeController extends AbstractController
{
    /**
     * Route sponsors not shown in the homepage's partners & sponsors logos: Anturio is already there
     * as a hard-coded partner, and the rest are left off by choice.
     */
    private const EXCLUDED_SPONSORS = ['anturio', 'bluegreen'];

    #[Route('/', name: 'app_home')]
    public function index(UserRepository $userRepository): Response
    {
        $sponsors = array_diff_key(
            ClimbingRoutesController::sponsorsWithRoutes(),
            array_flip(self::EXCLUDED_SPONSORS),
        );

        return $this->render('home/index.html.twig', [
            'supporterCount' => 350,
            'sponsors'       => array_values($sponsors),
        ]);
    }
}
