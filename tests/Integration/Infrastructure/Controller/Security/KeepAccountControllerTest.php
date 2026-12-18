<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Security;

use App\Domain\User\Repository\UserRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Fixtures\UserFixture;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;

final class KeepAccountControllerTest extends AbstractWebTestCase
{
    public function testKeepAccount(): void
    {
        $client = static::createClient();
        $client->request('GET', '/account/keepAccountToken/keep');

        $this->assertResponseStatusCodeSame(302);

        $user = static::getContainer()->get(UserRepositoryInterface::class)->findOneByEmail(UserFixture::OTHER_ORG_USER_EMAIL);
        $this->assertEquals(new \DateTimeImmutable('2023-06-09'), $user->getAccountRetentionConfirmedAt());

        $crawler = $client->followRedirect();
        $this->assertResponseStatusCodeSame(200);
        $this->assertRouteSame('app_login');
        $this->assertEquals(['success' => ['Votre demande a bien été prise en compte : votre compte est conservé.']], $this->getFlashes($crawler));

        // Un second clic sur le lien ne provoque pas d'erreur.
        $client->request('GET', '/account/keepAccountToken/keep');
        $this->assertResponseStatusCodeSame(302);
    }

    public function testExpiredToken(): void
    {
        $client = static::createClient();
        $client->request('GET', '/account/expiredKeepAccountToken/keep');

        $this->assertResponseStatusCodeSame(400);
    }

    public function testNotFoundToken(): void
    {
        $client = static::createClient();
        // Un jeton d'un autre type n'est pas accepté.
        $client->request('GET', '/account/confirmAccountToken/keep');

        $this->assertResponseStatusCodeSame(404);
    }
}
