<?php

namespace App\Receipt;

use App\Entity\Maintenance\Maintenance;
use App\Entity\Receipt\Receipt;
use App\Entity\User\User;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Keeps the files of receipts. A receipt can have a name, an address and part
 * of a card number on it, so the folder is outside public/ and only the owner
 * of the vehicle gets to see a file, through ReceiptController.
 */
final class ReceiptStore
{
    /** The largest file that is taken, unless PHP is set to take less. */
    public const MAX_SIZE = '8M';

    /** How many can be sent at once. */
    public const MAX_FILES = 10;

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Keeps the files and adds them to the service. The caller saves the
     * service, and calls discard() when that fails.
     *
     * @param UploadedFile[] $files that have been checked already
     *
     * @return Receipt[]
     *
     * @throws FileException when the folder cannot be written to; nothing is kept then
     */
    public function add(Maintenance $maintenance, array $files, User $user): array
    {
        $receipts = [];
        try {
            foreach ($files as $file) {
                $receipt = new Receipt($maintenance, $file->getClientOriginalName(), (string) $file->getMimeType(), $user);
                if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
                    throw new FileException('Could not create the folder for receipts.');
                }
                $file->move($this->directory, $receipt->getFilename());
                @chmod($this->path($receipt), 0600);
                $receipts[] = $receipt;
            }
        } catch (FileException $exception) {
            $this->discard($receipts);

            throw $exception;
        }

        foreach ($receipts as $receipt) {
            $maintenance->addReceipt($receipt);
        }

        return $receipts;
    }

    public function path(Receipt $receipt): string
    {
        return $this->directory.'/'.$receipt->getFilename();
    }

    /**
     * Deletes the files of receipts that are no longer recorded.
     *
     * @param iterable<Receipt> $receipts
     */
    public function discard(iterable $receipts): void
    {
        foreach ($receipts as $receipt) {
            if (is_file($this->path($receipt))) {
                @unlink($this->path($receipt));
            }
        }
    }
}
