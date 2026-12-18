<?php

declare(strict_types=1);

namespace App\Application\User\Command\Mail;

use App\Application\MailerInterface;
use App\Domain\Mail;

final readonly class SendAccountDeletionWarningEmailCommandHandler
{
    public function __construct(
        private MailerInterface $mailer,
    ) {
    }

    public function __invoke(SendAccountDeletionWarningEmailCommand $command): void
    {
        $this->mailer->send(
            new Mail(
                from: null,
                address: $command->email,
                subject: 'account_deletion_warning.subject',
                template: 'email/user/account_deletion_warning.html.twig',
                payload: [
                    'fullName' => $command->fullName,
                    'token' => $command->token,
                    'deletionDate' => $command->deletionDate,
                ],
            ),
        );
    }
}
