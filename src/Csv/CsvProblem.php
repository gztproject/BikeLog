<?php

namespace App\Csv;

/**
 * Why a file cannot be read at all. The message is the key of a text for the
 * person who sent it.
 */
final class CsvProblem extends \RuntimeException
{
    /**
     * @param array<string, string> $parameters for the text
     */
    public function __construct(string $text, public readonly array $parameters = [])
    {
        parent::__construct($text);
    }
}
