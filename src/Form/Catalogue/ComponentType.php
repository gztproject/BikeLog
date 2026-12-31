<?php
namespace App\Form\Catalogue;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Name and translations of a component. Bound to a Create- or
 * UpdateComponentCommand.
 */
class ComponentType extends AbstractType
{
    public function __construct(private string $locales)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => 'label.name',
            'help' => 'help.catalogue.name',
            'constraints' => [new NotBlank(), new Length(['max' => 255])],
        ]);

        TranslationFields::add($builder, $this->locales);
    }
}
