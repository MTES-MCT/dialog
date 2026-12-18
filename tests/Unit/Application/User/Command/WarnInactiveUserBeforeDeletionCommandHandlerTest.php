<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\User\Command;

use App\Application\DateUtilsInterface;
use App\Application\IdFactoryInterface;
use App\Application\User\Command\WarnInactiveUserBeforeDeletionCommand;
use App\Application\User\Command\WarnInactiveUserBeforeDeletionCommandHandler;
use App\Domain\User\Enum\TokenTypeEnum;
use App\Domain\User\Repository\TokenRepositoryInterface;
use App\Domain\User\Token;
use App\Domain\User\TokenGenerator;
use App\Domain\User\User;
use PHPUnit\Framework\TestCase;

final class WarnInactiveUserBeforeDeletionCommandHandlerTest extends TestCase
{
    public function testWarn(): void
    {
        $now = new \DateTimeImmutable('2026-12-18 10:00:00');
        $deletionDate = new \DateTimeImmutable('2027-01-18 10:00:00');
        $user = new User('0b507871-8b5e-4575-b297-a630310fc06e');

        $dateUtils = $this->createMock(DateUtilsInterface::class);
        $dateUtils->method('getNow')->willReturn($now);
        $idFactory = $this->createMock(IdFactoryInterface::class);
        $idFactory->method('make')->willReturn('ed81607d-476c-4e52-a234-90fddf3ba550');
        $tokenGenerator = $this->createMock(TokenGenerator::class);
        $tokenGenerator->method('generate')->willReturn('myToken');

        $expectedToken = new Token(
            uuid: 'ed81607d-476c-4e52-a234-90fddf3ba550',
            token: 'myToken',
            type: TokenTypeEnum::KEEP_ACCOUNT->value,
            user: $user,
            createdAt: $now,
            expirationDate: $deletionDate,
        );

        $tokenRepository = $this->createMock(TokenRepositoryInterface::class);
        $tokenRepository
            ->expects(self::once())
            ->method('add')
            ->with($this->equalTo($expectedToken))
            ->willReturn($expectedToken);

        $handler = new WarnInactiveUserBeforeDeletionCommandHandler($idFactory, $tokenRepository, $tokenGenerator, $dateUtils);

        $this->assertSame($expectedToken, $handler(new WarnInactiveUserBeforeDeletionCommand($user, $deletionDate)));
        $this->assertSame($now, $user->getAccountDeletionWarningSentAt());
    }
}
