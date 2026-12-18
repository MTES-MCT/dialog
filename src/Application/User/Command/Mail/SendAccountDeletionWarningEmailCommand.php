<?php

declare(strict_types=1);

namespace App\Application\User\Command\Mail;

use App\Application\AsyncCommandInterface;

final readonly class SendAccountDeletionWarningEmailCommand implements AsyncCommandInterface
{
    public function __construct(
        public string $email,
        public string $fullName,
        public string $token,
        public \DateTimeInterface $deletionDate,
    ) {
    }
}
