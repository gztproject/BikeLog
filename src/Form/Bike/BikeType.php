<?php

namespace App\Form\Bike;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use App\Bike\VehicleColour;
use App\Entity\Bike\Bike;
use App\Entity\Bike\CreateBikeCommand;
use App\Entity\Model\Model;
use App\Form\Type\DateTimePickerType;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class BikeType extends AbstractType {
	/**
	 * public $nickname;
	 * public $purchasePrice;
	 * public $year;
	 * public $vin;
	 *
	 * @param FormBuilderInterface $builder
	 * @param array $options
	 */
	public function buildForm(FormBuilderInterface $builder, array $options) {
		$builder->add ( 'nickname', TextType::class, [
				'label' => 'label.nickname',
				// The model names it too; validateName() wants one of the two.
				'required' => false,
				'help' => 'help.bike.nickname'
		] )->add ( 'purchaseDate', DateTimePickerType::class, [
				'label' => 'label.purchaseDate',
				'widget' => 'single_text',
				'format' => DateTimePickerType::FORMAT,
				// prevents rendering it as type="date", to avoid HTML5 date pickers
				'html5' => false,
				'attr' => [
						'placeholder' => DateTimePickerType::PLACEHOLDER,
						'autocomplete' => 'off'
				]
		] )->add ( 'vin', TextType::class, [ 
				'label' => 'label.vin',
				'required' => false,
				'attr' => [
						'maxlength' => 17,
						'placeholder' => 'JH2SC59A17M012345'
				]
		] )->add ( 'purchasePrice', NumberType::class, [
				'label' => 'label.purchasePrice',
				'scale' => 2,
				'attr' => [
						'min' => 0,
						'step' => '0.01',
						'inputmode' => 'decimal',
						'placeholder' => '0.00'
				]
		] )->add ( 'purchaseOdometer', NumberType::class, [
				'label' => 'label.purchaseOdometer',
				'attr' => [
						'min' => 0,
						'step' => 1,
						'inputmode' => 'numeric',
						'placeholder' => '0'
				]
		] )->add ( 'year', NumberType::class, [
				'label' => 'label.year',
				'attr' => [
						'min' => 1900,
						'max' => (int) date('Y') + 1,
						'step' => 1,
						'inputmode' => 'numeric',
						'placeholder' => date('Y')
				]
		] )->add ( 'kind', ChoiceType::class, [
				'label' => 'label.vehicleKind',
				'choices' => [
						'label.kind.motorcycle' => Bike::KIND_MOTORCYCLE,
						'label.kind.car' => Bike::KIND_CAR
				]
		] )->add ( 'model', EntityType::class, [
				'label' => 'label.model',
				'class' => Model::class,
				'query_builder' => static fn ($repository) => $repository->createQueryBuilder ( 'm' )->join ( 'm.manufacturer', 'mf' )->addSelect ( 'mf' )->orderBy ( 'mf.name', 'ASC' )->addOrderBy ( 'm.name', 'ASC' ),
				'choice_label' => static fn (Model $model): string => trim ( $model->getName () . ' ' . $model->getAlterName () ),
				'group_by' => static fn (Model $model): string => $model->getManufacturer ()->getName (),
				'choice_translation_domain' => false,
				// A vehicle kept only for its fuel log needs no model and no service plan.
				'required' => false,
				'placeholder' => 'label.noModel',
				'help' => 'help.bike.model',
				'expanded' => false,
				'multiple' => false
		] )->add ( 'fuelTanksize', NumberType::class, [
				'label' => 'label.fuelTankSize',
				'required' => false,
				'attr' => [
						'min' => 0,
						'step' => '0.1',
						'inputmode' => 'decimal',
						'placeholder' => '0.0'
				]
		] )
		->add ( 'colour', ChoiceType::class, [
				'label' => 'label.colour.colour',
				'choices' => array_combine ( array_map ( static fn (string $name): string => 'label.colour.' . $name, VehicleColour::NAMES ), array_keys ( VehicleColour::NAMES ) ),
				'expanded' => true
		] )
		->add('picture', FileType::class, [
				'label' => 'label.picture',
				'mapped' => false,
				'required' => false,
				'attr' => [
						'accept' => 'image/png,image/jpeg'
				],
				'constraints' => [
						new File([
								'maxSize' => '4M',
								'mimeTypes' => [
										'image/png',
										'image/jpeg'
								],
								'mimeTypesMessage' => 'message.invalid_image',
						])
				],
		]);
	}
	public function configureOptions(OptionsResolver $resolver) {
		$resolver->setDefaults ( array (
				'data_class' => CreateBikeCommand::class,
				'constraints' => [
						new Callback ( [ self::class, 'validateName' ] )
				]
		) );
	}

	/**
	 * A vehicle is shown under its nickname, or under the name of its model. One of the two has to be there.
	 */
	public static function validateName(?CreateBikeCommand $command, ExecutionContextInterface $context): void {
		if ($command === null || $command->model !== null || trim ( ( string ) $command->nickname ) !== '')
			return;

		$context->buildViolation ( 'bike.name_required' )->atPath ( 'nickname' )->addViolation ();
	}
}
