<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\User\Command;

use App\Application\DateUtilsInterface;
use App\Application\User\Command\KeepAccountCommand;
use App\Application\User\Command\KeepAccountCommandHandler;
use App\Domain\User\Enum\TokenTypeEnum;
use App\Domain\User\Exception\TokenExpiredException;
use App\Domain\User\Exception\TokenNotFoundException;
use App\Domain\User\Repository\TokenRepositoryInterface;
use App\Domain\User\Specification\IsTokenExpired;
use App\Domain\User\Token;
use App\Domain\User\User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class KeepAccountCommandHandlerTest extends TestCase
{
    private MockObject $tokenRepository;
    private MockObject $isTokenExpired;
    private MockObject $dateUtils;
    private KeepAccountCommandHandler $handler;

    public function setUp(): void
    {
        $this->tokenRepository = $this->createMock(TokenRepositoryInterface::class);
        $this->isTokenExpired = $this->createMock(IsTokenExpired::class);
        $this->dateUtils = $this->createMock(DateUtilsInterface::class);
        $this->handler = new KeepAccountCommandHandler($this->tokenRepository, $this->isTokenExpired, $this->dateUtils);
    }

    private function mockToken(?\DateTimeInterface $usedAt = null): Token
    {
        $user = (new User('0b507871-8b5e-4575-b297-a630310fc06e'))
            ->setAccountDeletionWarningSentAt(new \DateTimeImmutable('2026-12-01'));
        $token = new Token(
            'ed81607d-476c-4e52-a234-90fddf3ba550',
            'myToken',
            TokenTypeEnum::KEEP_ACCOUNT->value,
            $user,
            new \DateTimeImmutable('2026-12-01'),
            new \DateTimeImmutable('2027-01-01'),
            $usedAt,
        );

        $this->tokenRepository
            ->expects(self::once())
            ->method('findOneByTokenAndType')
            ->with('myToken', TokenTypeEnum::KEEP_ACCOUNT->value)
            ->willReturn($token);

        return $token;
    }

    public function testKeepAccount(): void
    {
        $now = new \DateTimeImmutable('2026-12-18');
        $this->dateUtils->method('getNow')->willReturn($now);
        $token = $this->mockToken();
        $this->isTokenExpired->method('isSatisfiedBy')->willReturn(false);

        ($this->handler)(new KeepAccountCommand('myToken'));

        $this->assertSame($now, $token->getUsedAt());
        $this->assertSame($now, $token->getUser()->getAccountRetentionConfirmedAt());
        $this->assertNull($token->getUser()->getAccountDeletionWarningSentAt());
    }

    public function testAlreadyUsedTokenIsIgnored(): void
    {
        $usedAt = new \DateTimeImmutable('2026-12-10');
        $token = $this->mockToken($usedAt);
        $this->dateUtils->expects(self::never())->method('getNow');

        ($this->handler)(new KeepAccountCommand('myToken'));

        $this->assertSame($usedAt, $token->getUsedAt());
        $this->assertNull($token->getUser()->getAccountRetentionConfirmedAt());
    }

    public function testExpiredToken(): void
    {
        $this->expectException(TokenExpiredException::class);
        $this->mockToken();
        $this->isTokenExpired->method('isSatisfiedBy')->willReturn(true);

        ($this->handler)(new KeepAccountCommand('myToken'));
    }

    public function testTokenNotFound(): void
    {
        $this->expectException(TokenNotFoundException::class);
        $this->tokenRepository->method('findOneByTokenAndType')->willReturn(null);

        ($this->handler)(new KeepAccountCommand('myToken'));
    }
}
