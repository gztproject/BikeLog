<?php

namespace App\Form\Maintenance;

use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use App\Form\Type\DayType;
use App\Form\Type\ReceiptFilesType;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Repository\Workshop\WorkshopRepository;

class MaintenanceType extends AbstractType {
	/**
	 *
	 * @param FormBuilderInterface $builder
	 * @param array $options
	 *        	public $workshop;
	 *        	public $date;
	 *        	public $odometer;
	 *        	public $spentTime;
	 *        	public $unspecifiedCost;
	 */
	public function buildForm(FormBuilderInterface $builder, array $options) {
		// What a workshop recorded was done there, whoever corrects it.
		if ($options ['recordedBy'] === null) {
			$builder->add ( 'workshop', EntityType::class, [ 
					'class' => Workshop::class,
					'choice_label' => 'name',
					'expanded' => false,
					'multiple' => false,
					'label' => 'label.workshop.workshop',
					// Whoever does it at home has nothing to choose.
					'required' => false,
					'placeholder' => 'label.workshop.none',
					'query_builder' => function (WorkshopRepository $repository) use ($options) {
						$qb = $repository->createQueryBuilder ( 'w' );
						$qb->leftJoin ( 'w.clients', 'wc' )->where ( $qb->expr ()->eq ( 'wc.id', '?1' ) )->setParameter ( '1', $options ["user"] );
						// The workshop an entry was recorded at stays on offer when it is corrected.
						if ($options ['workshop'] instanceof Workshop) {
							$qb->orWhere ( $qb->expr ()->eq ( 'w.id', '?2' ) )->setParameter ( '2', $options ['workshop']->getId (), 'uuid' );
						}
						return $qb->orderBy ( 'w.name' );
					}
			] );
		}

		// No vehicle to choose: a new entry is made on the page of one, and a correction stays with it.
		$builder->add ( 'date', DayType::class, [
				'label' => 'label.date'
		] )->add ( 'odometer', NumberType::class, [ 
				'label' => 'label.odometer',
				'attr' => [ 
						'min' => 0,
						'step' => 1,
						'inputmode' => 'numeric',
						'placeholder' => '0'
				]
		] )->add ( 'spentTime', NumberType::class, [ 
				'label' => 'label.spentTime',
				'required' => false,
				'attr' => [ 
						'min' => 0,
						'step' => '0.25',
						'inputmode' => 'decimal',
						'placeholder' => '0.00'
				]
		] )->add ( 'unspecifiedCosts', NumberType::class, [ 
				'label' => 'label.unspecifiedCosts',
				'required' => false,
				'scale' => 2,
				'attr' => [ 
						'min' => 0,
						'step' => '0.01',
						'inputmode' => 'decimal',
						'placeholder' => '0.00'
				]
		] )->add ( 'maintenanceTaskCommands', CollectionType::class, [ 
				'entry_type' => MaintenanceTaskType::class,
				'allow_add' => true,
				'allow_delete' => true,
				'label' => 'label.maintenanceTask',
				'by_reference' => false
		] )->add ( 'comment', TextareaType::class, [
				'label' => 'label.comment',
				'required' => false,
				'attr' => [
						'rows' => 2,
						'maxlength' => 2048
				]
		] );

		// On a service that is recorded already, its page is where receipts are added and deleted.
		if ($options ['receipts'])
			$builder->add ( 'receipts', ReceiptFilesType::class );
	}
	public function configureOptions(OptionsResolver $resolver) {
		$resolver->setDefaults ( array (
				'data_class' => CreateMaintenanceCommand::class,
				'user' => User::class,
				'workshop' => null,
				'recordedBy' => null,
				'receipts' => false
		) );
	}
}
