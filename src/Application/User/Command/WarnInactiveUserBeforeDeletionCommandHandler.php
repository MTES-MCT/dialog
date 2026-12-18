<?php

declare(strict_types=1);

namespace App\Application\User\Command;

use App\Application\DateUtilsInterface;
use App\Application\IdFactoryInterface;
use App\Domain\User\Enum\TokenTypeEnum;
use App\Domain\User\Repository\TokenRepositoryInterface;
use App\Domain\User\Token;
use App\Domain\User\TokenGenerator;

/**
 * Marque l'utilisateur comme averti de la suppression prochaine de son compte et crée le jeton
 * lui permettant de demander la conservation de son compte jusqu'à la date de suppression.
 */
final readonly class WarnInactiveUserBeforeDeletionCommandHandler
{
    public function __construct(
        private IdFactoryInterface $idFactory,
        private TokenRepositoryInterface $tokenRepository,
        private TokenGenerator $tokenGenerator,
        private DateUtilsInterface $dateUtils,
    ) {
    }

    public function __invoke(WarnInactiveUserBeforeDeletionCommand $command): Token
    {
        $now = $this->dateUtils->getNow();
        $command->user->setAccountDeletionWarningSentAt($now);

        return $this->tokenRepository->add(
            new Token(
                uuid: $this->idFactory->make(),
                token: $this->tokenGenerator->generate(),
                type: TokenTypeEnum::KEEP_ACCOUNT->value,
                user: $command->user,
                createdAt: $now,
                expirationDate: $command->deletionDate,
            ),
        );
    }
}
