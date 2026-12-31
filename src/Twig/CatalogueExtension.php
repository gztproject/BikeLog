<?php
namespace App\Twig;

use App\Catalogue\LocalizedCatalogue;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * {{ task|localized }} and {{ component|localized }}: the name in the reader's
 * language.
 */
final class CatalogueExtension extends AbstractExtension
{
    public function __construct(private readonly LocalizedCatalogue $catalogue)
    {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('localized', [$this->catalogue, 'name']),
        ];
    }
}
