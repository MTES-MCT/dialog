<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\User\Command;

use App\Application\DateUtilsInterface;
use App\Application\User\Command\MarkUserAsLoggedInCommand;
use App\Application\User\Command\MarkUserAsLoggedInCommandHandler;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Domain\User\User;
use PHPUnit\Framework\TestCase;

final class MarkUserAsLoggedInCommandHandlerTest extends TestCase
{
    public function testMarkAsLoggedIn(): void
    {
        $now = new \DateTimeImmutable('2026-12-18 10:00:00');
        $dateUtils = $this->createMock(DateUtilsInterface::class);
        $dateUtils->method('getNow')->willReturn($now);

        $user = $this->createMock(User::class);
        $user->expects(self::once())->method('markAsLoggedIn')->with($now);

        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository
            ->expects(self::once())
            ->method('findOneByUuid')
            ->with('0b507871-8b5e-4575-b297-a630310fc06e')
            ->willReturn($user);

        $handler = new MarkUserAsLoggedInCommandHandler($userRepository, $dateUtils);
        $handler(new MarkUserAsLoggedInCommand('0b507871-8b5e-4575-b297-a630310fc06e'));
    }
}
