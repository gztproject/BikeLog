<?php

namespace App\PumpStop;

use App\Entity\PumpStop\PumpPhoto;
use Symfony\Component\HttpFoundation\File\Exception\FileException;

/**
 * Keeps the files of the photos that were taken at a pump. They can say where
 * and when somebody was, so the folder is outside public/ and only the one who
 * took them gets to see them, through PumpPhotoController.
 */
final class PumpPhotoStore
{
    /** In bytes. A photo is made much smaller than this before it is sent. */
    public const MAX_SIZE = 8 * 1024 * 1024;

    /** For one stop: two for each vehicle, and some to spare. */
    public const MAX_PHOTOS = 20;

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * What kind of picture it is, from the picture itself. Null when it is none that is kept.
     */
    public static function typeOf(string $content): ?string
    {
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);

        return isset(PumpPhoto::TYPES[$type]) ? $type : null;
    }

    /**
     * @throws FileException when the folder cannot be written to; nothing is kept then
     */
    public function keep(PumpPhoto $photo, string $content): void
    {
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new FileException('Could not create the folder for photos.');
        }
        if (@file_put_contents($this->path($photo), $content) !== strlen($content)) {
            $this->discard([$photo]);

            throw new FileException('Could not keep the photo.');
        }
        @chmod($this->path($photo), 0600);
    }

    public function path(PumpPhoto $photo): string
    {
        return $this->directory.'/'.$photo->getFilename();
    }

    /**
     * Deletes the files of photos that are no longer recorded.
     *
     * @param iterable<PumpPhoto> $photos
     */
    public function discard(iterable $photos): void
    {
        foreach ($photos as $photo) {
            if (is_file($this->path($photo))) {
                @unlink($this->path($photo));
            }
        }
    }
}
