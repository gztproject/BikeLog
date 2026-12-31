<?php
namespace App\Form\Reminder;

use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderDoneCommand;
use App\Entity\Reminder\ReminderEvent;
use Symfony\Component\Form\AbstractType;
use App\Form\Type\DateTimePickerType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * "Done": the day, the cost and when it is due next. Bound to a
 * ReminderDoneCommand.
 */
class ReminderDoneType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('date', DateType::class, [
            'label' => 'label.doneOn',
            'widget' => 'single_text',
            // Typed and shown as 31. 12. 2026, with the app's own calendar instead of the browser's.
            'html5' => false,
            'format' => DateTimePickerType::FORMAT,
            'attr' => ['class' => 'js-date-picker', 'placeholder' => DateTimePickerType::PLACEHOLDER, 'autocomplete' => 'off'],
            'invalid_message' => 'reminder.date_invalid',
            'input' => 'datetime_immutable',
            'constraints' => [new NotNull(['message' => 'reminder.done_date_required'])],
        ])->add('cost', NumberType::class, [
            'label' => 'label.costEur',
            'required' => false,
            'html5' => true,
            'scale' => 2,
            'help' => 'help.reminder.cost',
            'constraints' => [new Range(['min' => 0, 'max' => ReminderEvent::MAX_COST])],
            'attr' => ['min' => 0, 'step' => '0.01', 'inputmode' => 'decimal'],
        ])->add('odometer', IntegerType::class, [
            'label' => 'label.odometer',
            'required' => false,
            'constraints' => [new Range(['min' => 0, 'max' => Reminder::MAX_ODOMETER])],
            'attr' => ['min' => 0, 'inputmode' => 'numeric'],
        ])->add('notes', TextareaType::class, [
            'label' => 'label.planNotes',
            'required' => false,
            'constraints' => [new Length(['max' => Reminder::MAX_NOTES])],
            'attr' => ['rows' => 2, 'maxlength' => Reminder::MAX_NOTES],
        ])->add('nextDueDate', DateType::class, [
            'label' => 'label.nextDueOn',
            'widget' => 'single_text',
            // Typed and shown as 31. 12. 2026, with the app's own calendar instead of the browser's.
            'html5' => false,
            'format' => DateTimePickerType::FORMAT,
            'attr' => ['class' => 'js-date-picker', 'placeholder' => DateTimePickerType::PLACEHOLDER, 'autocomplete' => 'off'],
            'invalid_message' => 'reminder.date_invalid',
            'input' => 'datetime_immutable',
            'required' => false,
            'help' => 'help.reminder.next',
        ])->add('nextDueOdometer', IntegerType::class, [
            'label' => 'label.nextDueAtOdometer',
            'required' => false,
            'constraints' => [new Range(['min' => 0, 'max' => Reminder::MAX_ODOMETER])],
            'attr' => ['min' => 0, 'inputmode' => 'numeric'],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ReminderDoneCommand::class,
            'constraints' => [new Callback([self::class, 'validateNext'])],
        ]);
    }

    /**
     * The next date lies after the day it was done.
     */
    public static function validateNext(?ReminderDoneCommand $command, ExecutionContextInterface $context): void
    {
        if ($command === null || $command->date === null || $command->nextDueDate === null) {
            return;
        }

        if ($command->nextDueDate->format('Y-m-d') <= $command->date->format('Y-m-d')) {
            $context->buildViolation('reminder.next_before_done')->atPath('nextDueDate')->addViolation();
        }
    }
}
