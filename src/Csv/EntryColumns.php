<?php

namespace App\Csv;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the two files, one for refuellings and one for services.
 *
 * Their headings are in the language of the page (csv.column.… in the texts).
 * A file is read whichever of the languages it was written in, and with a few
 * other usual words for the same thing.
 */
final class EntryColumns
{
    public const REFUELINGS = 'refuelings';
    public const SERVICES = 'services';

    /** In the order they are written. */
    public const OF = [
        self::REFUELINGS => ['date', 'odometer', 'fuel', 'price', 'foreignAmount', 'currency', 'full', 'follows', 'consumption', 'comment', 'latitude', 'longitude'],
        self::SERVICES => ['service', 'date', 'odometer', 'task', 'taskNote', 'cost', 'otherCosts', 'workshop', 'time', 'comment'],
    ];

    /** Without these there is nothing to take over. */
    public const NEEDED = [
        self::REFUELINGS => ['date', 'odometer', 'fuel', 'price'],
        self::SERVICES => ['date', 'odometer', 'task'],
    ];

    private const ALSO_CALLED = [
        'date' => ['dan', 'day', 'datetime'],
        'odometer' => ['stanje števca', 'kilometrina', 'kilometri', 'km', 'mileage', 'kilometres', 'kilometers'],
        'fuel' => ['litri', 'količina', 'količina goriva', 'litres', 'liters', 'volume', 'fuelquantity'],
        'price' => ['znesek', 'plačano', 'skupaj', 'total', 'amount', 'paid', 'total price'],
        'foreignAmount' => ['znesek v valuti', 'foreign amount', 'local amount'],
        'currency' => ['valuta plačila', 'valuta', 'currency'],
        'full' => ['poln rezervoar', 'polno', 'full', 'full tank', 'istankfull'],
        'comment' => ['opomba', 'opombe', 'note', 'notes'],
        'task' => ['opravila', 'kaj', 'description', 'opis', 'work'],
        'cost' => ['cena', 'znesek', 'price', 'amount'],
        'workshop' => ['servis pri', 'mehanik', 'garage', 'shop'],
        'time' => ['čas', 'ure', 'time', 'hours'],
    ];

    private const LANGUAGES = ['sl', 'en'];

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * @return list<string> the headings of a file in the language of the page
     */
    public function headings(string $kind): array
    {
        return array_map(fn (string $column): string => $this->translator->trans('csv.column.'.$column), self::OF[$kind]);
    }

    /**
     * What a file is about and where its columns are.
     *
     * @param list<string> $header
     *
     * @return array{kind: string, places: array<string, int>, ignored: list<string>}
     *
     * @throws CsvProblem when something that is needed is missing
     */
    public function recognise(array $header): array
    {
        $fuel = $this->places(self::REFUELINGS, $header);
        $services = $this->places(self::SERVICES, $header);
        // Only one of them has fuel, and only the other one tasks.
        $kind = match (true) {
            isset($fuel['fuel']) => self::REFUELINGS,
            isset($services['task']) => self::SERVICES,
            default => throw new CsvProblem('csv.file.unknown', [
                '%fuel%' => $this->translator->trans('csv.column.fuel'),
                '%task%' => $this->translator->trans('csv.column.task'),
                '%found%' => implode(', ', array_filter($header)),
            ]),
        };
        $places = $kind === self::REFUELINGS ? $fuel : $services;

        $missing = array_diff(self::NEEDED[$kind], array_keys($places));
        if ($missing !== []) {
            throw new CsvProblem('csv.file.missing', [
                '%missing%' => implode(', ', array_map(fn (string $column): string => $this->translator->trans('csv.column.'.$column), $missing)),
            ]);
        }

        return [
            'kind' => $kind,
            'places' => $places,
            'ignored' => array_values(array_filter(array_diff_key($header, array_flip($places)))),
        ];
    }

    /**
     * @param list<string> $header
     *
     * @return array<string, int> column => where it is
     */
    private function places(string $kind, array $header): array
    {
        $header = array_map([self::class, 'plain'], $header);
        $places = [];
        // What the app itself calls a column goes before the other words for it.
        foreach ([fn (string $column): array => $this->names($column), static fn (string $column): array => self::ALSO_CALLED[$column] ?? []] as $words) {
            foreach (self::OF[$kind] as $column) {
                foreach ($words($column) as $word) {
                    $place = array_search(self::plain($word), $header, true);
                    if (! isset($places[$column]) && $place !== false && ! in_array($place, $places, true)) {
                        $places[$column] = $place;
                    }
                }
            }
        }

        return $places;
    }

    /**
     * @return list<string>
     */
    private function names(string $column): array
    {
        return [$column, ...array_map(fn (string $language): string => $this->translator->trans('csv.column.'.$column, [], null, $language), self::LANGUAGES)];
    }

    /**
     * A heading without its unit, its capitals and the marks on its letters.
     */
    private static function plain(string $heading): string
    {
        $heading = (string) preg_replace('/\s*[(\[][^)\]]*[)\]]\s*$/u', '', $heading);

        return trim((string) preg_replace('/\s+/u', ' ', strtr(mb_strtolower($heading), ['č' => 'c', 'š' => 's', 'ž' => 'z', 'ć' => 'c', 'đ' => 'd'])));
    }
}
