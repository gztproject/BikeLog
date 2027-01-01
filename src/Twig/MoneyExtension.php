<?php
namespace App\Twig;

use App\Entity\Refueling\Refueling;
use App\Refueling\Currencies;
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
 *
 * Only at the pump can it be another currency: {{ amount|amount('HUF') }} is
 * 12,400 HUF, without decimals when there are none, and {{ refueling|paid }}
 * is the euros of a refuelling, or what was paid while they are not known.
 */
final class MoneyExtension extends AbstractExtension
{
    private const SIGN = "\u{00A0}€";

    public function getFilters(): array
    {
        return [
            new TwigFilter('euros', [$this, 'euros']),
            new TwigFilter('euros_per_litre', [$this, 'eurosPerLitre']),
            new TwigFilter('currency_sign', [$this, 'sign']),
            new TwigFilter('amount', [$this, 'amount']),
            new TwigFilter('paid', [$this, 'paid']),
            new TwigFilter('paid_per_litre', [$this, 'paidPerLitre']),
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

    /**
     * What stands behind an amount: € or HUF.
     */
    public function sign(string $currency): string
    {
        return $currency === Currencies::EURO ? '€' : $currency;
    }

    public function amount(float|int|string|null $amount, string $currency): string
    {
        if ($currency === Currencies::EURO) {
            return $this->euros($amount);
        }
        $amount = round((float) $amount, 2);

        return number_format($amount, $amount === floor($amount) ? 0 : 2, '.', ',')."\u{00A0}".$currency;
    }

    public function paid(Refueling $refueling): string
    {
        return $refueling->getPrice() === null ? $this->amount($refueling->getPaidAmount(), $refueling->getPaidCurrency()) : $this->euros($refueling->getPrice());
    }

    /**
     * 1.470 €, or 620.1 HUF while the euros are not known. perLitre() in
     * assets/js/common/money.js writes the same.
     */
    public function paidPerLitre(Refueling $refueling): string
    {
        $inEuros = $refueling->getPrice() !== null;
        $price = ($inEuros ? $refueling->getPrice() : $refueling->getPaidAmount()) / $refueling->getFuelQuantity();

        return $inEuros ? $this->eurosPerLitre($price) : number_format($price, $price < 100 ? 3 : 1, '.', ',')."\u{00A0}".$refueling->getPaidCurrency();
    }

    public function mailEuros(Environment $twig, float|int|string|null $amount): string
    {
        return $twig->getExtension(IntlExtension::class)->formatNumber((float) $amount, ['fraction_digit' => 2]).self::SIGN;
    }
}
