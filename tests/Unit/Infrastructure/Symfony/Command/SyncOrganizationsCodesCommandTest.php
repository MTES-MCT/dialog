<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Symfony\Command;

use App\Application\ApiOrganizationFetcherInterface;
use App\Application\IdFactoryInterface;
use App\Application\Organization\View\OrganizationFetchedView;
use App\Domain\Organization\Enum\OrganizationCodeTypeEnum;
use App\Domain\Organization\Establishment\Repository\EstablishmentRepositoryInterface;
use App\Domain\User\Organization;
use App\Domain\User\Repository\OrganizationRepositoryInterface;
use App\Infrastructure\Symfony\Command\SyncOrganizationsCodesCommand;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SyncOrganizationsCodesCommandTest extends TestCase
{
    public function testDirTypeIsNotOverwritten(): void
    {
        $city = (new Organization('6598fd41-85cb-42a6-9693-1bc45f4dd392'))
            ->setName('Savenay')
            ->setSiret('21440195200129')
            ->setCode('44000')
            ->setCodeType(OrganizationCodeTypeEnum::INSEE->value);

        $dir = (new Organization('0b5a4f3e-2c6d-4b7a-9e1f-3d2c1b0a9f8e'))
            ->setName('DIRSO')
            ->setSiret('13000548100010')
            ->setCodeType(OrganizationCodeTypeEnum::DIR->value)
            ->setPerimeterDepartmentCodes(['09', '31', '66']);

        $organizationRepository = $this->createMock(OrganizationRepositoryInterface::class);
        $organizationRepository
            ->expects(self::once())
            ->method('findAllEntities')
            ->willReturn([$city, $dir]);

        // D'après son SIRET, une DIR est un service de l'État à compétence régionale
        $organizationFetcher = $this->createMock(ApiOrganizationFetcherInterface::class);
        $organizationFetcher
            ->expects(self::exactly(2))
            ->method('findBySiret')
            ->willReturnMap([
                ['21440195200129', new OrganizationFetchedView('Savenay', '44195', OrganizationCodeTypeEnum::INSEE->value, 'Loire-Atlantique', '44', null, null, null, null)],
                ['13000548100010', new OrganizationFetchedView('Direction Interdepartementale Des Routes Sud-Ouest', '76', OrganizationCodeTypeEnum::REGION->value, null, null, null, null, null, null)],
            ]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager
            ->expects(self::exactly(2))
            ->method('flush');

        $command = new SyncOrganizationsCodesCommand(
            $organizationRepository,
            $organizationFetcher,
            $this->createMock(EstablishmentRepositoryInterface::class),
            $this->createMock(IdFactoryInterface::class),
            $entityManager,
        );

        $commandTester = new CommandTester($command);
        $commandTester->execute([]);

        $commandTester->assertCommandIsSuccessful();

        $this->assertSame('44195', $city->getCode());
        $this->assertSame(OrganizationCodeTypeEnum::INSEE->value, $city->getCodeType());
        $this->assertSame('Loire-Atlantique', $city->getDepartmentName());

        // Le type et le périmètre de la DIR, saisis dans le back-office, sont conservés
        $this->assertSame('Direction Interdepartementale Des Routes Sud-Ouest', $dir->getName());
        $this->assertTrue($dir->isDir());
        $this->assertNull($dir->getCode());
        $this->assertSame(['09', '31', '66'], $dir->getPerimeterDepartmentCodes());
    }
}
