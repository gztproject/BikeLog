<?php
namespace App\Form\Model;

use App\Entity\Manufacturer\Manufacturer;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class NewModelType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('manufacturer', EntityType::class, [
            'class' => Manufacturer::class,
            'choice_label' => 'name',
            'query_builder' => static fn ($repository) => $repository->createQueryBuilder('m')->orderBy('m.name', 'ASC'),
            'label' => 'label.manufacturer',
            'required' => false,
            'placeholder' => 'label.newManufacturer',
        ])->add('manufacturerName', TextType::class, [
            'label' => 'label.newManufacturerName',
            'required' => false,
            'help' => 'help.model.newManufacturer',
        ])->add('name', TextType::class, [
            'label' => 'label.modelName',
            'attr' => ['placeholder' => 'XV535'],
        ])->add('alterName', TextType::class, [
            'label' => 'label.alterName',
            'required' => false,
            'empty_data' => '',
            'attr' => ['placeholder' => 'Virago'],
        ])->add('displacement', IntegerType::class, [
            'label' => 'label.displacement',
            'required' => false,
            'attr' => ['min' => 0, 'inputmode' => 'numeric'],
        ])->add('yearFrom', IntegerType::class, [
            'label' => 'label.yearFrom',
            'required' => false,
            'attr' => ['inputmode' => 'numeric'],
        ])->add('yearTo', IntegerType::class, [
            'label' => 'label.yearTo',
            'required' => false,
            'attr' => ['inputmode' => 'numeric'],
        ])->add('fuelTankSize', NumberType::class, [
            'label' => 'label.fuelTankSize',
            'required' => false,
            'attr' => ['min' => 0, 'step' => '0.1', 'inputmode' => 'decimal'],
        ])->add('planSource', ChoiceType::class, [
            'label' => 'label.planSource',
            'choices' => $options['plan_sources'],
            'choice_translation_domain' => false,
            'required' => false,
            'placeholder' => 'label.planSourceEmpty',
            'help' => 'help.model.planSource',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => NewModelData::class,
            // Group label => [choice label => "template:<key>" or "model:<id>"]
            'plan_sources' => [],
        ]);
    }
}
