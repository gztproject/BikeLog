<?php

namespace App\Form\Type;

use App\Entity\Receipt\Receipt;
use App\Receipt\ReceiptStore;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\File;

/**
 * The field for the receipts of a service: photos or PDFs, several at once.
 * assets/js/common/photos.js makes large photos smaller before they are sent.
 */
final class ReceiptFilesType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => 'label.receipts',
            'help' => 'help.receipts',
            'mapped' => false,
            'required' => false,
            'multiple' => true,
            'attr' => [
                'accept' => implode(',', array_keys(Receipt::TYPES)),
                'data-photos' => '',
            ],
            'constraints' => [
                new Count([
                    'max' => ReceiptStore::MAX_FILES,
                    'maxMessage' => 'receipt.too_many',
                ]),
                new All([
                    new File([
                        'maxSize' => ReceiptStore::MAX_SIZE,
                        'mimeTypes' => array_keys(Receipt::TYPES),
                        'mimeTypesMessage' => 'receipt.wrong_type',
                    ]),
                ]),
            ],
        ]);
    }

    public function getParent(): string
    {
        return FileType::class;
    }
}
