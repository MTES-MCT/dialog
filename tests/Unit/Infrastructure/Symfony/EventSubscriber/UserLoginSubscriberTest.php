<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Symfony\EventSubscriber;

use App\Application\CommandBusInterface;
use App\Application\User\Command\MarkUserAsLoggedInCommand;
use App\Infrastructure\Security\User\AbstractAuthenticatedUser;
use App\Infrastructure\Symfony\EventSubscriber\UserLoginSubscriber;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class UserLoginSubscriberTest extends TestCase
{
    private MockObject|CommandBusInterface $commandBus;
    private UserLoginSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->commandBus = $this->createMock(CommandBusInterface::class);
        $this->subscriber = new UserLoginSubscriber($this->commandBus);
    }

    private function createEvent(UserInterface $user, string $firewallName = 'main', ?TokenInterface $token = null): LoginSuccessEvent
    {
        $passport = $this->createMock(Passport::class);
        $passport->method('getUser')->willReturn($user);

        return new LoginSuccessEvent(
            $this->createMock(AuthenticatorInterface::class),
            $passport,
            $token ?? $this->createMock(TokenInterface::class),
            new Request(),
            null,
            $firewallName,
        );
    }

    private function createAuthenticatedUser(): AbstractAuthenticatedUser
    {
        $user = $this->createMock(AbstractAuthenticatedUser::class);
        $user->method('getUuid')->willReturn('0b507871-8b5e-4575-b297-a630310fc06e');

        return $user;
    }

    public function testGetSubscribedEvents(): void
    {
        $this->assertSame([LoginSuccessEvent::class => 'onLoginSuccess'], UserLoginSubscriber::getSubscribedEvents());
    }

    public function testMarksUserAsLoggedIn(): void
    {
        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->with(new MarkUserAsLoggedInCommand('0b507871-8b5e-4575-b297-a630310fc06e'));

        $this->subscriber->onLoginSuccess($this->createEvent($this->createAuthenticatedUser()));
    }

    public function testIgnoresOtherFirewalls(): void
    {
        $this->commandBus->expects(self::never())->method('handle');

        $this->subscriber->onLoginSuccess($this->createEvent($this->createAuthenticatedUser(), 'api'));
    }

    public function testIgnoresPendingTwoFactorAuthentication(): void
    {
        $this->commandBus->expects(self::never())->method('handle');

        $this->subscriber->onLoginSuccess(
            $this->createEvent($this->createAuthenticatedUser(), 'main', $this->createMock(TwoFactorTokenInterface::class)),
        );
    }

    public function testIgnoresNonApplicationUsers(): void
    {
        $this->commandBus->expects(self::never())->method('handle');

        $this->subscriber->onLoginSuccess($this->createEvent($this->createMock(UserInterface::class)));
    }
}
