<?php
namespace App\Form\Reminder;

use App\Entity\Bike\Bike;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderCommand;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use App\Form\Type\DateTimePickerType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * What a reminder says. Bound to a ReminderCommand.
 */
class ReminderType extends AbstractType
{
    /** Suggestions for the title, as translation keys. Anything else can be typed. */
    public const SUGGESTED_TITLES = [
        'label.reminderPreset.registration',
        'label.reminderPreset.inspection',
        'label.reminderPreset.insurance',
        'label.reminderPreset.vignette',
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('bike', EntityType::class, [
            'class' => Bike::class,
            'choices' => $options['bikes'],
            'choice_label' => static fn (Bike $bike): string => (string) $bike->getName(),
            'choice_translation_domain' => false,
            'label' => 'label.vehicle',
            'placeholder' => count($options['bikes']) === 1 ? false : 'label.chooseVehicle',
            'constraints' => [new NotNull(['message' => 'reminder.vehicle_required'])],
        ])->add('title', TextType::class, [
            'label' => 'label.reminderTitle',
            'help' => 'help.reminder.title',
            'constraints' => [new NotBlank(), new Length(['max' => 255])],
            'attr' => ['list' => 'reminder-titles', 'autocomplete' => 'off', 'maxlength' => 255],
        ])->add('dueDate', DateType::class, [
            'label' => 'label.dueOn',
            'widget' => 'single_text',
            // Typed and shown as 31. 12. 2026, with the app's own calendar instead of the browser's.
            'html5' => false,
            'format' => DateTimePickerType::FORMAT,
            'attr' => ['class' => 'js-date-picker', 'placeholder' => DateTimePickerType::PLACEHOLDER, 'autocomplete' => 'off'],
            'invalid_message' => 'reminder.date_invalid',
            'input' => 'datetime_immutable',
            'required' => false,
        ])->add('dueOdometer', IntegerType::class, [
            'label' => 'label.dueAtOdometer',
            'required' => false,
            'help' => 'help.reminder.due',
            'constraints' => [new Range(['min' => 0, 'max' => Reminder::MAX_ODOMETER])],
            'attr' => ['min' => 0, 'inputmode' => 'numeric'],
        ])->add('repeatEvery', IntegerType::class, [
            'label' => 'label.repeatEvery',
            'required' => false,
            'help' => 'help.reminder.repeat',
            'constraints' => [new Range(['min' => 0, 'max' => Reminder::MAX_REPEAT_MONTHS])],
            'attr' => ['min' => 0, 'inputmode' => 'numeric'],
        ])->add('repeatUnit', ChoiceType::class, [
            'label' => 'label.repeatUnit',
            'choices' => [
                'label.unit.years' => Reminder::UNIT_YEARS,
                'label.unit.months' => Reminder::UNIT_MONTHS,
            ],
        ])->add('warnDays', IntegerType::class, [
            'label' => 'label.warnDays',
            'help' => 'help.reminder.warnDays',
            'constraints' => [new NotBlank(), new Range(['min' => 0, 'max' => Reminder::MAX_WARN_DAYS])],
            'attr' => ['min' => 0, 'max' => Reminder::MAX_WARN_DAYS, 'inputmode' => 'numeric'],
        ])->add('notes', TextareaType::class, [
            'label' => 'label.planNotes',
            'required' => false,
            'constraints' => [new Length(['max' => Reminder::MAX_NOTES])],
            'attr' => ['rows' => 2, 'maxlength' => Reminder::MAX_NOTES],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ReminderCommand::class,
            'bikes' => [],
            'constraints' => [new Callback([self::class, 'validateDue'])],
        ]);
        $resolver->setAllowedTypes('bikes', 'array');
    }

    /**
     * A reminder is due on a date, at an odometer reading, or both; one that
     * repeats needs a date to repeat from.
     */
    public static function validateDue(?ReminderCommand $command, ExecutionContextInterface $context): void
    {
        if ($command === null) {
            return;
        }

        if ($command->dueDate === null && ($command->dueOdometer === null || $command->dueOdometer === '')) {
            $context->buildViolation('reminder.due_required')->atPath('dueDate')->addViolation();

            return;
        }

        $repeatMonths = $command->repeatMonths();
        if ($repeatMonths !== null && $command->dueDate === null) {
            $context->buildViolation('reminder.repeat_needs_date')->atPath('repeatEvery')->addViolation();
        }
        if ($repeatMonths !== null && $repeatMonths > Reminder::MAX_REPEAT_MONTHS) {
            $context->buildViolation('reminder.repeat_too_long')->atPath('repeatEvery')->addViolation();
        }
    }
}
