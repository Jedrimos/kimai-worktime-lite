<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Controller;

use App\Controller\AbstractController;
use KimaiPlugin\WorkTimeLiteBundle\Service\Settings;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Elektro-Rechner fürs Handy (läuft komplett im Browser).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CalcController extends AbstractController
{
    #[Route(path: '/calc', name: 'wtl_calc', methods: ['GET'])]
    public function index(Settings $settings): Response
    {
        if (!$settings->bool('site_calc', true)) {
            throw $this->createNotFoundException('Funktion ist ausgeschaltet');
        }

        return $this->render('@WorkTimeLite/calc.html.twig', ['verlegeart' => $settings->string('verlegeart', 'C'), 'useKnowledge' => $settings->bool('site_knowledge', true)]);
    }
}
