<?php

namespace App\Controller\Bike;

use App\Catalogue\LocalizedCatalogue;
use App\Csv\CsvProblem;
use App\Csv\EntryColumns;
use App\Csv\EntryExporter;
use App\Csv\EntryImporter;
use App\Entity\Bike\Bike;
use App\Form\Bike\ImportFileType;
use App\Repository\Maintenance\MaintenanceRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The history of a vehicle outside the app: its service book on paper or as a
 * PDF, and its refuellings and services as CSV files, out and in.
 */
final class BikeDataController extends AbstractController
{
    private const ONE = '/dashboard/bike/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}';

    /** The name of the token that protects an import. */
    public const TOKEN = 'import';

    /** What the service book can show besides the services => whether it does when nothing was chosen. */
    private const PARTS = ['costs' => false, 'comments' => true, 'records' => true, 'fuel' => false, 'receipts' => false];

    #[Route(self::ONE.'/book', methods: ['GET'], name: 'bike_book')]
    public function book(Request $request, Bike $bike, MaintenanceRepository $maintenances): Response
    {
        $this->denyUnlessOwner($bike);

        // A box without a tick is not sent, so the form says that it was.
        $chosen = $request->query->has('chosen');
        $parts = [];
        foreach (self::PARTS as $part => $usually) {
            $parts[$part] = $chosen ? $request->query->has($part) : $usually;
        }

        $records = [];
        foreach ($parts['records'] ? $bike->getReminders() : [] as $reminder) {
            array_push($records, ...$reminder->getEvents());
        }
        usort($records, static fn (object $a, object $b): int => [$a->getDate(), $a->getReminder()->getTitle()] <=> [$b->getDate(), $b->getReminder()->getTitle()]);

        return $this->render('dashboard/bike/book.html.twig', [
            'bike' => $bike,
            'parts' => $parts,
            'services' => $maintenances->findForBook($bike),
            'records' => $records,
            'refuelings' => $parts['fuel'] ? $bike->getRefuelingsInOrder() : [],
            'today' => new \DateTimeImmutable('today'),
        ]);
    }

    #[Route(self::ONE.'/export/{kind<'.EntryColumns::REFUELINGS.'|'.EntryColumns::SERVICES.'>}', methods: ['GET'], name: 'bike_export')]
    public function export(Bike $bike, string $kind, EntryExporter $exporter, TranslatorInterface $translator): Response
    {
        $this->denyUnlessOwner($bike);

        $name = (new AsciiSlugger())->slug($bike->getName().' '.$translator->trans('csv.name.'.$kind).' '.date('Y-m-d'))->lower();

        return new Response($exporter->export($bike, $kind), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name.'.csv'),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * First shows what a file would add, and adds it once that is confirmed.
     * The file comes back with the confirmation and is read again, so nothing
     * is kept in between and nothing is taken on trust.
     */
    #[Route(self::ONE.'/import', methods: ['GET', 'POST'], name: 'bike_import')]
    public function import(Request $request, Bike $bike, EntryImporter $importer, LocalizedCatalogue $catalogue, TranslatorInterface $translator): Response
    {
        $this->denyUnlessOwner($bike);

        $form = $this->createForm(ImportFileType::class);
        $form->handleRequest($request);

        try {
            if ($request->isMethod('POST') && $request->request->has('content')) {
                if (! $this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
                    throw $this->createAccessDeniedException('The form has expired.');
                }

                return $this->takeOver($request, $bike, $importer, $translator);
            }

            if ($form->isSubmitted() && $form->isValid()) {
                $content = (string) file_get_contents($form->get('file')->getData()->getPathname());

                return $this->render('dashboard/bike/import_preview.html.twig', [
                    'bike' => $bike,
                    'import' => $importer->read($bike, $content),
                    'content' => base64_encode($content),
                    'token' => self::TOKEN,
                    'tasks' => $catalogue->getSortedTasks(),
                    'workshops' => $importer->workshopsFor($bike),
                ]);
            }
        } catch (CsvProblem $problem) {
            $form->get('file')->addError(new FormError($translator->trans($problem->getMessage(), $problem->parameters)));
        }

        return $this->render('dashboard/bike/import.html.twig', [
            'bike' => $bike,
            'form' => $form->createView(),
        ]);
    }

    /**
     * @throws CsvProblem
     */
    private function takeOver(Request $request, Bike $bike, EntryImporter $importer, TranslatorInterface $translator): Response
    {
        $import = $importer->read(
            $bike,
            (string) base64_decode((string) $request->request->get('content'), true),
            self::choices($request->request->all('tasks')),
            self::choices($request->request->all('workshops')),
        );
        $added = $importer->save($bike, $import, $this->getUser());

        $this->addFlash($added > 0 ? 'success' : 'info', $added > 0
            ? $translator->trans('flash.import.'.$import->kind, ['%count%' => $added])
            : 'flash.import.nothing');

        return $this->redirectToRoute($import->kind === EntryColumns::REFUELINGS ? 'bike_fuel' : 'bike_services', ['id' => $bike->getId()]);
    }

    /**
     * What stands for what: the word in the file => the id that was chosen for it.
     *
     * @return array<string, string>
     */
    private static function choices(array $sent): array
    {
        $choices = [];
        foreach ($sent as $choice) {
            if (is_array($choice) && is_string($choice['name'] ?? null) && is_string($choice['is'] ?? null)) {
                $choices[$choice['name']] = $choice['is'];
            }
        }

        return $choices;
    }

    private function denyUnlessOwner(Bike $bike): void
    {
        if ($bike->getOwner() != $this->getUser()) {
            throw $this->createAccessDeniedException('Bikes can only be shown to their owners.');
        }
    }
}
