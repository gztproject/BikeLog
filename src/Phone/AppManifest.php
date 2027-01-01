<?php

namespace App\Phone;

use App\Entity\Bike\Bike;
use App\Entity\User\User;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a phone is told when BikeLog is put on its home screen: what it is
 * called, which icon it gets and where it opens.
 *
 * There are two kinds. The app itself, which on Android lists the vehicles of
 * the rider when its icon is held, and the refuelling form of one vehicle,
 * which is how a vehicle gets an icon of its own on an iPhone.
 */
final class AppManifest
{
    /** --theme-ground of the light theme, which the bar at the top stands on. */
    private const GROUND = '#ffffff';

    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        private readonly Packages $assets,
        private readonly TranslatorInterface $translator,
        private readonly ShortcutVehicles $vehicles,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function forApp(?User $user): array
    {
        $shortcuts = [];
        foreach (null === $user ? [] : $this->vehicles->of($user) as $bike) {
            $shortcuts[] = [
                'name' => $this->refuel($bike),
                'short_name' => (string) $bike->getName(),
                'url' => $this->urls->generate('refueling_new_id', ['id' => $bike->getId()]),
                'icons' => $this->icons('refuel-'.$bike->getColour(), 96, 192),
            ];
        }
        // Signed out, or without a vehicle yet: the form asks for what is missing.
        $shortcuts = $shortcuts ?: [[
            'name' => $this->translator->trans('title.new.refueling'),
            'url' => $this->urls->generate('refueling_new'),
            'icons' => $this->icons('refuel-1', 96, 192),
        ]];

        return $this->describe('BikeLog', 'BikeLog', 'dashboard_index', [], 'standalone', $this->icons('icon', 192, 512)) + [
            'description' => $this->translator->trans('body.phone.app'),
            'shortcuts' => $shortcuts,
        ];
    }

    /**
     * It opens in the browser as far as the phone leaves the choice to us:
     * Android would otherwise take it for a second BikeLog and no longer offer
     * to install the app itself.
     *
     * @return array<string, mixed>
     */
    public function forRefuelling(Bike $bike): array
    {
        return $this->describe($this->refuel($bike), (string) $bike->getName(), 'refueling_new_id', ['id' => $bike->getId()], 'browser', $this->icons('refuel-'.$bike->getColour(), 192, 512));
    }

    private function refuel(Bike $bike): string
    {
        return $this->translator->trans('label.refuelVehicle', ['%vehicle%' => $bike->getName()]);
    }

    private function describe(string $name, string $shortName, string $route, array $parameters, string $display, array $icons): array
    {
        $start = $this->urls->generate($route, $parameters);

        return [
            // Keeps it the same app for the phone, whatever else changes here.
            'id' => $start,
            'name' => $name,
            'short_name' => $shortName,
            'lang' => $this->translator->getLocale(),
            'start_url' => $start,
            'scope' => $this->urls->generate('index'),
            'display' => $display,
            'theme_color' => self::GROUND,
            'background_color' => self::GROUND,
            'icons' => $icons,
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function icons(string $name, int ...$sizes): array
    {
        return array_map(fn (int $size): array => [
            'src' => $this->assets->getUrl("img/app/$name-$size.png"),
            'sizes' => $size.'x'.$size,
            'type' => 'image/png',
            // The ground reaches the edges, so a phone may cut it to its own shape.
            'purpose' => 'any maskable',
        ], array_values($sizes));
    }
}
