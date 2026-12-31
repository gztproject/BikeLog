<?php

namespace App\Form\Maintenance;

use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use App\Form\Type\DateTimePickerType;
use App\Repository\Bike\BikeRepository;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use App\Entity\Bike\Bike;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Repository\Workshop\WorkshopRepository;

class MaintenanceType extends AbstractType {
	/**
	 *
	 * @param FormBuilderInterface $builder
	 * @param array $options
	 *        	public $workshop;
	 *        	public $bike;
	 *        	public $date;
	 *        	public $odometer;
	 *        	public $spentTime;
	 *        	public $unspecifiedCost;
	 */
	public function buildForm(FormBuilderInterface $builder, array $options) {
		$builder->add ( 'workshop', EntityType::class, [ 
				'class' => Workshop::class,
				'choice_label' => 'name',
				'expanded' => false,
				'multiple' => false,
				'label' => 'label.workshop.workshop',
				'query_builder' => function (WorkshopRepository $repository) use ($options) {
					$qb = $repository->createQueryBuilder ( 'w' );
					$qb->leftJoin ( 'w.clients', 'wc' )->where ( $qb->expr ()->eq ( 'wc.id', '?1' ) )->setParameter ( '1', $options ["user"] );
					// The workshop an entry was recorded at stays on offer when it is corrected.
					if ($options ['workshop'] instanceof Workshop) {
						$qb->orWhere ( $qb->expr ()->eq ( 'w.id', '?2' ) )->setParameter ( '2', $options ['workshop']->getId (), 'uuid' );
					}
					return $qb;
				}
		] );

		// A correction stays with its vehicle.
		if (! $options ['vehicle_fixed']) {
			$builder->add ( 'bike', EntityType::class, [ 
					'class' => Bike::class,
					'choice_label' => 'name',
					'expanded' => false,
					'multiple' => false,
					'label' => 'label.bike',
					'query_builder' => function (BikeRepository $repository) use ($options) {
						$qb = $repository->createQueryBuilder ( 'b' );
						// the function returns a QueryBuilder object
						return $qb->where ( $qb->expr ()->eq ( 'b.owner', '?1' ) )->setParameter ( '1', $options ["user"] );
					}
			] );
		}

		$builder->add ( 'date', DateTimePickerType::class, [ 
				'label' => 'label.date',
				'widget' => 'single_text',
				'format' => DateTimePickerType::FORMAT,
				// prevents rendering it as type="date", to avoid HTML5 date pickers
				'html5' => false,
				'attr' => [
						'placeholder' => DateTimePickerType::PLACEHOLDER,
						'autocomplete' => 'off'
				]
		] )->add ( 'odometer', NumberType::class, [ 
				'label' => 'label.odometer',
				'attr' => [ 
						'class' => 'odometerInput',
						'min' => 0,
						'step' => 1,
						'inputmode' => 'numeric',
						'placeholder' => '0'
				]
		] )->add ( 'spentTime', NumberType::class, [ 
				'label' => 'label.spentTime',
				'attr' => [ 
						'class' => 'spentTimeInput',
						'min' => 0,
						'step' => '0.25',
						'inputmode' => 'decimal',
						'placeholder' => '0.00'
				]
		] )->add ( 'unspecifiedCosts', NumberType::class, [ 
				'label' => 'label.unspecifiedCosts',
				'scale' => 2,
				'attr' => [ 
						'class' => 'unspecifiedCostsInput',
						'min' => 0,
						'step' => '0.01',
						'inputmode' => 'decimal',
						'placeholder' => '0.00'
				]
		] )->add ( 'maintenanceTaskCommands', CollectionType::class, [ 
				'entry_type' => MaintenanceTaskType::class,
				'entry_options' => [ 
						'bike' => $options ['bike']
				],				
				'allow_add' => true,
				'allow_delete' => true,
				'label' => 'label.maintenanceTask',
				'by_reference' => false
		] );
	}
	public function configureOptions(OptionsResolver $resolver) {
		$resolver->setDefaults ( array (
				'data_class' => CreateMaintenanceCommand::class,
				'user' => User::class,
				'bike' => Bike::class,
				'workshop' => null,
				'vehicle_fixed' => false
		) );
		$resolver->setAllowedTypes ( 'vehicle_fixed', 'bool' );
	}
}
