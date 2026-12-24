<?php

declare(strict_types=1);

namespace App\Application\User\Command;

use App\Application\DateUtilsInterface;
use App\Domain\User\Enum\TokenTypeEnum;
use App\Domain\User\Exception\TokenExpiredException;
use App\Domain\User\Exception\TokenNotFoundException;
use App\Domain\User\Repository\TokenRepositoryInterface;
use App\Domain\User\Specification\IsTokenExpired;
use App\Domain\User\Token;

final readonly class KeepAccountCommandHandler
{
    public function __construct(
        private TokenRepositoryInterface $tokenRepository,
        private IsTokenExpired $isTokenExpired,
        private DateUtilsInterface $dateUtils,
    ) {
    }

    public function __invoke(KeepAccountCommand $command): void
    {
        $token = $this->tokenRepository->findOneByTokenAndType(
            $command->token,
            TokenTypeEnum::KEEP_ACCOUNT->value,
        );

        if (!$token instanceof Token) {
            throw new TokenNotFoundException();
        }

        // Idempotent : un jeton déjà utilisé (ex : lien pré-chargé par un antivirus) ne provoque pas d'erreur.
        if ($token->isUsed()) {
            return;
        }

        if ($this->isTokenExpired->isSatisfiedBy($token)) {
            throw new TokenExpiredException();
        }

        $now = $this->dateUtils->getNow();
        $token->getUser()->confirmAccountRetention($now);
        $token->markAsUsed($now);
    }
}
