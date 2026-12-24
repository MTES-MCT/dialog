<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\User\Command\Mail;

use App\Application\MailerInterface;
use App\Application\User\Command\Mail\SendAccountDeletionWarningEmailCommand;
use App\Application\User\Command\Mail\SendAccountDeletionWarningEmailCommandHandler;
use App\Domain\Mail;
use PHPUnit\Framework\TestCase;

final class SendAccountDeletionWarningEmailCommandHandlerTest extends TestCase
{
    public function testSend(): void
    {
        $deletionDate = new \DateTimeImmutable('2027-01-18');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer
            ->expects(self::once())
            ->method('send')
            ->with(
                $this->equalTo(
                    new Mail(
                        from: null,
                        address: 'antoine@fairness.coop',
                        subject: 'account_deletion_warning.subject',
                        template: 'email/user/account_deletion_warning.html.twig',
                        payload: [
                            'fullName' => 'Antoine',
                            'token' => 'myToken',
                            'deletionDate' => $deletionDate,
                        ],
                    ),
                ),
            );

        $handler = new SendAccountDeletionWarningEmailCommandHandler($mailer);
        $handler(new SendAccountDeletionWarningEmailCommand('antoine@fairness.coop', 'Antoine', 'myToken', $deletionDate));
    }
}
