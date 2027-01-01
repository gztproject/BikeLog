<?php

namespace App\Controller\Waiting;

use App\Controller\PumpStop\PumpStopController;
use App\Entity\Refueling\Refueling;
use App\Form\Refueling\EurosType;
use App\PumpStop\PumpStops;
use App\Refueling\WaitingList;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What the app still needs from the rider, in one place.
 */
final class WaitingController extends AbstractController
{
    private const ID = '{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}';

    public function __construct(private readonly WaitingList $waiting)
    {
    }

    #[Route('/dashboard/waiting', methods: ['GET'], name: 'waiting_index')]
    public function index(): Response
    {
        return $this->page();
    }

    /**
     * Enters the euros of a refuelling that was paid in another currency, and of
     * those that were paid together with it.
     */
    #[Route('/dashboard/refueling/'.self::ID.'/euros', methods: ['POST'], name: 'refueling_euros')]
    public function euros(Request $request, Refueling $refueling, EntityManagerInterface $entityManager, PumpStops $pumpStops): Response
    {
        if ($refueling->getBike()->getOwner() != $this->getUser()) {
            throw $this->createAccessDeniedException('Refuellings can only be changed by the owners of the vehicles.');
        }
        if ($refueling->isPaidInEuros()) {
            return $this->redirectToRoute('waiting_index');
        }

        $form = $this->eurosForm($refueling, null);
        $form->handleRequest($request);
        if (! $form->isSubmitted() || ! $form->isValid()) {
            return $this->page($refueling, $form->createView());
        }

        $euros = (float) $form->get('euros')->getData();
        $stop = $pumpStops->behind($refueling);
        if ($stop === null) {
            $refueling->enterEuros($euros, $this->getUser());
            $entityManager->flush();
        } else {
            $pumpStops->enterEuros($stop, $euros, $this->getUser());
        }
        $this->addFlash('success', 'flash.refueling.eurosSaved');

        return $this->redirectToRoute(array_sum($this->waiting->count($this->getUser())) > 0 ? 'waiting_index' : 'dashboard_index');
    }

    /**
     * @param Refueling|null $rejected the one whose form came back, with what was typed into it
     */
    private function page(?Refueling $rejected = null, ?FormView $rejectedForm = null): Response
    {
        $withoutEuros = [];
        foreach ($this->waiting->withoutEurosOf($this->getUser()) as $one) {
            $withoutEuros[] = $one + ['form' => $one['refuelings'][0] === $rejected ? $rejectedForm : $this->eurosForm($one['refuelings'][0], $one['suggestion'])->createView()];
        }

        return $this->render('dashboard/waiting/index.html.twig', [
            'stops' => $this->waiting->stopsOf($this->getUser()),
            'withoutEuros' => $withoutEuros,
            'token' => PumpStopController::TOKEN,
        ]);
    }

    private function eurosForm(Refueling $refueling, ?float $suggestion): FormInterface
    {
        return $this->container->get('form.factory')->createNamed('euros_'.str_replace('-', '', (string) $refueling->getId()), EurosType::class, ['euros' => $suggestion], [
            'action' => $this->generateUrl('refueling_euros', ['id' => $refueling->getId()]),
        ]);
    }
}
