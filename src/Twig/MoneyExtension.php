<?php
namespace App\Twig;

use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extra\Intl\IntlExtension;
use Twig\TwigFilter;

/**
 * Every cost and price is shown the same way: euros with cents, and the sign
 * behind the amount, 1,234.50 €. No page or email chooses its own.
 *
 * {{ cost|euros }} on a page, {{ cost|mail_euros }} in an email, and
 * {{ price|euros_per_litre }} with three decimals, as at the pump. They differ
 * only in the separators, which follow the other figures next to them: pages
 * write every number in one way, emails in the way of the reader's language.
 */
final class MoneyExtension extends AbstractExtension
{
    private const SIGN = "\u{00A0}€";

    public function getFilters(): array
    {
        return [
            new TwigFilter('euros', [$this, 'euros']),
            new TwigFilter('euros_per_litre', [$this, 'eurosPerLitre']),
            new TwigFilter('mail_euros', [$this, 'mailEuros'], ['needs_environment' => true]),
        ];
    }

    public function euros(float|int|string|null $amount): string
    {
        return number_format((float) $amount, 2, '.', ',').self::SIGN;
    }

    public function eurosPerLitre(float|int $price): string
    {
        return number_format((float) $price, 3, '.', ',').self::SIGN;
    }

    public function mailEuros(Environment $twig, float|int|string|null $amount): string
    {
        return $twig->getExtension(IntlExtension::class)->formatNumber((float) $amount, ['fraction_digit' => 2]).self::SIGN;
    }
}
