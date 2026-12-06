<?php

namespace App\Controller\Web;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The URL / QR code printed on flyers and posters. It used to be a Crowdfunder landing page; now
 * the campaign's over it just sends people to the homepage. It stays a temporary (302) redirect so
 * printed flyers can be pointed somewhere else again later.
 */
class FlyerController extends AbstractController
{
    #[Route('/flyer', name: 'app_flyer')]
    public function index(): Response
    {
        return $this->redirectToRoute('app_home');
    }
}
