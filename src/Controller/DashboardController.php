<?php

namespace App\Controller;

use App\Due\DueList;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class DashboardController extends AbstractController
{
    /** How many items that are not due yet the home page shows. */
    private const COMING_UP = 5;

    /** How many items that need attention are in sight before the rest is folded away. */
    private const IN_SIGHT = 6;

    #[Route('/dashboard', methods: ['GET'], name: 'dashboard_index')]
    public function index(DueList $dueList): Response
    {
        $items = $dueList->forOwner($this->getUser());
        $attention = $dueList->needingAttention($items);
        [$inSight, $folded] = $dueList->inSight($attention, self::IN_SIGHT);

        return $this->render('dashboard/index.html.twig', [
            'attention' => $inSight,
            'attentionFolded' => $folded,
            'attentionCount' => count($attention),
            'comingUp' => $dueList->comingUp($items, self::COMING_UP),
            'followedCount' => count($items),
            'today' => new DateTimeImmutable('today'),
        ]);
    }
}
