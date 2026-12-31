<?php

namespace App\Tests\Controller\Refueling;

use App\Entity\Refueling\Refueling;
use App\Tests\Support\CatalogueWebTestCase;

/**
 * The form works out the consumption while it is typed in, and it has to be
 * what the refuelling comes to once it is saved. Both are held against the
 * same examples: here what the form is given to measure from and what is
 * saved, in tests/js/refueling/figures.test.cjs what the script makes of it.
 */
final class RefuelingPreviewTest extends CatalogueWebTestCase
{
    /**
     * @dataProvider examples
     */
    public function testTheFormMeasuresFromWhereTheSavedOneDoes(array $example): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $recorded = [];
        foreach ($example['recorded'] as $position => $one) {
            $days = count($example['recorded']) - $position;
            $recorded[] = $this->addRefueling($bike, 'today -'.$days.' days', $one['odometer'], $one['litres'], $one['previousIsRecorded'], $one['full']);
        }
        $corrected = $example['corrected'] === null ? null : $recorded[$example['corrected']];

        $rider = $this->browserInEnglish('rider');
        $page = $rider->request('GET', '/dashboard/refueling/'.($corrected === null ? 'new/'.$bike->getId() : $corrected->getId().'/edit'));
        self::assertResponseIsSuccessful();

        $source = $corrected === null ? '#refueling_bike option[selected]' : '.pump';
        $figures = json_decode((string) $page->filter($source)->attr('data-figures'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($example['previous'], $figures['previous']['odometer'] ?? null);
        self::assertEquals($example['lastFull'], $figures['lastFull']);

        $typed = $example['typed'];
        $form = $page->filter('form[name="refueling"]')->form();
        $form['refueling[odometer]'] = (string) $typed['odometer'];
        $form['refueling[fuelQuantity]'] = (string) $typed['litres'];
        $form['refueling[price]'] = '20';
        foreach (['isTankFull' => $typed['full'], 'isNotBreakingContinuum' => $typed['previousIsRecorded']] as $box => $ticked) {
            $ticked ? $form['refueling['.$box.']']->tick() : $form['refueling['.$box.']']->untick();
        }
        $rider->submit($form);
        self::assertResponseRedirects();

        $this->entityManager()->clear();
        $saved = $corrected === null
            ? $this->entityManager()->getRepository(Refueling::class)->findOneBy([], ['datetime' => 'DESC'])
            : $this->entityManager()->find(Refueling::class, $corrected->getId());
        self::assertSame($typed['odometer'], $saved->getOdometer());
        if ($example['consumption'] === null) {
            self::assertNull($saved->getConsumption());
        } else {
            self::assertEqualsWithDelta($example['consumption'], $saved->getConsumption(), 0.0001);
        }
    }

    public function examples(): iterable
    {
        foreach (json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/consumption.json'), true, 512, JSON_THROW_ON_ERROR) as $example) {
            yield $example['name'] => [$example];
        }
    }
}
