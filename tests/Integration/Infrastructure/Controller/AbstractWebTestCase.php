<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller;

use App\Domain\Regulation\Enum\RegulationOrderCategoryEnum;
use App\Domain\Regulation\Enum\RegulationSubjectEnum;
use App\Infrastructure\Persistence\Doctrine\Fixtures\OrganizationFixture;
use App\Infrastructure\Persistence\Doctrine\Fixtures\UserFixture;
use App\Infrastructure\Security\Provider\LocalPasswordUserProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

abstract class AbstractWebTestCase extends WebTestCase
{
    protected function login(string $email = UserFixture::DEPARTMENT_93_USER_EMAIL): KernelBrowser
    {
        $client = static::createClient();

        /** @var LocalPasswordUserProvider */
        $userProvider = static::getContainer()->get(LocalPasswordUserProvider::class);
        $user = $userProvider->loadUserByIdentifier($email);

        $client->loginUser($user);

        return $client;
    }

    /**
     * Crée un arrêté ZFE (aucune fixture n'en contient) et retourne l'UUID de son enregistrement.
     */
    protected function createZfeRegulation(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/regulations/add');
        $form = $crawler->selectButton('Continuer')->form();
        $form['general_info_form[identifier]'] = 'ZFE/2023';
        $form['general_info_form[organization]'] = OrganizationFixture::SEINE_SAINT_DENIS_ID;
        $form['general_info_form[title]'] = 'Zone à faibles émissions';
        $form['general_info_form[subject]'] = RegulationSubjectEnum::ZFE->value;
        $form['general_info_form[category]'] = RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value;
        $client->submit($form);
        $this->assertResponseStatusCodeSame(303);

        // Redirection vers /regulations/{uuid}
        return basename((string) $client->getResponse()->headers->get('Location'));
    }

    protected function assertMetaTitle(string $title, Crawler $crawler): void
    {
        $this->assertEquals($title, $crawler->filter('title')->text());
    }

    protected function assertSecurityHeaders(): void
    {
        $this->assertResponseHeaderSame('X-XSS-Protection', '1; mode=block');
        $this->assertResponseHeaderSame('X-Frame-Options', 'DENY');
        $this->assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        $this->assertResponseHasHeader('X-Content-Security-Policy');
        $this->assertResponseHasHeader('Content-Security-Policy');
    }

    /**
     * Same as {@see assertSecurityHeaders()} but without asserting `X-Frame-Options: DENY`,
     * for routes that are explicitly allowed to be embedded as an iframe (e.g. /carte).
     */
    protected function assertSecurityHeadersWithoutFraming(): void
    {
        $this->assertResponseHeaderSame('X-XSS-Protection', '1; mode=block');
        $this->assertResponseHeaderNotSame('X-Frame-Options', 'DENY');
        $this->assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        $this->assertResponseHasHeader('X-Content-Security-Policy');
        $this->assertResponseHasHeader('Content-Security-Policy');
    }

    protected function assertNavStructure(array $expectedStructure, Crawler $crawler): void
    {
        $actualStructure = $crawler
            ->filter('header nav a')
            ->each(function (Crawler $node, int $i): array {
                return [$node->text(), ['href' => $node->attr('href'), 'aria-current' => $node->attr('aria-current')]];
            });

        $this->assertEquals($expectedStructure, $actualStructure);
    }

    /**
     * Return a list of node name, text and attributes for headings, links and buttons.
     */
    protected function assertPageStructure(array $expectedStructure, Crawler $crawler): void
    {
        $actualStructure = $crawler
            ->filter('main h1, main h2, main h3, main h4, main h5, main h6, main > :not(noscript) a, main button')
            ->each(function (Crawler $node, int $i): array {
                switch ($node->nodeName()) {
                    case 'a':
                        return ['a', $node->text(), ['href' => $node->attr('href')]];
                    default:
                        return [$node->nodeName(), $node->text()];
                }
            });

        $this->assertEquals($expectedStructure, $actualStructure);
    }

    protected function assertSkipLinks(array $expectedSkipLinks, Crawler $crawler): void
    {
        $actualSkipLinks = $crawler
            ->filter('nav[role=navigation][aria-label="Accès rapide"]')
            ->filter('ul > li > a')
            ->each(fn (Crawler $node, int $i): array => [$node->text(), $node->attr('href')]);

        $this->assertEquals($expectedSkipLinks, $actualSkipLinks);
    }

    protected function getFlashes(Crawler $crawler): array
    {
        $flashes = [];

        foreach (['success', 'error'] as $type) {
            $flashesOfType = array_map(
                fn ($text) => trim($text),
                $crawler->filter(\sprintf('[data-test-flash-type="%s"]', $type))->extract(['_text']),
            );

            if (\count($flashesOfType) > 0) {
                $flashes[$type] = $flashesOfType;
            }
        }

        return $flashes;
    }
}
