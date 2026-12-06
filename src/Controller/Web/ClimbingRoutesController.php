<?php

namespace App\Controller\Web;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * MOCKUP — public list of the routes currently set at the wall, used to show prospective
 * route sponsors what a branded route looks like. Data is hard-coded below and will be replaced
 * by the route management system. The sponsors are real businesses; the route data is sample data.
 */
class ClimbingRoutesController extends AbstractController
{
    // Ordered easiest → hardest; the index is the sort rank used by the "grade" sort.
    private const BOULDER_GRADES = ['VB', 'V0', 'V1', 'V2', 'V3', 'V4', 'V5', 'V6', 'V7', 'V8'];
    private const ROPED_GRADES   = ['4', '5', '5+', '6a', '6a+', '6b', '6b+', '6c', '6c+', '7a', '7a+', '7b'];


    private const SPONSORS = [
        'harvst' => [
            'name'    => 'Harvst',
            'logo'    => '/images/routes-mock/harvst.png',
            'url'     => 'https://harvst.io',
            'tagline' => 'Grow more',
            'colour'  => '#3a3a3a',
            'about'   => 'Harvst helps growing businesses do more of what they do best, with software that takes care of the busywork.',
        ],
        'craftcourses' => [
            'name'    => 'CraftCourses.com',
            'logo'    => '/images/routes-mock/craft-courses.png',
            'url'     => 'https://www.craftcourses.com',
            'tagline' => 'Art & craft workshops with 1000s of UK makers',
            'colour'  => '#be3455',
            'about'   => 'CraftCourses.com lists art and craft workshops run by thousands of independent makers across the UK, from pottery and printmaking to knitting and woodwork.',
        ],
        'adventurebeyond' => [
            'name'    => 'Adventure Beyond',
            'logo'    => '/images/routes-mock/adventure-beyond.png',
            'url'     => 'https://adventurebeyond.co.uk',
            'tagline' => 'Family-run outdoor adventures in Cardigan Bay since 1997',
            'colour'  => '#0a4fa3',
            'about'   => 'A family-run outdoor activity centre in Cardigan, running adventures on the coast and rivers of Cardigan Bay since 1997.',
        ],
        'baytoremember' => [
            'name'    => 'A Bay to Remember',
            'logo'    => '/images/routes-mock/bay-to-remember.png',
            'url'     => 'https://www.baytoremember.co.uk',
            'tagline' => 'Dolphin watching trips in Cardigan Bay',
            'colour'  => '#e5572b',
            'about'   => 'Boat trips from Cardigan Bay to watch dolphins and other wildlife along the Ceredigion coast.',
        ],
        'pobldda' => [
            'name'    => 'Pobl Dda',
            'logo'    => '/images/routes-mock/pobl-dda.png',
            'url'     => 'https://www.pobl-dda.com',
            'tagline' => 'Hot desks & coworking in Cardigan, West Wales',
            'colour'  => '#b9533c',
            'about'   => 'A collective of creative and self-employed folk based around a coworking space on Cardigan high street, with hot desks for anyone who wants good company while they work.',
        ],
        'madebybill' => [
            'name'     => 'Made by Bill',
            'logo'     => '/images/routes-mock/made-by-bill.png',
            'logoDark' => true, // their logo is white-on-transparent; the templates darken it for our white cards
            'url'      => 'https://www.bybill.co.uk',
            'tagline'  => 'A design and make studio in Wales',
            'colour'   => '#6b4a2f',
            'about'    => 'Made by Bill makes small runs of its own objects and furniture, and takes on private commissions, kitchens and interiors for homes and businesses. Everything is handmade in their workshop in Wales using local native timbers.',
        ],
        'baramenyn' => [
            'name'    => 'Bara Menyn',
            'logo'    => '/images/routes-mock/bara-menyn.png',
            'url'     => 'https://www.baramenynbakehouse.co.uk',
            'tagline' => 'Bakehouse & mill on Chancery Lane, Aberteifi',
            'colour'  => '#c4497a',
            'about'   => 'Bara Menyn bakes burnished sourdough loaves, focaccia, pizza by the slice and their famous almond croissant at 6B Chancery Lane in Cardigan, using flour stone-milled in-house from local landrace wheats.',
        ],
        'elsalsa' => [
            'name'    => 'El Salsa',
            'logo'    => '/images/routes-mock/el-salsa.png', // their white logo, recoloured orange for our white cards
            'url'     => 'https://elsalsa.co.uk',
            'tagline' => 'Mexican kitchen & bar, Cardigan',
            'colour'  => '#c8471a',
            'about'   => 'El Salsa is a Mexican kitchen and bar in Cardigan, serving food from the kitchen and drinks from the bar. In their own words: “Come on down, we can’t wait to feed you!”',
        ],
        'cardished' => [
            'name'    => 'CardiShed',
            'logo'    => '/images/routes-mock/cardished.png',
            'url'     => 'https://cardished.cymru',
            'tagline' => 'Building community through creativity',
            'colour'  => '#c41e2a',
            'about'   => 'CardiShed is a volunteer-run charity in Cardigan with a carpentry machine shop and a greenwood workshop open to anyone over 18. It is an inclusive, non-judgmental place where everyone is made to feel welcome, with open workshops, wood carving and green woodwork through the week.',
        ],
        'cardibuildingsupplies' => [
            'name'     => 'Cardi Building Supplies',
            'logo'     => '/images/routes-mock/cardi-building-supplies.png',
            'url'      => 'https://www.cardibuildingsupplies.com',
            'tagline'  => 'Your local independent builders merchant',
            'colour'   => '#1f3a5f',
            'about'    => 'Cardigan’s local builders merchant for trade professionals and DIY customers, set up in 2003 at Llangoedmor. They offer expert advice, an approved Dulux paint mixing centre and free local delivery across Ceredigion, Pembrokeshire and Carmarthenshire.',
        ],
        'bluegreen' => [
            'name'    => 'BlueGreenCymru',
            'logo'    => '/images/routes-mock/bluegreen-cymru.png',
            'url'     => 'https://www.bluegreencymru.com',
            'tagline' => 'Health & wellbeing workshops in West Wales',
            'colour'  => '#2e8540',
            'about'   => 'BlueGreenCymru CIC works alongside local communities to support mental health and wellbeing through accessible spaces in nature, meaningful connections, tailored workshops and community food growing, at Glan-Teifi Woods overlooking St Dogmaels and the Danyrhelyg Community Garden in Newcastle Emlyn.',
        ],
        'howies' => [
            'name'    => 'howies',
            'logo'    => '/images/routes-mock/howies.png',
            'url'     => 'https://howies.co.uk',
            'tagline' => 'Active clothing from West Wales since 1995',
            'colour'  => '#4a4a4a',
            'about'   => 'howies is an independent active clothing company based in West Wales, owned and run by its employees. Since 1995 they have made high quality, lower impact clothing for the outdoors, running and cycling, using GOTS certified organic cotton and merino wool.',
        ],
        'frog' => [
            'name'    => 'frog architects',
            'logo'    => null, // no logo file on their site; the templates fall back to the name
            'url'     => 'https://frogarchitects.co.uk',
            'tagline' => 'Architects studio based in West Wales',
            'colour'  => '#3d7a3a',
            'about'   => 'Frog is an RIBA Chartered Practice based in West Wales, founded by Laura Knight and Phil Reeves. They specialise in new build, conservation and planning at all stages and scales, working closely with clients to deliver buildings that serve their needs while striving for sustainable outcomes.',
        ],
        'brwsh' => [
            'name'    => 'BRWSH',
            'logo'    => '/images/routes-mock/brwsh.png',
            'url'     => 'https://www.brwsh.co.uk',
            'tagline' => 'Trade trusted. Customer approved.',
            'colour'  => '#b5651d',
            'about'   => 'A family-run decorating supply store in Cardigan, founded in 2018 by Matthew and Claire Morgan. Pop in for free colour and wallpaper consultations, paint mixing and colour matching, with brands from Tikkurila and Johnstone’s to Sanderson and Morris & Co.',
        ],
        'hawen' => [
            'name'    => 'Hawen Heating',
            'logo'    => '/images/routes-mock/hawen-heating.png',
            'url'     => 'https://www.hawenheating.co.uk',
            'tagline' => 'Plumbing, heating & renewables',
            'colour'  => '#55730a',
            'about'   => 'A truly local business providing plumbing, heating and renewable energy solutions across Ceredigion, Pembrokeshire and Carmarthenshire, with over 15 years of experience and 24/7 emergency callouts.',
        ],
        'bvrees' => [
            'name'    => 'B V Rees',
            'logo'    => '/images/routes-mock/bv-rees.png',
            'url'     => 'https://www.bvrees.com',
            'tagline' => 'New & used cars and vans in West Wales',
            'colour'  => '#2b2b2b',
            'about'   => 'A family-run garage at Abbey Garage, St Dogmaels, founded in 1948 and selling and servicing Fiat vehicles since 1970. Today they sell new Fiat, KGM and Leapmotor vehicles alongside used cars and vans, with servicing, MOTs, a bodyshop and vehicle recovery.',
        ],
        'wenyn' => [
            'name'    => 'Wenyn',
            'logo'    => '/images/routes-mock/wenyn.png',
            'url'     => 'https://www.wenyn.co.uk',
            'tagline' => 'Natural beeswax candles, handpoured in West Wales',
            'colour'  => '#8a5a12',
            'about'   => 'Danny makes 100% local beeswax candles with cotton wicks, handpoured in West Wales. The wax comes from a local beekeeper who keeps 12 hives on Wenyn’s own land, and the candles contain nothing but beeswax and a cotton wick.',
        ],
        'bikebikebike' => [
            'name'    => 'bikebikebike.bike',
            'logo'    => '/images/routes-mock/bikebikebike.png',
            'url'     => 'https://bikebikebike.bike',
            'tagline' => 'Bikes & e-bikes: retail, repairs and rentals in Cardigan',
            'colour'  => '#e3262b',
            'about'   => 'An independent bike shop on Pendre in Cardigan town centre, open since 1997. They sell e-bikes and traditional bikes, run a workshop for repairs, servicing and wheel building, and hire out bikes for exploring West Wales.',
        ],
        'aberteififarmvets' => [
            'name'    => 'Aberteifi Farm Vets',
            'logo'    => '/images/routes-mock/aberteifi-farm-vets.png',
            'url'     => 'https://aberteififarmvets.co.uk',
            'tagline' => 'Independent farm animal vets in Cardigan',
            'colour'  => '#0d5a4b',
            'about'   => 'A new, independent farm vet practice in Cardigan, led by Kate Burnby, offering farm animal care, hoofcare, consultancy and training to the local farming community. The practice is owned by the people who work in it, and clients can join a membership club to share in its success.',
        ],
        'anturio' => [
            'name'    => 'Anturio',
            'logo'    => '/images/routes-mock/anturio.png',
            'url'     => 'https://www.anturio.wales',
            'tagline' => 'Guided adventure journeys in West Wales',
            'colour'  => '#1a1a1a',
            'about'   => 'Anturio, Welsh for “to adventure”, runs bespoke guided journeys along the coast and countryside of West Wales, mixing climbing and abseiling, coasteering, paddling, walking and wild camping. Each journey is tailored to you, with the final details kept a mystery until you get there. The team is led by IFMGA mountain guide Mark Thomas.',
        ],
        'chrisjones' => [
            'name'    => 'Chris Jones Construction',
            'logo'    => '/images/routes-mock/chris-jones-construction.png',
            'url'     => 'https://chrisjonesconstruction.co.uk',
            'tagline' => 'Quality construction services across West Wales',
            'colour'  => '#2b2b2b',
            'about'   => 'Based in Aberporth, Chris Jones Construction covers everything from new builds, extensions and roofing to carpentry, landscaping and bathrooms. No job is too big or too small.',
        ],
        'seaweave' => [
            'name'    => 'Seaweave',
            'logo'    => '/images/routes-mock/seaweave.svg',
            'url'     => 'https://www.seaweave.co.uk',
            'tagline' => 'Sustainable seating from West Wales',
            'colour'  => '#56868f',
            'about'   => 'Handcrafted chairs, stools and benches made from recycled marine plastic and coppiced chestnut. The weave is spun from reclaimed fishing nets, traced back to the beach they came from, and every seat is shaped, joined and hand woven in a small workshop in Cardigan.',
        ],
        'rhysharries' => [
            'name'    => 'Rhys Harries Fitness Coaching',
            'logo'    => '/images/routes-mock/rhys-harries.png',
            'url'     => 'https://www.facebook.com/rhysharriesfitnesscoaching', // no website; Facebook page only
            'tagline' => 'Fitness coaching & sports massage',
            'colour'  => '#c4232f',
            'about'   => 'Rhys Harries offers fitness coaching and sports massage.',
        ],
        '3dbuilders' => [
            'name'    => '3D Builders',
            'logo'    => '/images/routes-mock/3d-builders.png', // their logo is on solid black, kept as a black tile
            'url'     => 'https://www.facebook.com/profile.php?id=100054617671556', // no website; Facebook page only
            'tagline' => 'Building and construction',
            'colour'  => '#d96a00',
            'about'   => '3D Builders is a building firm.',
        ],
        'pkwindows' => [
            'name'    => 'PK Windows (Wales)',
            'logo'    => '/images/routes-mock/pk-windows.png',
            'url'     => 'https://pkwindowswalesltd.co.uk',
            'tagline' => 'Windows, doors, conservatories & roofline',
            'colour'  => '#8e2f9c',
            'about'   => 'Based on Pentood Industrial Estate in Cardigan and working across Ceredigion, Pembrokeshire and Carmarthenshire, PK Windows fits double-glazed uPVC windows, entrance and patio doors, conservatories and porches, carports and canopies, plus fascias, soffits and guttering.',
        ],
        'inthewelshwind' => [
            'name'    => 'In the Welsh Wind',
            'logo'    => '/images/routes-mock/in-the-welsh-wind.png',
            'url'     => 'https://inthewelshwind.co.uk',
            'tagline' => 'Maverick distillers on the west Wales coast',
            'colour'  => '#1f1f1f',
            'about'   => 'A small-batch distillery in a former pub, the Gogerddan Arms at Tan-y-groes, five miles north of Cardigan. They make Welsh whisky, gin, vodka and rum, including a 100% grain to glass single malt, and run gin tastings, gin making and distillery tours.',
        ],
        'faithinnature' => [
            'name'    => 'Faith In Nature',
            'logo'    => '/images/routes-mock/faith-in-nature.svg', // their header wordmark (inline SVG on their site), filled black
            'url'     => 'https://www.faithinnature.co.uk',
            'tagline' => 'Walking the walk since 1974',
            'colour'  => '#1f1f1f',
            'about'   => 'Faith In Nature makes natural origin products for skin, hair and home, from shampoo and body wash to washing up liquid and refills. Family run and independent, born in Scotland and made in Manchester, they are vegan, cruelty free and a B Corp, and were the first company in the world to put Nature on the board.',
        ],
        'mjmullins' => [
            'name'    => 'MJ Mullins Electrical & Renewables',
            'logo'    => '/images/routes-mock/mj-mullins-electrical.png', // their logo's white lettering recoloured near-black for our white cards
            'url'     => 'https://www.mjmullinselectrical.com',
            'tagline' => 'Renewable energy installers based in Cardigan',
            'colour'  => '#c97a00',
            'about'   => 'Founded in Cardigan in 2019 by Michael Mullins, MJ Mullins installs solar panels, EV chargers and battery storage for homes and businesses across Wales, alongside domestic and commercial electrical work, fault finding and repairs. They are RECC, MCS and NICEIC accredited, and Tesla and FOXESS approved.',
        ],
        'stephenparkes' => [
            'name'    => 'Stephen Parkes Groundworks & Fencing',
            'logo'    => '/images/routes-mock/stephen-parkes.png',
            'url'     => 'https://stephenparkes.wales',
            'tagline' => 'Groundworks & fencing contractor in West Wales',
            'colour'  => '#d4141b',
            'about'   => 'A family agricultural and groundworks contractor in Pembrokeshire, established in 1974 by Graham and Angela Parkes and now run by their son Stephen. They cover groundworks, site clearance, driveways and farm tracks, hedge and tree management, wood chipping and agricultural fencing across Pembrokeshire, Ceredigion and Carmarthenshire.',
        ],
        'lofi' => [
            'name'    => 'LOFI',
            'logo'    => '/images/routes-mock/lofi.png',
            'url'     => 'https://www.lofi.com',
            'tagline' => 'An evolution in outdoor cooking',
            'colour'  => '#2b2b2b',
            'about'   => 'LOFI is a small outdoor equipment design and manufacturing company based in Cardigan, making gas-free cooking kit like the LOFI Stove to simplify life outdoors and respect the environment. Designed and made in West Wales.',
        ],
        'yrhenprintworks' => [
            'name'    => 'Yr Hen Printworks',
            'logo'    => '/images/routes-mock/yr-hen-printworks.png',
            'url'     => 'https://www.yrhenprintworks.co.uk',
            'tagline' => 'Drink, dine, unwind in Cardigan',
            'colour'  => '#2b2b2b',
            'about'   => 'A bar and restaurant in Cardigan’s historic Old Hope Chapel, opened in 2021 and awarded a MICHELIN Bib Gourmand every year from 2023 to 2026. The menu is built around small plates, using ingredients from small producers across Ceredigion and Pembrokeshire.',
        ],
        'cardigankitchens' => [
            'name'    => 'Cardigan Kitchens and Tiles',
            'logo'    => null, // no logo on their site; the templates fall back to the name
            'url'     => 'https://cardigankitchens.co.uk',
            'tagline' => 'Kitchens and tiles, designed and fitted in Cardigan',
            'colour'  => '#2b2b2b',
            'about'   => 'A family-run kitchen and tile business based in Cardigan, with over twenty-five years of experience designing and installing kitchens. Whether the job is big or small, their experienced team works with each customer to get the perfect result.',
        ],
    ];

    /**
     * Sponsors whose routes are hidden from the routes list, the sponsor strip and their own pages
     * (which 404) — unless the URL has ?show=hidden, which shows everything.
     */
    private const HIDDEN_SPONSORS = [
        'wenyn', 'chrisjones', 'elsalsa', 'adventurebeyond', 'brwsh', 'cardibuildingsupplies',
        'baytoremember', 'bvrees', 'madebybill', 'frog', 'cardished', 'hawen',
        'faithinnature', 'yrhenprintworks',
    ];

    #[Route('/routes', name: 'app_climbing_routes')]
    public function index(Request $request): Response
    {
        $showHidden = self::showHidden($request);
        $boulderList = self::visible(self::boulders(), $showHidden);
        $ropedList   = self::visible(self::roped(), $showHidden);

        $boulders = $this->prepare($boulderList, self::BOULDER_GRADES);
        $roped    = $this->prepare($ropedList, self::ROPED_GRADES);

        return $this->render('climbing_routes/index.html.twig', [
            'boulders' => $boulders,
            'roped'    => $roped,
            'sponsors' => array_values(self::sponsorsWithRoutes($showHidden)),
            'showHidden' => $showHidden,
        ]);
    }

    #[Route('/routes/{slug}', name: 'app_climbing_route_show', requirements: ['slug' => '[a-z0-9-]+'])]
    public function show(string $slug, Request $request): Response
    {
        $showHidden = self::showHidden($request);
        $all = [
            'problem' => $this->prepare(self::visible(self::boulders(), $showHidden), self::BOULDER_GRADES),
            'route'   => $this->prepare(self::visible(self::roped(), $showHidden), self::ROPED_GRADES),
        ];

        foreach ($all as $kind => $routes) {
            foreach ($routes as $route) {
                if ($route['slug'] === $slug) {
                    return $this->render('climbing_routes/show.html.twig', [
                        'route' => $route,
                        'kind'  => $kind,
                                    'showHidden' => $showHidden,
                    ]);
                }
            }
        }

        throw $this->createNotFoundException();
    }

    /**
     * One entry per sponsor that has a route on show (all of them with {showHidden}), keyed by
     * sponsor key, in route order, each linking to their first route. Used for the routes page's
     * logo strip and the homepage's partners & sponsors logos.
     *
     * @return array<string, array{sponsor: array, slug: string}>
     */
    public static function sponsorsWithRoutes(bool $showHidden = false): array
    {
        $sponsors = [];
        foreach ([...self::visible(self::boulders(), $showHidden), ...self::visible(self::roped(), $showHidden)] as $route) {
            $key = $route['sponsor'] ?? null;
            if ($key !== null && !isset($sponsors[$key])) {
                $sponsors[$key] = ['sponsor' => self::SPONSORS[$key], 'slug' => $route['slug']];
            }
        }

        return $sponsors;
    }

    private static function showHidden(Request $request): bool
    {
        return $request->query->get('show') === 'hidden';
    }

    /** Drops routes sponsored by a HIDDEN_SPONSORS sponsor, unless {showHidden}. */
    private static function visible(array $routes, bool $showHidden): array
    {
        if ($showHidden) {
            return $routes;
        }

        return array_values(array_filter(
            $routes,
            fn (array $route) => !in_array($route['sponsor'] ?? null, self::HIDDEN_SPONSORS, true),
        ));
    }

    /**
     * Attaches grade rank and sponsor details, then orders by popularity (the default sort),
     * keeping sponsored routes pinned at the top — the template's sort keeps them there too.
     */
    private function prepare(array $routes, array $grades): array
    {
        foreach ($routes as &$route) {
            $route['gradeRank'] = array_search($route['grade'], $grades, true);
            $route['sponsor']   = isset($route['sponsor']) ? self::SPONSORS[$route['sponsor']] : null;
            $route['pinned']    = $route['sponsor'] !== null;
        }
        unset($route);

        usort($routes, fn (array $a, array $b) => [$b['pinned'], $b['ascents']] <=> [$a['pinned'], $a['ascents']]);

        return $routes;
    }

    private static function boulders(): array
    {
        return [
            ['slug' => 'coasteer-clear', 'grade' => 'V3', 'colour' => 'Blue',   'hex' => '#2f6fd6', 'wall' => 'Zone 1 – Cave',  'setter' => 'Rhys', 'setOn' => '2026-10-02', 'ascents' => 142, 'rating' => 4.6, 'name' => 'Coasteer Clear', 'sponsor' => 'adventurebeyond',
                'description' => 'A sit start under the lip of the cave, then a run of big, positive holds out to the edge. Keep your feet on through the roof and the top-out is a jug fest.'],
            ['slug' => 'dolphin-dyno', 'grade' => 'V5', 'colour' => 'Black',  'hex' => '#141414', 'wall' => 'Zone 2 – Overhang', 'setter' => 'Rhys', 'setOn' => '2026-09-25', 'ascents' => 64,  'rating' => 4.8, 'name' => 'Dolphin Dyno', 'sponsor' => 'baytoremember',
                'description' => 'Two moves to set up, then one committing leap to the finishing jug. Hard to stick, but most people find it pure fun to try.'],
            ['slug' => 'hot-desk', 'grade' => 'V1', 'colour' => 'Orange', 'hex' => '#ef8a2b', 'wall' => 'Zone 1 – Slab', 'setter' => 'Owain', 'setOn' => '2026-11-06', 'ascents' => 58, 'rating' => 4.3, 'name' => 'Hot Desk', 'sponsor' => 'pobldda',
                'description' => 'A sociable warm-up with plenty of room for company. Big friendly holds lead to a balancy step-through near the top, where a quick chat with your feet keeps things moving.'],
            ['slug' => 'shed-load', 'grade' => 'V3', 'colour' => 'Red', 'hex' => '#d6402f', 'wall' => 'Zone 2 – Arête', 'setter' => 'Cat', 'setOn' => '2026-11-10', 'ascents' => 41, 'rating' => 4.5, 'name' => 'Shed Load', 'sponsor' => 'cardished',
                'description' => 'Hand-crafted on the arête with plenty of chunky, woody holds. Each move is simple on its own, but it takes a bit of patience and good technique to put the whole thing together.'],
            ['slug' => 'breathing-space', 'grade' => 'V2', 'colour' => 'Green', 'hex' => '#3c9a5f', 'wall' => 'Zone 1 – Slab', 'setter' => 'Cat', 'setOn' => '2026-11-10', 'ascents' => 52, 'rating' => 4.4, 'name' => 'Breathing Space', 'sponsor' => 'bluegreen',
                'description' => 'A calm, flowing slab with no need to rush. Slow down, breathe between moves and let your feet do the work, and it all falls into place.'],
            ['slug' => 'leap-frog', 'grade' => 'V4', 'colour' => 'Purple', 'hex' => '#7a4cc2', 'wall' => 'Zone 2 – Overhang', 'setter' => 'Rhys', 'setOn' => '2026-11-10', 'ascents' => 44, 'rating' => 4.6, 'name' => 'Leap Frog', 'sponsor' => 'frog',
                'description' => 'Well designed and built to a plan: a crouched start, a coiled-up foot move, then a big jump across the overhang to a generous finishing hold.'],
            ['slug' => 'first-coat', 'grade' => 'VB', 'colour' => 'White', 'hex' => '#ffffff', 'wall' => 'Zone 1 – Slab', 'setter' => 'Owain', 'setOn' => '2026-11-10', 'ascents' => 96, 'rating' => 4.1, 'name' => 'First Coat', 'sponsor' => 'brwsh',
                'description' => 'The perfect first layer for new climbers. Big holds, a gentle angle and a smooth finish, and you will want to go back for a second coat.'],
            ['slug' => 'honeycomb', 'grade' => 'V3', 'colour' => 'Yellow', 'hex' => '#ecbe49', 'wall' => 'Zone 2 – Arête', 'setter' => 'Cat', 'setOn' => '2026-11-11', 'ascents' => 39, 'rating' => 4.5, 'name' => 'Honeycomb', 'sponsor' => 'wenyn',
                'description' => 'A sweet little problem built from a cluster of hexagonal holds up the arête. Slow and steady wins here: work the cells one at a time and keep a light touch.'],
            ['slug' => 'active-travel', 'grade' => 'V2', 'colour' => 'Red', 'hex' => '#d6402f', 'wall' => 'Zone 1 – Cave', 'setter' => 'Owain', 'setOn' => '2026-11-12', 'ascents' => 27, 'rating' => 4.4, 'name' => 'Active Travel', 'sponsor' => 'bikebikebike',
                'description' => 'A flowing line of linked moves out of the cave. Each one sets up the next, so find your rhythm, keep the momentum going and the whole thing runs like a well-oiled chain.'],
            ['slug' => 'common-ground', 'grade' => 'V1', 'colour' => 'Green', 'hex' => '#3c9a5f', 'wall' => 'Zone 2 – Slab', 'setter' => 'Cat', 'setOn' => '2026-11-12', 'ascents' => 31, 'rating' => 4.3, 'name' => 'Common Ground', 'sponsor' => 'aberteififarmvets',
                'description' => 'A friendly, down-to-earth slab where everyone can find their footing. Solid holds and steady moves make it a problem to share, so climb it together and swap beta at the bottom.'],
            ['slug' => 'green-fingers', 'grade' => 'V2', 'colour' => 'Teal',   'hex' => '#1e9c96', 'wall' => 'Zone 2 – Slab', 'setter' => 'Cat',  'setOn' => '2026-10-09', 'ascents' => 134, 'rating' => 4.0, 'name' => 'Green Fingers', 'sponsor' => 'harvst',
                'description' => 'A delicate slab of small crimps and smears. Trust your feet, keep your weight over them and the route grows on you.'],
            ['slug' => 'deep-tissue', 'grade' => 'V4', 'colour' => 'Red', 'hex' => '#d6402f', 'wall' => 'Zone 2 – Overhang', 'setter' => 'Owain', 'setOn' => '2026-11-17', 'ascents' => 12, 'rating' => 4.6, 'name' => 'Deep Tissue', 'sponsor' => 'rhysharries',
                'description' => 'A core-heavy workout on the overhang: body tension to hold the swing, a long lock-off and a strong pull to the top. Warm up properly first, and stretch it out afterwards.'],
            ['slug' => 'double-glazed', 'grade' => 'V2', 'colour' => 'Purple', 'hex' => '#7a4cc2', 'wall' => 'Zone 1 – Slab', 'setter' => 'Cat', 'setOn' => '2026-11-17', 'ascents' => 19, 'rating' => 4.3, 'name' => 'Double Glazed', 'sponsor' => 'pkwindows',
                'description' => 'A smooth, glassy slab with pairs of matching holds all the way up. Keep your feet flat, your weight still and your movement clean, and you will see the way through.'],
            ['slug' => 'walking-the-walk', 'grade' => 'V1', 'colour' => 'Pink', 'hex' => '#e463a6', 'wall' => 'Zone 1 – Slab', 'setter' => 'Cat', 'setOn' => '2026-11-18', 'ascents' => 21, 'rating' => 4.4, 'name' => 'Walking the Walk', 'sponsor' => 'faithinnature',
                'description' => 'A gentle, natural line that rewards honest footwork. No tricks and nothing artificial: just step up, trust your feet and keep walking the walk all the way to the top.'],
            ['slug' => 'dig-deep', 'grade' => 'V5', 'colour' => 'Red', 'hex' => '#d6402f', 'wall' => 'Zone 1 – Cave', 'setter' => 'Rhys', 'setOn' => '2026-11-18', 'ascents' => 11, 'rating' => 4.7, 'name' => 'Dig Deep', 'sponsor' => 'stephenparkes',
                'description' => 'A hard-graft problem out of the back of the cave. Solid foundations low down, then a powerful dig through the roof where you will need to dig deep and keep grinding to break new ground at the top.'],
            ['slug' => 'hot-off-the-press', 'grade' => 'V2', 'colour' => 'Blue', 'hex' => '#2f6fd6', 'wall' => 'Zone 2 – Slab', 'setter' => 'Owain', 'setOn' => '2026-11-19', 'ascents' => 13, 'rating' => 4.5, 'name' => 'Hot off the Press', 'sponsor' => 'yrhenprintworks',
                'description' => 'Freshly set and served in small plates: a handful of short, tasty sequences that each need pressing just right. Savour every move, and it all comes together into one satisfying finish.'],
        ];
    }

    private static function roped(): array
    {
        return [
            ['slug' => 'dovetail', 'grade' => '6a+', 'colour' => 'Green', 'hex' => '#3c9a5f', 'wall' => 'Line 2', 'style' => 'Top rope', 'setter' => 'Cat', 'setOn' => '2026-11-06', 'ascents' => 47, 'rating' => 4.5, 'name' => 'Dovetail', 'sponsor' => 'madebybill',
                'description' => 'Interlocking moves that only fit together one way. Opposing side-pulls and a neat foot swap near the middle make a beautifully crafted line, so take your time and measure twice.'],
            ['slug' => 'extra-picante', 'grade' => '6c', 'colour' => 'Red', 'hex' => '#d6402f', 'wall' => 'Line 5', 'style' => 'Lead', 'setter' => 'Rhys', 'setOn' => '2026-11-06', 'ascents' => 29, 'rating' => 4.7, 'name' => 'Extra Picante', 'sponsor' => 'elsalsa',
                'description' => 'Starts mild and builds the heat clip by clip. A pumpy steep section near the top will have your forearms burning, so shake out, breathe, and save something for the finish.'],
            ['slug' => 'foundations', 'grade' => '6a', 'colour' => 'Grey', 'hex' => '#8a8a8a', 'wall' => 'Line 1', 'style' => 'Auto-belay', 'setter' => 'Owain', 'setOn' => '2026-11-10', 'ascents' => 66, 'rating' => 4.2, 'name' => 'Foundations', 'sponsor' => 'cardibuildingsupplies',
                'description' => 'Solid, blocky holds stacked like brickwork make this a great route to build your technique on. Get the basics right low down and the top goes up in no time.'],
            ['slug' => 'howiescape', 'grade' => '6c+', 'colour' => 'Black', 'hex' => '#141414', 'wall' => 'Line 5', 'style' => 'Lead', 'setter' => 'Rhys', 'setOn' => '2026-11-10', 'ascents' => 22, 'rating' => 4.8, 'name' => 'howiescape', 'sponsor' => 'howies',
                'description' => 'Long, steep and built for endurance. It will test your stamina all the way to the chain, so pace yourself, clip efficiently and make your escape at the top.'],
            ['slug' => 'heat-pump', 'grade' => '6b', 'colour' => 'Blue', 'hex' => '#2f6fd6', 'wall' => 'Line 3', 'style' => 'Top rope', 'setter' => 'Cat', 'setOn' => '2026-11-10', 'ascents' => 61, 'rating' => 4.3, 'name' => 'Heat Pump', 'sponsor' => 'hawen',
                'description' => 'Steady and efficient climbing that slowly builds the pump in your forearms. Find the rests, shake out and keep the energy flowing to the top.'],
            ['slug' => 'full-service', 'grade' => '6a+', 'colour' => 'Orange', 'hex' => '#ef8a2b', 'wall' => 'Line 2', 'style' => 'Top rope', 'setter' => 'Owain', 'setOn' => '2026-11-10', 'ascents' => 58, 'rating' => 4.3, 'name' => 'Full Service', 'sponsor' => 'bvrees',
                'description' => 'A reliable all-rounder that checks every part of your climbing: a bit of balance, a bit of power and a tricky gear change halfway up. Well maintained and running smoothly since it was set.'],
            ['slug' => 'load-bearing', 'grade' => '6b+', 'colour' => 'Red', 'hex' => '#d6402f', 'wall' => 'Line 4', 'style' => 'Top rope', 'setter' => 'Rhys', 'setOn' => '2026-11-11', 'ascents' => 31, 'rating' => 4.4, 'name' => 'Load Bearing', 'sponsor' => 'chrisjones',
                'description' => 'Solidly built from the ground up, with big structural holds and a strong, steep finish. Get your footwork level, trust the build and keep adding to it as you go.'],
            ['slug' => 'ocean-fibre', 'grade' => '6a+', 'colour' => 'Teal', 'hex' => '#1e9c96', 'wall' => 'Line 3', 'style' => 'Top rope', 'setter' => 'Cat', 'setOn' => '2026-11-11', 'ascents' => 34, 'rating' => 4.5, 'name' => 'Ocean Fibre', 'sponsor' => 'seaweave',
                'description' => 'A flowing line that weaves left and right through a tangle of blue and teal holds. Read the twists, keep your feet tidy and it all pulls together into one smooth, sustained pitch.'],
            ['slug' => 'sams-route', 'grade' => '6a', 'colour' => 'Pink', 'hex' => '#e463a6', 'wall' => 'Line 3', 'style' => 'Top rope', 'setter' => 'Cat', 'setOn' => '2026-11-14', 'ascents' => 74, 'rating' => 4.2, 'name' => 'Sam’s Route', 'sponsor' => 'craftcourses',
                'description' => 'The next step up once you’ve found your feet on the ropes. Holds get smaller and further apart, so trust your footwork and keep your arms straight to stay fresh, and a steady, thoughtful climb gets you to the top.'],
            ['slug' => 'into-the-unknown', 'grade' => '6c', 'colour' => 'Black', 'hex' => '#141414', 'wall' => 'Line 4', 'style' => 'Lead', 'setter' => 'Rhys', 'setOn' => '2026-11-13', 'ascents' => 18, 'rating' => 4.7, 'name' => 'Into the Unknown', 'sponsor' => 'anturio',
                'description' => 'An adventurous lead where the next hold is never quite where you expect it. Read the wall as you go, stay calm between clips and enjoy the journey to the top.'],
            ['slug' => 'saw-fingers', 'grade' => '6a', 'colour' => 'Orange', 'hex' => '#ef8a2b', 'wall' => 'Line 1', 'style' => 'Top rope', 'setter' => 'Owain', 'setOn' => '2026-11-17', 'ascents' => 15, 'rating' => 4.4, 'name' => 'Saw Fingers', 'sponsor' => '3dbuilders',
                'description' => 'A run of sharp-edged crimps up a blocky, square-cut wall. Measure each reach, cut a clean line between the edges and your fingertips will know all about it by the top.'],
            ['slug' => 'crooked-paths', 'grade' => '6b', 'colour' => 'White', 'hex' => '#ffffff', 'wall' => 'Line 3', 'style' => 'Top rope', 'setter' => 'Rhys', 'setOn' => '2026-11-17', 'ascents' => 14, 'rating' => 4.5, 'name' => 'Crooked Paths', 'sponsor' => 'inthewelshwind',
                'description' => 'A wandering line that zigzags up the wall like a path over the hills. Never take the obvious way: follow the holds where they lead, enjoy the detours and savour the view from the top.'],
            ['slug' => 'live-wire', 'grade' => '6b+', 'colour' => 'Yellow', 'hex' => '#ecbe49', 'wall' => 'Line 4', 'style' => 'Lead', 'setter' => 'Owain', 'setOn' => '2026-11-18', 'ascents' => 17, 'rating' => 4.6, 'name' => 'Live Wire', 'sponsor' => 'mjmullins',
                'description' => 'An electric line full of energy: quick, dynamic moves between small holds with no time to switch off. Stay charged through the crux, keep the current flowing and clip the chain before you run out of power.'],
            ['slug' => 'will-it-burn', 'grade' => '6b+', 'colour' => 'Yellow', 'hex' => '#ecbe49', 'wall' => 'Line 4', 'style' => 'Top rope', 'setter' => 'Rhys', 'setOn' => '2026-11-10', 'ascents' => 34, 'rating' => 4.6, 'name' => 'Will It Burn?', 'sponsor' => 'lofi',
                'description' => 'No single hard move, just a long, sustained climb that slowly turns up the heat. Keep things simple, climb efficiently and you will have enough fuel left for the top.'],
            ['slug' => 'grout-expectations', 'grade' => '5+', 'colour' => 'Green', 'hex' => '#3c9a5f', 'wall' => 'Line 5', 'style' => 'Top rope', 'setter' => 'Owain', 'setOn' => '2026-11-29', 'ascents' => 6, 'rating' => 4.4, 'name' => 'Grout Expectations', 'sponsor' => 'cardigankitchens',
                'description' => 'Neat rows of holds stacked up the wall like fresh tiles. Keep everything lined up, your hips close to the wall and your feet placed precisely, and it all fits together into a tidy, satisfying climb.'],
        ];
    }
}
