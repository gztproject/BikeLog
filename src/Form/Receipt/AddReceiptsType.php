<?php

namespace App\Form\Receipt;

use App\Form\Type\ReceiptFilesType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Adds receipts to a service that is recorded already.
 */
final class AddReceiptsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('files', ReceiptFilesType::class);
    }
}
