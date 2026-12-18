<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\Command;

use App\Application\CommandBusInterface;
use App\Application\DateUtilsInterface;
use App\Application\User\Command\DeleteUserCommand;
use App\Application\User\Command\Mail\SendAccountDeletionWarningEmailCommand;
use App\Application\User\Command\WarnInactiveUserBeforeDeletionCommand;
use App\Domain\User\Repository\UserRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Conformément à la politique de confidentialité, les comptes sont conservés 3 ans à partir de la dernière connexion :
 * un mail d'avertissement est envoyé un mois avant cette échéance, puis le compte est supprimé un mois plus tard
 * si l'utilisateur ne s'est pas reconnecté ni n'a demandé à conserver son compte.
 */
#[AsCommand(
    name: 'app:user:process-inactive-accounts',
    description: 'Avertit puis supprime les comptes utilisateurs inactifs depuis 3 ans',
)]
class ProcessInactiveAccountsCommand extends Command
{
    private const WARNING_AFTER_INACTIVITY = '-35 months';
    private const DELETION_DELAY_AFTER_WARNING = '1 month';

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private CommandBusInterface $commandBus,
        private DateUtilsInterface $dateUtils,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Affiche les comptes concernés sans envoyer d\'email ni supprimer de compte',
        );
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $now = $this->dateUtils->getNow();

        // Les suppressions sont traitées en premier pour ne pas supprimer un compte averti lors de la même exécution.
        $deletedCount = $this->deleteWarnedUsers($now, $dryRun, $output);
        $warnedCount = $this->warnInactiveUsers($now, $dryRun, $output);

        $output->writeln(\sprintf('%d compte(s) supprimé(s), %d utilisateur(s) averti(s).', $deletedCount, $warnedCount));

        return Command::SUCCESS;
    }

    private function deleteWarnedUsers(\DateTimeImmutable $now, bool $dryRun, OutputInterface $output): int
    {
        $count = 0;
        $users = $this->userRepository->findInactiveUsersToDelete($now->modify('-' . self::DELETION_DELAY_AFTER_WARNING));

        foreach ($users as $user) {
            $uuid = $user->getUuid();
            $email = $user->getEmail();

            try {
                if (!$dryRun) {
                    $this->commandBus->handle(new DeleteUserCommand($user));
                    $this->logger->info('Compte inactif supprimé', ['userUuid' => $uuid]);
                }
                $output->writeln(\sprintf('Compte supprimé : %s', $email));
                ++$count;
            } catch (\Throwable $e) {
                $this->logger->error('Échec de la suppression d\'un compte inactif', [
                    'userUuid' => $uuid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $count;
    }

    private function warnInactiveUsers(\DateTimeImmutable $now, bool $dryRun, OutputInterface $output): int
    {
        $count = 0;
        $deletionDate = $now->modify('+' . self::DELETION_DELAY_AFTER_WARNING);
        $users = $this->userRepository->findInactiveUsersToWarnBeforeDeletion($now->modify(self::WARNING_AFTER_INACTIVITY));

        foreach ($users as $user) {
            try {
                if (!$dryRun) {
                    $token = $this->commandBus->handle(new WarnInactiveUserBeforeDeletionCommand($user, $deletionDate));
                    $this->commandBus->dispatchAsync(
                        new SendAccountDeletionWarningEmailCommand(
                            $user->getEmail(),
                            $user->getFullName(),
                            $token->getToken(),
                            $deletionDate,
                        ),
                    );
                }
                $output->writeln(\sprintf('Avertissement de suppression envoyé à %s', $user->getEmail()));
                ++$count;
            } catch (\Throwable $e) {
                $this->logger->error('Échec de l\'avertissement de suppression d\'un compte inactif', [
                    'userUuid' => $user->getUuid(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $count;
    }
}
