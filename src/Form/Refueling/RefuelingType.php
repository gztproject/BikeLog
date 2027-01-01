<?php

namespace App\Form\Refueling;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use App\Form\Type\DayType;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use App\Entity\Bike\Bike;
use App\Entity\PumpStop\PumpStop;
use App\PumpStop\PumpStops;
use App\Refueling\Currencies;
use App\Refueling\EuroRates;
use App\Refueling\PumpFigures;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Repository\Bike\BikeRepository;
use App\Entity\User\User;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Contracts\Translation\TranslatorInterface;

class RefuelingType extends AbstractType {
	public function __construct(private readonly TranslatorInterface $translator, private readonly PumpStops $pumpStops, private readonly EuroRates $rates) {
	}

	/**
	 *
	 * private $datetime;
	 * private $odometer;
	 * private $fuelQuantity;
	 * private $price;
	 * private $bike;
	 * private $isTankFull;
	 * private $isPreviousMissing;
	 *
	 * @param FormBuilderInterface $builder
	 * @param array $options
	 */
	public function buildForm(FormBuilderInterface $builder, array $options) {
		$builder->add ( 'datetime', DayType::class, [
				'label' => 'label.datetime'
		] )->add ( 'odometer', NumberType::class, [ 
				'label' => 'label.odometer',
				'attr' => [
						'inputmode' => 'numeric',
						'placeholder' => '0'
				]
		] )->add ( 'fuelQuantity', NumberType::class, [ 
				'label' => 'label.fuel',
				'attr' => [
						'inputmode' => 'decimal',
						'placeholder' => '0.00'
				]
		] )->add ( 'price', NumberType::class, [ 
				'label' => 'label.paid',
				'scale' => 2,
				'attr' => [
						'inputmode' => 'decimal',
						'placeholder' => '0.00'
				]
		] );

		$builder->add ( 'currency', ChoiceType::class, [ 
				'label' => 'label.currency',
				'choices' => Currencies::choices ( $this->translator->getLocale (), $this->rates->usedCurrencies ( $options ['user'] ) ),
				'choice_translation_domain' => false
		] )->add ( 'euros', NumberType::class, [ 
				'label' => 'label.inEuros',
				'required' => false,
				'scale' => 2,
				'attr' => [
						'inputmode' => 'decimal',
						'placeholder' => '0.00'
				]
		] );

		// A correction stays with its vehicle and with the place it was recorded at, and is about its own fuel only.
		if (! $options ['vehicle_fixed']) {
			$builder->add ( 'pumpStart', NumberType::class, [ 
					'label' => 'label.fuelBefore',
					'required' => false,
					'attr' => [
							'inputmode' => 'decimal',
							'placeholder' => '0.00'
					]
			] );
			$this->addVehicleAndPlace ( $builder, $options );
		}

		$builder->add ( 'comment', TextareaType::class, [
				'label' => 'label.comment',
				'required' => false,
				'attr' => [
						'rows' => 3
				]
		] )->add ( 'isTankFull', CheckboxType::class, [ 
				'label' => 'label.isTankFull',
				'required' => false
		] )->add ( 'isNotBreakingContinuum', CheckboxType::class, [ 
				'label' => 'label.isNotBreakingContinuum',
				'required' => false
		] )->add ( 'save', SubmitType::class );
	}

	private function addVehicleAndPlace(FormBuilderInterface $builder, array $options): void {
		$builder->add ( 'bike', EntityType::class, [ 
				'label' => 'label.bike',
				'class' => Bike::class,
				'choice_label' => 'name',
				'expanded' => false,
				'multiple' => false,
				'choice_attr' => fn (Bike $bike): array => [
						'data-figures' => json_encode ( PumpFigures::forNew ( $bike, $this->pumpStops->waitsSince ( $bike, $options ['stop'] ) ), JSON_THROW_ON_ERROR )
				],
				'query_builder' => function (BikeRepository $repository) use ($options) {
					$qb = $repository->createQueryBuilder ( 'b' );
					// the function returns a QueryBuilder object
						return $qb->where ( $qb->expr ()->eq ( 'b.owner', '?1' ) )->setParameter ( '1', $options ["user"] );
				}
		] )->add ( 'longitude', HiddenType::class, [
				'required' => false,
				'attr' => [
						'data-geo-field' => 'longitude'
				]
		] )->add ( 'latitude', HiddenType::class, [
				'required' => false,
				'attr' => [
						'data-geo-field' => 'latitude'
				]
		] );
	}
	public function configureOptions(OptionsResolver $resolver) {
		$resolver->setDefaults ( array (
				'data_class' => CreateRefuelingCommand::class,
				'vehicle_fixed' => false,
				// The stop at a pump that is corrected with the form.
				'stop' => null
		) );
		// Whose vehicles and currencies are offered.
		$resolver->setRequired ( 'user' )->setAllowedTypes ( 'user', User::class );
		$resolver->setAllowedTypes ( 'vehicle_fixed', 'bool' );
		$resolver->setAllowedTypes ( 'stop', [ 'null', PumpStop::class ] );
	}
}
