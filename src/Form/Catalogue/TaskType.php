<?php
namespace App\Form\Catalogue;

use App\Catalogue\LocalizedCatalogue;
use App\Entity\Component\Component;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Component, name, translations and description of a task. Bound to a Create-
 * or UpdateTaskCommand.
 */
class TaskType extends AbstractType
{
    public function __construct(private string $locales, private LocalizedCatalogue $catalogue)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('component', EntityType::class, [
            'class' => Component::class,
            'choices' => $this->catalogue->getSortedComponents(),
            'choice_label' => fn (Component $component): string => $this->catalogue->name($component),
            'choice_translation_domain' => false,
            'label' => 'label.part',
            'required' => false,
            'placeholder' => 'label.generalTasks',
            'help' => 'help.catalogue.taskComponent',
        ])->add('name', TextType::class, [
            'label' => 'label.name',
            'help' => 'help.catalogue.name',
            'constraints' => [new NotBlank(), new Length(['max' => 255])],
        ]);

        TranslationFields::add($builder, $this->locales);

        $builder->add('description', TextareaType::class, [
            'label' => 'label.description',
            'required' => false,
            'help' => 'help.catalogue.taskDescription',
            'constraints' => [new Length(['max' => 1024])],
            'attr' => ['rows' => 3],
        ]);
    }
}
