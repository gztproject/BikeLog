<?php

namespace App\Form\Maintenance;

use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\Task\Task;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use App\Entity\Bike\Bike;
use App\Catalogue\LocalizedCatalogue;

class MaintenanceTaskType extends AbstractType {
	public function __construct(private LocalizedCatalogue $catalogue) {
	}

	public function buildForm(FormBuilderInterface $builder, array $options) {
		$builder->add ( 'task', EntityType::class, [
				'class' => Task::class,
				// One catalogue for every vehicle: anything can be logged, plan or no plan.
				'choices' => $this->catalogue->getSortedTasks (),
				'choice_label' => fn (Task $task): string => $this->catalogue->name ( $task ),
				'group_by' => fn (Task $task): string => $this->catalogue->groupName ( $task ),
				'choice_translation_domain' => false,
				'expanded' => false,
				'multiple' => false,
				'label' => false,
				'attr' => [
						'class' => 'form-control'
				]
		] )->add ( 'cost', NumberType::class, [
				'label' => false,
				'scale' => 2,
				'attr' => [
						'class' => 'costInput',
						'min' => 0,
						'step' => '0.01',
						'inputmode' => 'decimal',
						'placeholder' => '0.00'
				]
		] );
	}

	public function configureOptions(OptionsResolver $resolver) {
		$resolver->setDefaults ( array (
				'data_class' => CreateMaintenanceTaskCommand::class,
				'bike' => Bike::class
		) );
	}
}
