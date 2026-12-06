<?php

namespace App\Controller\Web;

use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HomeController extends AbstractController
{
    /** Route sponsors already shown as partners on the homepage (hard-coded there), so not repeated. */
    private const PARTNER_SPONSORS = ['anturio', 'cardibuildingsupplies', 'adventurebeyond', 'baytoremember'];

    #[Route('/', name: 'app_home')]
    public function index(UserRepository $userRepository): Response
    {
        $sponsors = array_diff_key(
            ClimbingRoutesController::sponsorsWithRoutes(),
            array_flip(self::PARTNER_SPONSORS),
        );

        return $this->render('home/index.html.twig', [
            'supporterCount' => 350,
            'sponsors'       => array_values($sponsors),
        ]);
    }
}
