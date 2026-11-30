<?php

namespace App\Controller\Web;

use App\Entity\Product;
use App\Entity\User;
use App\Repository\ProductRepository;
use App\Service\CartService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Public self-serve shop: memberships, drop-in credits, stock items, services and event tickets. Anyone can
 * browse it, but adding to the cart needs a login. Event tickets can also be added from the event
 * preview modal. add() below serves both: the modal calls it over AJAX, and this page's own forms
 * use a plain POST. Either way, a successful add takes the member straight to the cart.
 */
#[Route('/shop')]
class ShopController extends AbstractController
{
    #[Route('', name: 'app_shop')]
    public function index(ProductRepository $productRepository, CartService $cartService): Response
    {
        /** @var User|null $user */
        $user = $this->getUser();

        return $this->render('shop/index.html.twig', [
            'products'  => $productRepository->findActiveForShop(),
            'cartCount' => $user !== null ? count($cartService->getLines($user)) : 0,
        ]);
    }

    /**
     * Landing page for one item — what a product's QR code (on its admin edit page) points at. Shows
     * every variant in the item's group (products sharing its name), limited to what the shop itself
     * would list, so a size or colour that's gone inactive simply drops off. A printed QR code should
     * never dead-end, so if nothing in the group is on sale right now it still renders, with a note.
     */
    #[Route('/item/{id}', name: 'app_shop_item', requirements: ['id' => '\d+'])]
    public function item(Product $product, ProductRepository $productRepository, CartService $cartService): Response
    {
        /** @var User|null $user */
        $user = $this->getUser();

        $variants = array_values(array_filter(
            $productRepository->findActiveForShop(),
            fn (Product $candidate) => $candidate->getName() === $product->getName(),
        ));

        // The single product-page layout (one image, pick a variant, one buy form) assumes every
        // variant is bought the same way. If a group mixes product types or events, show tiles instead.
        $kinds = array_unique(array_map(
            fn (Product $v) => $v->getProductType() . '|' . ($v->getEventTicketProduct()?->getEvent()->getId() ?? ''),
            $variants,
        ));

        // The variant to start on: the one the link (or QR code) named, if it's still on sale.
        $selected = null;
        foreach ($variants as $v) {
            if ($v->getId() === $product->getId()) {
                $selected = $v;
            }
        }

        return $this->render('shop/item.html.twig', [
            'product'   => $product,
            'variants'  => $variants,
            'selected'  => $selected ?? ($variants[0] ?? null),
            'singleBuy' => count($kinds) <= 1,
            'cartCount' => $user !== null ? count($cartService->getLines($user)) : 0,
        ]);
    }

    #[Route('/add', name: 'app_shop_add', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function add(Request $request, CartService $cartService): Response
    {
        if (!$this->isCsrfTokenValid('shop_add', $request->request->get('_csrf_token'))) {
            return $this->addFailure($request, 'Access denied.', 403);
        }

        /** @var User $user */
        $user = $this->getUser();

        $productId         = (int) $request->request->get('productId', 0);
        $beneficiaryRaw     = trim($request->request->get('beneficiaryId', ''));
        $beneficiaryId      = $beneficiaryRaw !== '' ? (int) $beneficiaryRaw : null;
        $occurrenceDateRaw  = trim($request->request->get('occurrenceDate', '')) ?: null;
        $qty                = max(1, (int) $request->request->get('qty', 1));

        try {
            $cartService->addLine($user, $productId, $beneficiaryId, $occurrenceDateRaw, $qty);
        } catch (\InvalidArgumentException $e) {
            return $this->addFailure($request, $e->getMessage(), 422);
        }

        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'success'     => true,
                'cartCount'   => count($cartService->getLines($user)),
                'redirectUrl' => $this->generateUrl('app_cart'),
            ]);
        }

        $this->addFlash('success', 'Added to your cart.');
        return $this->redirectToRoute('app_cart');
    }

    private function addFailure(Request $request, string $message, int $status): Response
    {
        if ($request->isXmlHttpRequest()) {
            return new JsonResponse(['error' => $message], $status);
        }

        $this->addFlash('error', $message);
        return $this->redirectToRoute('app_shop');
    }
}
