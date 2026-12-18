<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Fixtures;

use App\Domain\User\Enum\TokenTypeEnum;
use App\Domain\User\Token;
use App\Domain\User\User;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

final class TokenFixture extends Fixture implements DependentFixtureInterface
{
    public function load(ObjectManager $manager): void
    {
        $confirmAccountToken = new Token(
            '7b9ed5b3-cb2e-4f77-88ef-5371a98de677',
            'confirmAccountToken',
            TokenTypeEnum::CONFIRM_ACCOUNT->value,
            $this->getReference('otherOrgUser', User::class),
            new \DateTime('2025-07-26 09:00:00'),
            new \DateTime('2025-08-26 09:00:00'),
        );

        $expiredConfirmAccountToken = new Token(
            '217993a8-af4c-40ad-8afc-75d0e9415865',
            'expiredConfirmAccountToken',
            TokenTypeEnum::CONFIRM_ACCOUNT->value,
            $this->getReference('otherOrgUser', User::class),
            new \DateTime('2022-12-01 19:00:00'),
            new \DateTime('2023-01-01 19:00:00'),
        );

        $usedConfirmAccountToken = new Token(
            'e6a51b06-8283-4bdd-b8bf-3a03fd2ce2e5',
            'usedConfirmAccountToken',
            TokenTypeEnum::CONFIRM_ACCOUNT->value,
            $this->getReference('otherOrgUser', User::class),
            new \DateTime('2023-06-01 09:00:00'),
            new \DateTime('2023-07-01 09:00:00'),
            new \DateTime('2023-06-02 10:00:00'),
        );

        $forgotPasswordToken = new Token(
            '8edb17c6-9346-4e64-8a0d-bf1e4762802c',
            'forgotPasswordToken',
            TokenTypeEnum::FORGOT_PASSWORD->value,
            $this->getReference('department93User', User::class),
            new \DateTime('2025-07-26 09:00:00'),
            new \DateTime('2025-08-26 09:00:00'),
        );

        $expiredForgotPasswordToken = new Token(
            '57b8d6cc-1b7b-4204-8a38-da30359a936e',
            'expiredForgotPasswordToken',
            TokenTypeEnum::FORGOT_PASSWORD->value,
            $this->getReference('department93User', User::class),
            new \DateTime('2022-12-01 19:00:00'),
            new \DateTime('2023-01-01 19:00:00'),
        );

        $usedForgotPasswordToken = new Token(
            '5c47da4b-b3a1-4e7b-9e8c-3db5b60ff041',
            'usedForgotPasswordToken',
            TokenTypeEnum::FORGOT_PASSWORD->value,
            $this->getReference('department93User', User::class),
            new \DateTime('2023-06-01 09:00:00'),
            new \DateTime('2023-07-01 09:00:00'),
            new \DateTime('2023-06-02 10:00:00'),
        );

        $keepAccountToken = new Token(
            '0d4b8a5e-3c1f-4f0a-9b8e-6a2f1c7d9e31',
            'keepAccountToken',
            TokenTypeEnum::KEEP_ACCOUNT->value,
            $this->getReference('otherOrgUser', User::class),
            new \DateTime('2023-06-01 09:00:00'),
            new \DateTime('2023-07-01 09:00:00'),
        );

        $expiredKeepAccountToken = new Token(
            '4f6e2b1a-8d3c-4e7f-a5b9-1c2d3e4f5a6b',
            'expiredKeepAccountToken',
            TokenTypeEnum::KEEP_ACCOUNT->value,
            $this->getReference('otherOrgUser', User::class),
            new \DateTime('2022-12-01 19:00:00'),
            new \DateTime('2023-01-01 19:00:00'),
        );

        $manager->persist($keepAccountToken);
        $manager->persist($expiredKeepAccountToken);
        $manager->persist($forgotPasswordToken);
        $manager->persist($expiredForgotPasswordToken);
        $manager->persist($usedForgotPasswordToken);
        $manager->persist($confirmAccountToken);
        $manager->persist($expiredConfirmAccountToken);
        $manager->persist($usedConfirmAccountToken);
        $manager->flush();
    }

    public function getDependencies(): array
    {
        return [
            UserFixture::class,
        ];
    }
}
