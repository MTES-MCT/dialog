<?php

declare(strict_types=1);

namespace App\Application\User\Command;

use App\Application\CommandInterface;
use App\Domain\User\User;

final readonly class WarnInactiveUserBeforeDeletionCommand implements CommandInterface
{
    public function __construct(
        public User $user,
        public \DateTimeInterface $deletionDate,
    ) {
    }
}
