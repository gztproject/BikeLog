<?php

namespace App\Command;

use App\Entity\User\CreateUserCommand;
use App\Entity\User\User;
use App\Repository\User\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Accounts are made by administrators in the app, so a new install has nobody
 * who could make the first one. This asks for it on the server. The password
 * is only ever asked for, so that it ends up in no shell history.
 */
#[AsCommand(name: 'app:create-admin', description: 'Asks for a name and a password and makes an administrator.')]
final class CreateAdminCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ValidatorInterface $validator,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (! $input->isInteractive()) {
            $io->error('Run this in a terminal and without --no-interaction: it asks for a password.');

            return Command::FAILURE;
        }

        // Without a database this stops here. Asked for the first time below, it would count as a wrong username.
        $this->users->count([]);

        $account = new CreateUserCommand();
        $account->isRoleAdmin = true;
        $account->username = $io->ask('Username', null, function (?string $username): string {
            $username = $this->checked($username);
            // Deleted accounts keep their username, as they can be restored.
            if ($this->users->isUsernameTaken($username)) {
                throw new \RuntimeException('This username is already taken.');
            }

            return $username;
        });
        $account->firstName = $io->ask('First name', null, fn (?string $name): string => $this->checked($name));
        $account->lastName = $io->ask('Last name', null, fn (?string $name): string => $this->checked($name));
        $account->email = $io->ask('Email address', null, fn (?string $email): string => $this->checked($email, new Assert\Email(message: 'This is not an email address.')));
        $account->password = $this->askPassword($io);

        $this->entityManager->persist(User::madeByItself($account, $this->passwordHasher));
        $this->entityManager->flush();
        $io->success(sprintf('%s is an administrator and can sign in now.', $account->username));

        return Command::SUCCESS;
    }

    private function askPassword(SymfonyStyle $io): string
    {
        while (true) {
            $password = $io->askQuestion($this->hidden(
                sprintf('Password, at least %d characters', User::MIN_PASSWORD_LENGTH),
                fn (string $password): string => $this->checked($password, new Assert\Length(min: User::MIN_PASSWORD_LENGTH, minMessage: 'The password is too short.'))
            ));
            if ($io->askQuestion($this->hidden('The same password again')) === $password) {
                return $password;
            }
            $io->error('The two passwords are not the same.');
        }
    }

    /**
     * Spaces around a password belong to it, as on the page to sign in. What is typed is never shown.
     */
    private function hidden(string $text, ?callable $validator = null): Question
    {
        return (new Question($text))
            ->setHidden(true)
            ->setHiddenFallback(false)
            ->setTrimmable(false)
            ->setNormalizer(static fn (?string $typed): string => rtrim((string) $typed, "\r\n"))
            ->setValidator($validator ?? static fn (string $typed): string => $typed);
    }

    private function checked(?string $value, Constraint ...$constraints): string
    {
        $wrong = $this->validator->validate((string) $value, [
            new Assert\NotBlank(message: 'This cannot be empty.', normalizer: 'trim'),
            new Assert\Length(max: 255, maxMessage: 'This is too long.'),
            ...$constraints,
        ]);
        if (count($wrong) > 0) {
            throw new \RuntimeException((string) $wrong->get(0)->getMessage());
        }

        return (string) $value;
    }
}
