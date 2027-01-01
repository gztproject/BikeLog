<?php

namespace App\Form\Bike;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * The CSV file to take entries from. What is in it, App\Csv\EntryImporter says.
 */
final class ImportFileType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('file', FileType::class, [
            'label' => 'label.csvFile',
            'attr' => ['accept' => '.csv,.tsv,.txt,text/csv,text/plain'],
            'constraints' => [
                new NotNull(['message' => 'import.file_required']),
                new File(['maxSize' => '2M']),
            ],
        ]);
    }
}
