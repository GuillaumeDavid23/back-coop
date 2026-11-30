<?php

namespace App\Site\CoopIATour\Controller;

use App\Site\CoopIATour\Service\FareCatalog;
use App\Site\CoopIATour\Service\ProgrammeCatalog;
use App\Site\CoopIATour\Service\SessionCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    /**
     * « S'inscrire à Paris » renvoie ici avec ?session=paris : la ville suit
     * alors les boutons « Choisir ce forfait » et arrive cochée dans le
     * questionnaire.
     */
    #[Route('/', name: 'home')]
    public function index(Request $request): Response
    {
        $session = (string) $request->query->get('session', '');

        return $this->render('sites/coop_ia_tour/home.html.twig', [
            'fares' => FareCatalog::all(),
            'sessions' => SessionCatalog::all(),
            'selectedSession' => null !== SessionCatalog::find($session) ? $session : null,
            'programme' => [
                'morning' => ProgrammeCatalog::morning(),
                'booster' => ProgrammeCatalog::booster(),
                'performer' => ProgrammeCatalog::performer(),
                'closing' => ProgrammeCatalog::closing(),
            ],
        ]);
    }
}
