<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Symfony\Command;

use App\Application\CommandBusInterface;
use App\Application\DateUtilsInterface;
use App\Application\User\Command\DeleteUserCommand;
use App\Application\User\Command\Mail\SendAccountDeletionWarningEmailCommand;
use App\Application\User\Command\WarnInactiveUserBeforeDeletionCommand;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Domain\User\Token;
use App\Domain\User\User;
use App\Infrastructure\Symfony\Command\ProcessInactiveAccountsCommand;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class ProcessInactiveAccountsCommandTest extends TestCase
{
    public function testExecuteLogsErrorsAndContinuesOnFailure(): void
    {
        $now = new \DateTimeImmutable('2023-06-09');
        $failingDeletedUser = (new User('a1111111-1111-1111-1111-111111111111'))->setEmail('delete-ko@example.com')->setFullName('Delete KO');
        $deletedUser = (new User('a2222222-2222-2222-2222-222222222222'))->setEmail('delete-ok@example.com')->setFullName('Delete OK');
        $failingWarnedUser = (new User('b1111111-1111-1111-1111-111111111111'))->setEmail('warn-ko@example.com')->setFullName('Warn KO');
        $warnedUser = (new User('b2222222-2222-2222-2222-222222222222'))->setEmail('warn-ok@example.com')->setFullName('Warn OK');

        $dateUtils = $this->createMock(DateUtilsInterface::class);
        $dateUtils->method('getNow')->willReturn($now);

        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository
            ->expects(self::once())
            ->method('findInactiveUsersToDelete')
            ->with(new \DateTimeImmutable('2023-05-09'))
            ->willReturn([$failingDeletedUser, $deletedUser]);
        $userRepository
            ->expects(self::once())
            ->method('findInactiveUsersToWarnBeforeDeletion')
            ->with(new \DateTimeImmutable('2020-07-09'))
            ->willReturn([$failingWarnedUser, $warnedUser]);

        $token = $this->createMock(Token::class);
        $token->method('getToken')->willReturn('keepToken');

        $commandBus = $this->createMock(CommandBusInterface::class);
        $commandBus
            ->expects(self::exactly(4))
            ->method('handle')
            ->willReturnCallback(function (object $command) use ($failingDeletedUser, $failingWarnedUser, $token) {
                if ($command instanceof DeleteUserCommand && $command->user === $failingDeletedUser) {
                    throw new \RuntimeException('Delete failure');
                }

                if ($command instanceof WarnInactiveUserBeforeDeletionCommand) {
                    if ($command->user === $failingWarnedUser) {
                        throw new \RuntimeException('Warn failure');
                    }

                    return $token;
                }

                return null;
            });
        $commandBus
            ->expects(self::once())
            ->method('dispatchAsync')
            ->with(new SendAccountDeletionWarningEmailCommand('warn-ok@example.com', 'Warn OK', 'keepToken', new \DateTimeImmutable('2023-07-09')));

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::exactly(2))
            ->method('error')
            ->willReturnCallback(fn (string $message, array $context) => match ($context['userUuid']) {
                'a1111111-1111-1111-1111-111111111111' => $this->assertSame(['Échec de la suppression d\'un compte inactif', 'Delete failure'], [$message, $context['error']]),
                'b1111111-1111-1111-1111-111111111111' => $this->assertSame(['Échec de l\'avertissement de suppression d\'un compte inactif', 'Warn failure'], [$message, $context['error']]),
            });

        $commandTester = new CommandTester(new ProcessInactiveAccountsCommand($userRepository, $commandBus, $dateUtils, $logger));
        $commandTester->execute([]);

        $commandTester->assertCommandIsSuccessful();
        $display = $commandTester->getDisplay();
        $this->assertStringNotContainsString('delete-ko@example.com', $display);
        $this->assertStringNotContainsString('warn-ko@example.com', $display);
        $this->assertStringContainsString('Compte supprimé : delete-ok@example.com', $display);
        $this->assertStringContainsString('Avertissement de suppression envoyé à warn-ok@example.com', $display);
        $this->assertStringContainsString('1 compte(s) supprimé(s), 1 utilisateur(s) averti(s).', $display);
    }
}
