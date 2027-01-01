<?php

namespace App\Controller\PumpStop;

use App\Entity\PumpStop\PumpStop;
use App\Entity\PumpStop\PumpStopCommand;
use App\PumpStop\Outcome;
use App\PumpStop\Problem;
use App\PumpStop\PumpStopJson;
use App\PumpStop\PumpStops;
use App\Repository\PumpStop\PumpStopRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Takes what was entered at a pump, from the form itself or from the phone
 * that kept it until there was a connection (public/outbox.js).
 */
final class PumpStopController extends AbstractController
{
    private const ALL = '/dashboard/pump-stops';
    private const ONE = self::ALL.'/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}';

    /** The name of the token that protects giving up on a stop. */
    public const TOKEN = 'pump-stop';

    /**
     * Another site can only make a browser send JSON here when this one
     * allows it, which it does not. So there is no token, which would be too
     * old by the time a phone has a connection again.
     */
    #[Route(self::ALL, methods: ['POST'], name: 'pump_stop_send')]
    public function send(Request $request, PumpStops $pumpStops, TranslatorInterface $translator): JsonResponse
    {
        if ($request->getContentTypeFormat() !== 'json') {
            return new JsonResponse(['state' => 'unreadable'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }
        $user = $this->getUser();
        $sent = json_decode($request->getContent(), true);
        if (! is_array($sent) || ! is_array($sent['stop'] ?? null)) {
            return new JsonResponse(['state' => 'unreadable'], Response::HTTP_BAD_REQUEST);
        }
        // Somebody else signed in on the phone since. It keeps what it has for the one who entered it.
        if (($sent['user'] ?? null) !== (string) $user->getId()) {
            return new JsonResponse(['state' => 'somebodyElse'], Response::HTTP_CONFLICT);
        }

        $isFromForm = ($sent['keep'] ?? true) === false;
        try {
            $stop = PumpStopJson::read($sent['stop'], $user);
            if (($sent['corrects'] ?? false) === true) {
                return $this->correct($stop, $pumpStops, $translator);
            }
            $outcome = $pumpStops->accept($stop, $user, ! $isFromForm, ($sent['late'] ?? false) === true);
        } catch (\UnexpectedValueException) {
            return new JsonResponse(['state' => 'unreadable'], Response::HTTP_BAD_REQUEST);
        } catch (\DomainException) {
            return new JsonResponse(['state' => 'somebodyElse'], Response::HTTP_CONFLICT);
        } catch (UniqueConstraintViolationException) {
            // Sent twice at the same moment. The next time it is there.
            return new JsonResponse(['state' => 'again'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        if ($outcome->state === Outcome::RECORDED && $isFromForm) {
            $this->addFlash('success', $this->whatItCameTo($outcome->stop, $request, $translator));
        }

        return $this->answer($outcome, $isFromForm);
    }

    /**
     * Corrects one that became refuellings already, and all of them with it.
     */
    private function correct(PumpStopCommand $stop, PumpStops $pumpStops, TranslatorInterface $translator): JsonResponse
    {
        try {
            $outcome = $pumpStops->correct($stop, $this->getUser());
        } catch (\DomainException) {
            $problem = ['turn' => null, 'field' => 'stop', 'message' => $translator->trans('refueling.stop_changed', [], 'validators')];

            return new JsonResponse(['state' => Outcome::REJECTED, 'problems' => [$problem]], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($outcome->state === Outcome::RECORDED) {
            $this->addFlash('success', 'flash.refueling.updated');
        }

        return $this->answer($outcome, true);
    }

    private function answer(Outcome $outcome, bool $isFromForm): JsonResponse
    {
        $answer = ['state' => $outcome->state];
        if ($outcome->problems !== []) {
            $answer['problems'] = array_map(static fn (Problem $problem): array => ['turn' => $problem->turn, 'field' => $problem->field, 'message' => $problem->message], $outcome->problems);
        }
        if ($outcome->state === Outcome::RECORDED && $isFromForm) {
            $answer['url'] = $this->nextPage($outcome->stop);
        }

        return new JsonResponse($answer, $outcome->state === Outcome::REJECTED ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * Whether a code from a joint refuelling was read before. Only the form
     * that it opens asks.
     *
     * @return JsonResponse unknown, waiting or recorded with a url to go to, or gone: recorded once and deleted since
     */
    #[Route(self::ONE, methods: ['GET'], name: 'pump_stop_state')]
    public function state(string $id, PumpStopRepository $stops): JsonResponse
    {
        $stop = $stops->find(strtolower($id));
        if ($stop === null) {
            return new JsonResponse(['state' => 'unknown']);
        }
        if (! $stop->isOf($this->getUser())) {
            return new JsonResponse(['state' => 'gone']);
        }
        if ($stop->isWaiting()) {
            return new JsonResponse(['state' => Outcome::WAITING, 'url' => $this->generateUrl('refueling_waiting', ['id' => $stop->getId()])]);
        }
        foreach ($stop->getOwnTurns() as $turn) {
            if ($turn->getRefueling() !== null) {
                return new JsonResponse(['state' => Outcome::RECORDED, 'url' => $this->generateUrl('refueling_edit', ['id' => $turn->getRefueling()->getId()])]);
            }
        }

        return new JsonResponse(['state' => 'gone']);
    }

    #[Route(self::ONE.'/discard', methods: ['POST'], name: 'pump_stop_discard')]
    public function discard(Request $request, PumpStop $stop, PumpStops $pumpStops): Response
    {
        if (! $stop->isOf($this->getUser())) {
            throw $this->createAccessDeniedException('This stop was entered by somebody else.');
        }
        if (! $this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('The form has expired.');
        }
        if ($stop->isWaiting()) {
            $pumpStops->discard($stop);
            $this->addFlash('success', 'flash.refueling.discarded');
        }

        return $this->redirectToRoute('waiting_index');
    }

    private function whatItCameTo(PumpStop $stop, Request $request, TranslatorInterface $translator): string
    {
        $own = $stop->getOwnTurns();
        $consumption = count($own) === 1 ? $own[0]->getRefueling()?->getConsumption() : null;
        if ($consumption === null) {
            return $translator->trans('flash.refueling.savedSeveral', ['%count%' => count($own)]);
        }

        return $translator->trans('flash.refueling.savedWithConsumption', [
            '%consumption%' => (new \NumberFormatter($request->getLocale(), \NumberFormatter::DECIMAL))->format(round($consumption, 2)),
        ]);
    }

    /**
     * The list, or the codes for the others when there were any after the
     * rider. Somebody who was there before is seldom one to share with, and
     * has a code on the same page.
     */
    private function nextPage(PumpStop $stop): string
    {
        $own = $stop->getOwnTurns();
        $afterwards = array_slice($stop->getTurns()->getValues(), (int) array_search($own[0], $stop->getTurns()->getValues(), true));
        foreach ($afterwards as $turn) {
            if (! $turn->isOwn()) {
                return $this->generateUrl('refueling_share', ['id' => $own[0]->getRefueling()->getId()]);
            }
        }

        return $this->generateUrl('refueling_index', count($own) === 1 ? ['bike' => $own[0]->getBike()?->getId()] : []);
    }
}
