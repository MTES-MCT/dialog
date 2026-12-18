<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\EventSubscriber;

use App\Application\CommandBusInterface;
use App\Application\User\Command\MarkUserAsLoggedInCommand;
use App\Infrastructure\Security\User\AbstractAuthenticatedUser;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Enregistre la date de dernière connexion, utilisée pour supprimer les comptes inactifs.
 */
final readonly class UserLoginSubscriber implements EventSubscriberInterface
{
    private const FIREWALL_NAME = 'main';

    public function __construct(
        private CommandBusInterface $commandBus,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        // Lorsque la double authentification est requise, la connexion n'est effective qu'après sa validation
        // (un second LoginSuccessEvent est alors émis).
        if ($event->getFirewallName() !== self::FIREWALL_NAME || $event->getAuthenticatedToken() instanceof TwoFactorTokenInterface) {
            return;
        }

        $user = $event->getUser();

        if (!$user instanceof AbstractAuthenticatedUser) {
            return;
        }

        $this->commandBus->handle(new MarkUserAsLoggedInCommand($user->getUuid()));
    }
}
