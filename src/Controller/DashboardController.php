<?php

namespace App\Controller;

use App\Due\DueList;
use App\Log\LatestEntries;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class DashboardController extends AbstractController
{
    /** How many of the latest entries the home page lists. */
    private const ENTRIES = 5;

    #[Route('/dashboard', methods: ['GET'], name: 'dashboard_index')]
    public function index(DueList $dueList, LatestEntries $latestEntries): Response
    {
        return $this->render('dashboard/index.html.twig', [
            'vehicles' => $dueList->byVehicle($this->getUser()),
            'entries' => $latestEntries->of($this->getUser(), self::ENTRIES),
            'today' => new DateTimeImmutable('today'),
        ]);
    }
}
