<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Fixtures;

use App\Domain\Country\France\Collectivity;
use App\Domain\Country\France\Enum\CollectivityTypeEnum;
use App\Domain\User\Organization;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

final class CollectivityFixture extends Fixture implements DependentFixtureInterface
{
    public function load(ObjectManager $manager): void
    {
        // Contours repris des organisations correspondantes.
        $collectivities = [
            [CollectivityTypeEnum::COMMUNE, '93070', 'Saint-Ouen-sur-Seine', 'saintOuenOrg'],
            [CollectivityTypeEnum::DEPARTEMENT, '93', 'Seine-Saint-Denis', 'seineSaintDenisOrg'],
            [CollectivityTypeEnum::REGION, '11', 'Île-de-France', 'regionIdfOrg'],
        ];

        foreach ($collectivities as [$type, $code, $name, $orgReference]) {
            $organization = $this->getReference($orgReference, Organization::class);
            $manager->persist(new Collectivity($type->value, $code, $name, $organization->getGeometry()));
        }

        $manager->flush();
    }

    public function getDependencies(): array
    {
        return [
            OrganizationFixture::class,
        ];
    }
}
