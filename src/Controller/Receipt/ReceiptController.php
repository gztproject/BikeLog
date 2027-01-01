<?php

namespace App\Controller\Receipt;

use App\Entity\Maintenance\Maintenance;
use App\Entity\Receipt\Receipt;
use App\Form\Receipt\AddReceiptsType;
use App\Receipt\ReceiptStore;
use App\Workshop\SharedBook;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The receipts of a service: shown, added and deleted. Only the owner of the
 * vehicle gets to them, and the workshop that recorded the service while the
 * vehicle is shared with it; to anyone else they do not exist.
 */
final class ReceiptController extends AbstractController
{
    private const ID = '{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}';

    /** The name of the token that protects deleting a receipt. */
    public const TOKEN = 'receipt';

    public function __construct(private readonly SharedBook $book)
    {
    }

    #[Route('/dashboard/receipt/'.self::ID, methods: ['GET'], name: 'receipt_show')]
    public function show(Receipt $receipt, ReceiptStore $store): Response
    {
        $this->denyUnlessManages($receipt->getMaintenance());

        $path = $store->path($receipt);
        if (! is_file($path)) {
            throw $this->createNotFoundException('The file of this receipt is missing.');
        }

        $response = new BinaryFileResponse($path, 200, [
            'Content-Type' => $receipt->getType(),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $receipt->getFilename());
        // A receipt never changes: the browser of its owner may keep it, and nothing in between.
        $response->headers->set('Cache-Control', 'private, max-age=86400');

        return $response;
    }

    #[Route('/dashboard/maintenance/'.self::ID.'/receipts', methods: ['POST'], name: 'receipt_add')]
    public function add(Request $request, Maintenance $maintenance, ReceiptStore $store, EntityManagerInterface $entityManager): Response
    {
        $this->denyUnlessManages($maintenance);
        $back = $this->redirectToRoute('maintenance_show', ['id' => $maintenance->getId()]);

        $form = $this->createForm(AddReceiptsType::class);
        $form->handleRequest($request);
        if (! $form->isSubmitted() || ! $form->isValid()) {
            foreach ($form->getErrors(true) as $error) {
                $this->addFlash('danger', $error->getMessage());
            }

            return $back;
        }

        $files = (array) $form->get('files')->getData();
        if ($files === []) {
            $this->addFlash('danger', 'flash.receipt.choose');

            return $back;
        }

        try {
            $receipts = $store->add($maintenance, $files, $this->getUser());
        } catch (FileException) {
            $this->addFlash('danger', 'flash.receipt.notKept');

            return $back;
        }

        try {
            $entityManager->flush();
        } catch (\Throwable $exception) {
            $store->discard($receipts);

            throw $exception;
        }
        $this->addFlash('success', 'flash.receipt.saved');

        return $back;
    }

    #[Route('/dashboard/receipt/'.self::ID.'/delete', methods: ['POST'], name: 'receipt_delete')]
    public function delete(Request $request, Receipt $receipt, ReceiptStore $store, EntityManagerInterface $entityManager): Response
    {
        $maintenance = $receipt->getMaintenance();
        $this->denyUnlessManages($maintenance);

        if (! $this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('The form has expired.');
        }

        $maintenance->removeReceipt($receipt);
        $entityManager->flush();
        // The file goes last: a receipt that is still recorded always has one.
        $store->discard([$receipt]);
        $this->addFlash('success', 'flash.receipt.deleted');

        return $this->redirectToRoute('maintenance_show', ['id' => $maintenance->getId()]);
    }

    private function denyUnlessManages(Maintenance $maintenance): void
    {
        if (! $this->book->canManage($this->getUser(), $maintenance)) {
            throw $this->createNotFoundException('Receipts can only be shown to the owners of the vehicles and to the workshops that recorded the services.');
        }
    }
}
